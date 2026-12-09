<?php

namespace App\Livewire\Optical;

use App\Models\OpticalOrderRequest;
use App\Services\ClinicAccessService;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;
use Livewire\WithPagination;

/** Spectacle orders sent in by linked clinics, waiting to be turned into partner jobs. */
class IncomingRequestsComponent extends Component
{
    use WithPagination, Concerns\TicksRows;

    /**
     * Start the jobs for every ticked quote the clinics have approved, at the approved price on
     * their account (the same as "Start job" on one). New orders still open the order form one by
     * one, because each is priced there.
     */
    public function bulkStartJobs(): void
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        $links = app(OpticalLinkService::class);
        $done = $skipped = $keep = [];
        foreach ($this->tickedIds() as $id) {
            try {
                $request = $links->incomingRequest($id);
                if ($request->status !== 'approved') { $skipped[] = ($request->patient_name ?: 'Order').': not an approved quote'; continue; }
                $order = $links->startJob($request);
                $done[] = $order->order_id.' ('.$request->senderLabel().')';
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped[] = 'Request '.$id.': '.collect($e->errors())->flatten()->first();
                $keep[] = $id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = 'Request '.$id.': '.($e->getMessage() ?: 'cannot be started');
            }
        }
        $this->report('Start jobs', $done, $skipped, $keep, $done ? 'On each clinic\'s account at the approved price.' : null);
    }

    /** Bulk Turn down / Ask a question (8 Dec 2026): which one is open in the bulk bar, and its one text for all. */
    public string $bulkAction = '';
    public string $bulkText = '';

    /** Tabs whose rows can be ticked. */
    public const TICK_TABS = ['new', 'cancel', 'quotes'];

    /** Whether a row on this tab can be ticked: a bulk action here applies to it. */
    public static function tickable(string $tab, OpticalOrderRequest $request): bool
    {
        return match ($tab) {
            'new' => $request->status === 'sent',
            'cancel' => $request->cancelPending() && (bool) $request->lens_order_id,
            'quotes' => in_array($request->status, ['quoted', 'approved', 'quote_declined'], true) && $request->order_status === 'Quotation' && ! $request->order_cancelled_at,
            default => false,
        };
    }

    /**
     * Accept & price the ticked new orders one after another: the order form opens for the first, and
     * each Save opens the next (OpticalOrderCreateComponent keeps the rest as its queue).
     */
    public function bulkAccept()
    {
        $links = app(OpticalLinkService::class);
        $ids = collect($this->tickedIds())->filter(function ($id) use ($links) {
            try { return $links->incomingRequest($id)->status === 'sent'; } catch (\Throwable) { return false; }
        })->values()->all();
        if (! $ids) {
            $this->report('Accept & price', [], ['None of the ticked orders is still new.']);
            return null;
        }
        $this->selected = [];

        return $this->redirect(self::acceptUrl($links->incomingRequest($ids[0]), array_slice($ids, 1)), navigate: true);
    }

    /** The order form for accepting a request (the remake form for a remake), with the rest of a bulk queue. */
    public static function acceptUrl(OpticalOrderRequest $request, array $queue = []): string
    {
        $params = ['request_id' => $request->id] + ($queue ? ['queue' => implode(',', $queue)] : []);
        if ($request->isRemake()) {
            abort_unless($request->remakeOf?->lens_order_id, 404);
            $params = ['remake_of' => $request->remakeOf->lens_order_id] + $params;
        }

        return route('optical.orders.create', $params);
    }

    public function startBulk(string $action): void
    {
        abort_unless(in_array($action, ['', 'reject', 'query'], true), 422);
        $this->bulkAction = $action;
        $this->bulkText = '';
        $this->resetErrorBag('bulkText');
    }

    /** Turn down every ticked new order with one reason, or ask them all one question. */
    public function bulkAnswer(): void
    {
        abort_unless(in_array($this->bulkAction, ['reject', 'query'], true), 422);
        $this->validate(['bulkText' => 'required|string|max:2000'], ['bulkText.required' => $this->bulkAction === 'reject'
            ? 'Say why, so each clinic can tell the patient.' : 'Type your question for the clinics.']);
        $links = app(OpticalLinkService::class);
        $done = $skipped = [];
        foreach ($this->tickedIds() as $id) {
            try {
                $request = $links->incomingRequest($id);
                if ($request->status !== 'sent') { $skipped[] = ($request->patient_name ?: 'Order').': no longer new'; continue; }
                $this->bulkAction === 'reject'
                    ? $links->reject($request, $this->bulkText, auth()->user())
                    : $links->raiseQuery($request, $this->bulkText, auth()->user());
                $done[] = $request->patient_name.' ('.$request->senderLabel().')';
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped[] = 'Request '.$id.': '.collect($e->errors())->flatten()->first();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = 'Request '.$id.': '.($e->getMessage() ?: 'cannot be changed');
            }
        }
        $title = $this->bulkAction === 'reject' ? 'Turn down' : 'Ask a question';
        $this->reset(['bulkAction', 'bulkText']);
        $this->report($title, $done, $skipped, [], $done ? 'Each clinic sees it on its Optical Centres page.' : null);
    }

    /** Cancel every ticked job the clinic asked to cancel (stock back, nothing billed), as "Cancel the job" on one. */
    public function bulkAcceptCancel(): void
    {
        $links = app(OpticalLinkService::class);
        $done = $skipped = $keep = [];
        foreach ($this->tickedIds() as $id) {
            try {
                $request = $links->incomingRequest($id);
                if (! $request->cancelPending()) { $skipped[] = ($request->patient_name ?: 'Order').': no cancel request waiting'; continue; }
                $links->acceptCancel($request, auth()->user());
                $done[] = ($request->order_number ?: $request->patient_name).' ('.$request->senderLabel().')';
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped[] = 'Request '.$id.': '.collect($e->errors())->flatten()->first();
                $keep[] = $id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = 'Request '.$id.': '.($e->getMessage() ?: 'cannot be cancelled');
                $keep[] = $id;
            }
        }
        $this->report('Cancel jobs', $done, $skipped, $keep, $done ? 'Stock is back and the clinics are not billed for them.' : null);
    }

    /** Withdraw every ticked quote (or tidy a declined one): its quotation is cancelled, as on one. */
    public function bulkWithdrawQuotes(): void
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        $links = app(OpticalLinkService::class);
        $done = $skipped = [];
        foreach ($this->tickedIds() as $id) {
            try {
                $request = $links->incomingRequest($id);
                $order = $request->lens_order_id ? \App\Models\LensOrder::find($request->lens_order_id) : null;
                if (! in_array($request->status, ['quoted', 'approved', 'quote_declined'], true) || ! $order || $order->status !== 'Quotation') {
                    $skipped[] = ($request->patient_name ?: 'Order').': not a quote any more';
                    continue;
                }
                app(\App\Services\OpticalOrderWorkflowService::class)->cancel($order->id);
                $done[] = $request->patient_name.' ('.$request->senderLabel().')';
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped[] = 'Request '.$id.': '.collect($e->errors())->flatten()->first();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = 'Request '.$id.': '.($e->getMessage() ?: 'cannot be withdrawn');
            }
        }
        $this->report('Withdraw quotes', $done, $skipped, [], $done ? 'Each clinic sees that you withdrew it.' : null);
    }

    public string $tab = 'new';
    public ?int $viewId = null;
    public string $question = '';
    public string $rejectReason = '';
    public string $keepReason = '';
    public string $action = '';

    protected $queryString = ['tab' => ['except' => 'new']];

    public const TABS = ['new' => 'New', 'cancel' => 'Cancel asked', 'quotes' => 'Quotes', 'query' => 'Waiting on the clinic', 'done' => 'Done'];

    /** Which requests each tab lists. A declined quote stays under Quotes until its quotation is cancelled. */
    private function scopeTab($query, string $tab)
    {
        return match ($tab) {
            'new' => $query->where('status', 'sent'),
            'query' => $query->where('status', 'query'),
            // A clinic asked to cancel a job you approved or started: cancel it or say why not.
            'cancel' => $query->whereNotNull('cancel_requested_at')->whereNull('cancel_answered_at')->whereNull('order_cancelled_at'),
            'quotes' => $query->where(fn ($q) => $q->whereIn('status', ['quoted', 'approved'])
                ->orWhere(fn ($q) => $q->where('status', 'quote_declined')->whereNull('order_cancelled_at'))),
            default => $query->where(fn ($q) => $q->whereIn('status', ['accepted', 'rejected', 'cancelled'])
                ->orWhere(fn ($q) => $q->where('status', 'quote_declined')->whereNotNull('order_cancelled_at'))),
        };
    }

    public function setTab(string $tab): void
    {
        abort_unless(array_key_exists($tab, self::TABS), 422);
        $this->tab = $tab;
        $this->viewId = null;
        $this->selected = [];
        $this->reset(['bulkAction', 'bulkText', 'bulkReport']);
        $this->resetPage();
    }

    public function open(int $id): void
    {
        $this->viewId = app(OpticalLinkService::class)->incomingRequest($id)->id;
        $this->reset(['question', 'rejectReason', 'keepReason', 'action']);
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->reset(['viewId', 'question', 'rejectReason', 'action']);
    }

    public function startAction(string $action): void
    {
        abort_unless(in_array($action, ['', 'query', 'reject', 'keep'], true), 422);
        $this->action = $action;
        $this->resetErrorBag();
    }

    public function accept()
    {
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        abort_unless($request->status === 'sent', 422);
        // A remake opens the remake form for the original job, answering the clinic's request.
        return $this->redirect(self::acceptUrl($request), navigate: true);
    }

    /** The clinic approved the quote: the quotation becomes a job. */
    public function startJob(): void
    {
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        $order = app(OpticalLinkService::class)->startJob($request);
        session()->flash('success', "Job {$order->order_id} started for {$request->senderLabel()}. It is on their account at the approved price.");
    }

    /** Withdraw a quote (or tidy one the clinic declined): its quotation is cancelled. */
    public function cancelQuote(): void
    {
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        abort_unless(in_array($request->status, ['quoted', 'approved', 'quote_declined'], true) && $request->lens_order_id, 422);
        $order = \App\Models\LensOrder::find($request->lens_order_id);
        abort_unless($order && $order->status === 'Quotation', 422, 'This quote has already become a job.');
        app(\App\Services\OpticalOrderWorkflowService::class)->cancel($order->id);
        session()->flash('success', $request->status === 'quote_declined' ? 'Quotation cancelled.' : 'Quote withdrawn. The clinic sees that you withdrew it.');
    }

    /** The clinic asked to cancel: cancel the job (nothing billed, stock back). */
    public function acceptCancel(): void
    {
        $this->resetErrorBag();
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        app(OpticalLinkService::class)->acceptCancel($request, auth()->user());
        $this->reset(['action', 'keepReason']);
        session()->flash('success', 'Job '.$request->order_number.' cancelled. '.$request->senderLabel().' sees it and can order again.');
    }

    /** The clinic asked to cancel, but work was done: stop the job and charge it as finished. */
    public function stopAndCharge(): void
    {
        $this->resetErrorBag();
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        app(OpticalLinkService::class)->acceptCancel($request, auth()->user(), true);
        $this->reset(['action', 'keepReason']);
        session()->flash('success', 'Job '.$request->order_number.' stopped and charged as finished. It stays on '.$request->senderLabel().'\'s account.');
    }

    /** Keep the job, telling the clinic why. */
    public function refuseCancel(): void
    {
        $this->resetErrorBag();
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        app(OpticalLinkService::class)->refuseCancel($request, $this->keepReason, auth()->user());
        $this->reset(['action', 'keepReason']);
        session()->flash('success', 'You kept the job. '.$request->senderLabel().' sees your reason.');
    }

    public function sendQuestion(): void
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        app(OpticalLinkService::class)->raiseQuery($request, $this->question, auth()->user());
        $this->reset(['question', 'action']);
        session()->flash('success', 'Question sent. The request moves back to New when the clinic answers.');
    }

    public function reject(): void
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        $request = app(OpticalLinkService::class)->incomingRequest((int) $this->viewId);
        app(OpticalLinkService::class)->reject($request, $this->rejectReason, auth()->user());
        $this->reset(['rejectReason', 'action']);
        session()->flash('success', 'Request turned down. The clinic sees your reason.');
    }

    public function render()
    {
        $clinicId = (int) app(TenantContext::class)->clinicId();
        $base = OpticalOrderRequest::forOptical($clinicId)->with(['senderClinic:id,name', 'partner:id,name']);
        $counts = collect(self::TABS)->map(fn ($label, $tab) => $this->scopeTab(clone $base, $tab)->count());
        $requests = $this->scopeTab(clone $base, $this->tab)
            ->orderByRaw("urgency = 'urgent' desc")->orderByDesc('status_updated_at')->paginate(15);

        return view('livewire.optical.incoming-requests-component', [
            'requests' => $requests,
            'tickedCount' => count($this->tickedIds()),
            'counts' => $counts,
            'viewRequest' => $this->viewId ? (clone $base)->with('sender:id,name', 'remakeOf')->find($this->viewId) : null,
        ])->layout('layouts.optical');
    }
}
