<?php

namespace App\Livewire\Cashier;

use App\Models\RefundLog;
use App\Models\Sales;
use App\Models\AuditTrail;
use App\Services\NotificationService;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Carbon\Carbon;

class SalesRecordsComponent extends Component
{
    use WithPagination, \App\Livewire\Optical\Concerns\TicksRows;
    #[\Livewire\Attributes\Locked]
    public string $businessLine = 'clinic';

    public $searchTerm = '';
    public $fromDate;
    public $toDate;
    public $filterRefunded = null;
    /** Diagnostic Scans add-on: '' every sale, 'only' scan sales (from the Scan Desk), 'exclude' the rest. */
    public string $scanFilter = '';
    public $sortColumn = 'created_at';
    public $sortDirection = 'desc';

    public $selectedSale;
    /** Optical Sales Records: sale shown in the side panel. */
    public ?int $panelSaleId = null;

    public $initiatingRefundSale = null;
    /** The visit's consultation fee is left out of the refund: the doctor already saved a consultation. */
    public bool $refundFeeExcluded = false;
    /** Why locked lines are left out: the consultation fee, the owner's setting, or both. */
    public string $refundLockNote = '';
    public $initiateRefundReason = '';
    public $initiateRefundReasonCode = '';
    public $initiateRefundType = RefundLog::TYPE_REFUND;
    public array $initiateRefundItemIds = [];


    protected $rules = [
        'initiateRefundReason' => 'required|string|min:10|max:500',
        'initiateRefundReasonCode' => 'required|in:customer_return,wrong_item,defective_item,duplicate_charge,payment_error,service_cancelled,other',
        'initiateRefundType' => 'required|in:refund,void',
    ];

    protected $queryString = [
        'searchTerm' => ['except' => ''],
        'fromDate' => ['except' => ''],
        'toDate' => ['except' => ''],
        'filterRefunded' => ['except' => null],
        'scanFilter' => ['except' => ''],
        'page' => ['except' => 1],
    ];

    /** $line is only for embedding/tests; on a page the route decides. */
    public function mount(?string $line = null)
    {
        $this->businessLine = request()->routeIs('optical.*') || $line === 'optical' ? 'optical' : 'clinic';
        // Optical sales follow the optical roles; clinic sales keep their own.
        abort_if($this->businessLine === 'optical'
            ? ! \App\Support\OpticalAccess::can(auth()->user(), 'optical.sales')
            : ! \App\Support\Access\Access::allowsAny(auth()->user(), ['sales.view', 'sales.manage']), 403);
        $this->normalizeFilters();
    }

    public function updatedSearchTerm()
    {
        $this->resetPage();
    }

    public function updatedFromDate()
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function updatedToDate()
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function updatedScanFilter()
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    /** Whether to offer the scans filter: clinic sales, and the add-on on or scan sales on record. */
    public function scansFilterShown(): bool
    {
        return $this->businessLine === 'clinic'
            && (\App\Services\LicenseService::has(\App\Support\Feature::DIAGNOSTIC_SCANS) || \App\Models\ScanOrder::whereNotNull('sale_id')->exists());
    }

    /** Keep to scan sales, or leave them out (a scan order's sale holds only its scans). */
    private function scanScope($query)
    {
        if ($this->scanFilter === '') return $query;
        $scanSales = \App\Models\ScanOrder::withTrashed()->whereNotNull('sale_id')->select('sale_id');

        return $this->scanFilter === 'only' ? $query->whereIn('id', $scanSales) : $query->whereNotIn('id', $scanSales);
    }

    public function updatedFilterRefunded()
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    private function normalizeFilters()
    {
        if (!$this->fromDate) {
            $this->fromDate = Carbon::today()->format('Y-m-d');
        }
        if (!$this->toDate) {
            $this->toDate = Carbon::today()->format('Y-m-d');
        }

        $this->fromDate = $this->normalizeDate($this->fromDate);
        $this->toDate = $this->normalizeDate($this->toDate);

        if (! in_array($this->scanFilter, ['', 'only', 'exclude'], true) || $this->businessLine !== 'clinic') {
            $this->scanFilter = '';
        }

        if ($this->filterRefunded === '' || $this->filterRefunded === 'null') {
            $this->filterRefunded = null;
        } elseif ($this->filterRefunded !== null) {
            $this->filterRefunded = (int) $this->filterRefunded;
        }

        if (!in_array($this->sortColumn, ['created_at', 'total_amount', 'transaction_id'], true)) {
            $this->sortColumn = 'created_at';
        }

        if (!in_array($this->sortDirection, ['asc', 'desc'], true)) {
            $this->sortDirection = 'desc';
        }
    }

    private function normalizeDate($date)
    {
        try {
            return Carbon::parse($date)->format('Y-m-d');
        } catch (\Exception $e) {
            return Carbon::today()->format('Y-m-d');
        }
    }

    private function dateRange()
    {
        $from = Carbon::parse($this->fromDate)->startOfDay();
        $to = Carbon::parse($this->toDate)->endOfDay();

        if ($from->gt($to)) {
            $oldFrom = $from;
            $from = $to->copy()->startOfDay();
            $to = $oldFrom->copy()->endOfDay();
        }

        return [$from, $to];
    }

    public function sortBy($column)
    {
        if (!in_array($column, ['created_at', 'total_amount', 'transaction_id'], true)) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function toggleRefundFilter()
    {
        $this->normalizeFilters();

        if ($this->filterRefunded === null) $this->filterRefunded = 0;
        elseif ($this->filterRefunded === 0) $this->filterRefunded = 1;
        else $this->filterRefunded = null;

        $this->resetPage();
    }

    public function resetFilters()
    {
        $this->reset(['searchTerm', 'filterRefunded', 'scanFilter', 'sortColumn', 'sortDirection']);
        $this->fromDate = Carbon::today()->format('Y-m-d');
        $this->toDate = Carbon::today()->format('Y-m-d');
        $this->resetPage();
    }

    public function viewSale($saleId)
    {
        \Log::info('viewSale called for sale ID: ' . $saleId);
        
        try {
            $this->selectedSale = Sales::where('business_line', $this->businessLine)->select('id', 'transaction_id', 'total_amount', 'is_refunded', 'patient_id', 'customer_name', 'user_id', 'created_at')
                ->with([
                    'items:id,sale_id,product_id,prescribed_quantity,dispensed_quantity,selling_price,subtotal',
                    'items.product:id,name',
                    'patient:id,name,contact,pxnumber',
                    'user:id,name'
                ])
                ->findOrFail($saleId);
            
            \Log::info('Sale found, dispatching modal event');
            
            $this->dispatch('show-viewSaleModal-form');
            
        } catch (\Exception $e) {
            \Log::error('Error in viewSale: ' . $e->getMessage());
            $this->dispatch('alert', ...[
                'type' => 'error',
                'message' => 'Error loading sale details'
            ]);
        }
    }

    public function openSalePanel(int $saleId): void
    {
        $this->panelSaleId = Sales::where('business_line', $this->businessLine)->findOrFail($saleId)->id;
    }

    public function closeSalePanel(): void
    {
        $this->panelSaleId = null;
    }

    public function printReceipt($saleId)
    {
        \Log::info('printReceipt called for sale ID: ' . $saleId);
        
        try {
            $sale = Sales::where('business_line', $this->businessLine)->select('id', 'transaction_id', 'total_amount', 'is_refunded', 'patient_id', 'customer_name', 'user_id', 'created_at')
                ->with([
                    'items:id,sale_id,product_id,prescribed_quantity,dispensed_quantity,selling_price,subtotal',
                    'items.product:id,name',
                    'patient:id,name,contact,pxnumber',
                    'user:id,name'
                ])
                ->findOrFail($saleId);
            
            \Log::info('Sale found for printing');
            
            // Convert to array for JavaScript
            $saleData = [
                'id' => $sale->id,
                'transaction_id' => $sale->transaction_id,
                'total_amount' => $sale->total_amount,
                'created_at' => $sale->created_at->toISOString(),
                'patient' => $sale->patient ? [
                    'name' => $sale->patient->name,
                    'contact' => $sale->patient->contact,
                    'pxnumber' => $sale->patient->pxnumber,
                ] : null,
                'customer_name' => $sale->customer_display_name,
                'user' => $sale->user ? [
                    'name' => $sale->user->name,
                ] : null,
                'items' => $sale->items->reject->is_empty_line->values()->map(function($item) {
                    return [
                        'quantity' => $item->shown_quantity,
                        'selling_price' => $item->selling_price,
                        'subtotal' => $item->shown_subtotal,
                        'product' => [
                            'name' => $item->product->name ?? 'Unknown',
                        ]
                    ];
                })->toArray()
            ];
            
            \Log::info('Dispatching alert-receipt event with data');
            
            $this->dispatch('alert-receipt', ...[
                'sale' => $saleData
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error in printReceipt: ' . $e->getMessage());
            $this->dispatch('alert', ...[
                'type' => 'error',
                'message' => 'Unable to print receipt. Please try again or contact support.',
            ]);
        }
    }

    public function exportCSV()
    {
        abort_if($this->businessLine === 'clinic' && !\App\Services\LicenseService::has(\App\Support\Feature::SALES_EXPORT), 403);
        $this->normalizeFilters();
        [$fromDate, $toDate] = $this->dateRange();

        $ticked = $this->tickedIds();
        $fileName = ucfirst($this->businessLine) . '_Sales_Report_' . $this->fromDate . '_to_' . $this->toDate . ($ticked ? '_'.count($ticked).'_ticked' : '') . '.csv';
        
        $query = Sales::select('id', 'transaction_id', 'total_amount', 'amount_paid', 'payment_status', 'is_refunded', 'patient_id', 'customer_name', 'user_id', 'created_at',
                'discount_type', 'discount_value', 'discount_amount', 'discount_approved_by')
            ->where('business_line', $this->businessLine)
            ->with(['patient:id,name', 'user:id,name', 'approvedBy:id,name'])
            ->whereBetween('created_at', [$fromDate, $toDate])
            // Ticked rows only, when any are ticked (optical Sales Records).
            ->when($ticked, fn ($q) => $q->whereIn('id', $ticked));
        $this->scanScope($query);

        if ($this->filterRefunded !== null) {
            $query->where('is_refunded', $this->filterRefunded);
        }

        if (!empty($this->searchTerm)) {
            $query->where(function($q) {
                $q->where('transaction_id', 'like', '%' . $this->searchTerm . '%')
                  ->orWhere('customer_name', 'like', '%' . $this->searchTerm . '%')
                  ->orWhereHas('patient', function($p) {
                      $p->where('name', 'like', '%' . $this->searchTerm . '%');
                  });
            });
        }

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=$fileName",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($query) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            
            \App\Support\Csv::put($file, ['Date', 'Transaction ID', 'Patient', 'Cashier', 'Gross', 'Discount', 'Discount approved by', 'Amount', 'Paid', 'Status']);

            $query->chunkById(500, function($sales) use ($file) {
                foreach ($sales as $sale) {
                    \App\Support\Csv::put($file, [
                        $sale->created_at->format('Y-m-d H:i'),
                        $sale->transaction_id,
                        $sale->customer_display_name,
                        $sale->user->name ?? 'System',
                        number_format((float) $sale->total_amount + (float) $sale->discount_amount, 2, '.', ''),
                        number_format((float) $sale->discount_amount, 2, '.', ''),
                        (float) $sale->discount_amount > 0 ? ($sale->approvedBy->name ?? '') : '',
                        number_format((float) $sale->total_amount, 2, '.', ''),
                        number_format((float) $sale->amount_paid, 2, '.', ''),
                        $sale->is_refunded ? 'Refunded' : 'Paid'
                    ]);
                }
            });
            
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function initiateRefund($saleId)
    {
        $sale = Sales::where('business_line', $this->businessLine)->with('items.product')->findOrFail($saleId);
        $user = auth()->user();
        abort_unless(
            \App\Support\Access\Access::allows($user, 'sales.refund_any') || (\App\Support\Access\Access::allows($user, 'sales.refund_own') && $sale->user_id === $user->id),
            403,
            'You may only request refunds for transactions you created.'
        );

        abort_if($sale->is_refunded, 422, 'This sale has already been refunded.');

        $alreadyPending = RefundLog::where('sale_id', $saleId)
            ->whereIn('status', [RefundLog::STATUS_PENDING, RefundLog::STATUS_APPROVED])
            ->exists();

        if ($alreadyPending) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'A refund request for this sale is already awaiting approval.',
            ]);
            return;
        }

        // A consultation fee is earned once the doctor saves a consultation; other items stay refundable.
        $refundable = $sale->refundableItems();
        $feeLocked = $sale->refundLockedItemIds() !== [];
        if ($refundable->isEmpty()) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => $feeLocked ? $sale->refundLockMessage() : 'Nothing on this sale can still be refunded.',
            ]);
            return;
        }

        // Today's consultation fee, or a part-paid bill, is an open visit bill: closed for the refund.
        // An optical bill keeps its balance on the glasses order, so it is settled first.
        if (!$sale->finalizeForRefund()) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'This bill still has a balance owing. Settle it under Outstanding Balances before requesting a refund.',
            ]);
            return;
        }

        $this->initiatingRefundSale   = $sale;
        $this->refundFeeExcluded      = $feeLocked;
        $reasons = array_unique($sale->refundLockReasons());
        $this->refundLockNote = implode(' ', array_filter([
            in_array('consultation', $reasons, true) ? 'The consultation fee is not included (consultation saved).' : null,
            in_array('owner', $reasons, true) ? 'Items the owner set as not refundable are not included.' : null,
        ]));
        $this->initiateRefundReason   = '';
        $this->initiateRefundReasonCode = '';
        $this->initiateRefundType = RefundLog::TYPE_REFUND;
        $this->initiateRefundItemIds = $refundable->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->resetErrorBag();
        $this->dispatch('show-initiateRefundModal');
    }

    /**
     * The refund dialog's lines and money: every line of the sale, the ones that can't be refunded
     * with the reason, and what refunding the ticked lines returns and leaves owing.
     */
    public function refundPreview(): array
    {
        if (!$this->initiatingRefundSale) {
            return ['lines' => [], 'money' => null];
        }
        $sale = Sales::where('business_line', $this->businessLine)->with(['items.product', 'items.opticalProduct'])->find($this->initiatingRefundSale->id);
        if (!$sale) {
            return ['lines' => [], 'money' => null];
        }
        $lockReasons = $sale->refundLockReasons();
        $locked = array_keys($lockReasons);
        // Earned fees the owner allows refunding: refundable, with a note saying so.
        $allowedEarned = array_diff($sale->lockedConsultationFeeItemIds(), $locked);
        $refundable = $sale->refundableItems()->pluck('id')->all();
        $ticked = collect($this->initiateRefundItemIds)->map(fn ($id) => (int) $id)->intersect($refundable);

        $lines = $sale->items->reject->is_empty_line->values()->map(fn ($item) => [
            'id' => (int) $item->id,
            'name' => $item->display_product_name,
            'quantity' => $item->shown_quantity,
            'amount' => $item->shown_subtotal,
            'held' => (bool) $item->is_on_hold,
            'refundable' => in_array($item->id, $refundable),
            'why' => match ($lockReasons[(int) $item->id] ?? null) {
                'consultation' => 'Consultation saved by the doctor: this fee is earned and can\'t be refunded.',
                'owner' => 'The owner has set this item as not refundable (Products or Categories).',
                default => $item->refundable_quantity > 0 ? null : 'Already refunded.',
            },
            'short' => match ($lockReasons[(int) $item->id] ?? null) {
                'consultation' => 'locked, consultation saved',
                'owner' => 'not refundable (owner\'s setting)',
                default => 'already refunded',
            },
            'note' => in_array((int) $item->id, $allowedEarned, true) && $item->refundable_quantity > 0 ? 'consultation saved: owner allows this refund' : null,
        ])->all();

        return ['lines' => $lines, 'money' => $sale->refundSummary($sale->items->whereIn('id', $ticked->all()))];
    }

    public function submitRefundRequest()
    {
        $this->validate([
            'initiateRefundReason' => 'required|string|min:10|max:500',
            'initiateRefundReasonCode' => 'required|in:' . implode(',', array_keys(RefundLog::REASON_CODES)),
            'initiateRefundType' => 'required|in:refund,void',
            'initiateRefundItemIds' => 'required|array|min:1',
            'initiateRefundItemIds.*' => 'integer',
        ]);

        $sale = Sales::where('business_line', $this->businessLine)->with('items')->findOrFail($this->initiatingRefundSale->id);
        $user = auth()->user();
        abort_unless(
            \App\Support\Access\Access::allows($user, 'sales.refund_any') || (\App\Support\Access\Access::allows($user, 'sales.refund_own') && $sale->user_id === $user->id),
            403,
            'You may only request refunds for transactions you created.'
        );
        if ($this->initiateRefundType === RefundLog::TYPE_VOID && ($voidProblem = self::voidProblem($sale))) {
            $this->addError('initiateRefundType', $voidProblem);
            return;
        }
        $allowedIds = $sale->refundableItems()->pluck('id');
        $selectedIds = collect($this->initiateRefundItemIds)->map(fn ($id) => (int) $id)->unique();
        if ($selectedIds->isEmpty() || $selectedIds->diff($allowedIds)->isNotEmpty()) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => $selectedIds->intersect($sale->refundLockedItemIds())->isNotEmpty()
                    ? $sale->refundLockMessage($selectedIds->all())
                    : 'One or more items were already refunded. Close this dialog and try again.',
            ]);
            return;
        }

        $refund = RefundLog::create([
            'sale_id'      => $sale->id,
            'sale_item_ids'=> $selectedIds->values()->all(),
            'status'       => RefundLog::STATUS_PENDING,
            'initiated_by' => auth()->id(),
            'request_type' => $this->initiateRefundType,
            'reason_code' => $this->initiateRefundReasonCode,
            'reason'       => $this->initiateRefundReason,
            'initiated_at' => now(),
        ]);

        AuditTrail::record(
            'refund.requested',
            ucfirst($this->initiateRefundType) . " requested for sale {$sale->transaction_id}",
            $sale,
            [],
            [
                'request_type' => $this->initiateRefundType,
                'reason_code' => $this->initiateRefundReasonCode,
                'reason' => $this->initiateRefundReason,
                'sale_item_ids' => $selectedIds->values()->all(),
            ],
            $sale->patient_id,
            true
        );

        // Clinic plans without approvals: the request is carried out at once by the person who made it.
        if ($this->businessLine === 'clinic' && !\App\Services\LicenseService::has(\App\Support\Feature::APPROVALS)) {
            $this->carryOutAtOnce($refund, $sale);
            return;
        }

        NotificationService::sendToRoles(
            ['Manager', 'Super Admin'],
            'refund_requested',
            'Refund Request Submitted',
            auth()->user()->name . " requested a refund for transaction #{$sale->transaction_id}.",
            'fas fa-undo',
            'text-warning',
            route('admin.refund-approvals'),
            null,
            auth()->id()
        );
        app(\App\Services\OwnerAlerts::class)->refundRequested($refund, $sale);

        $this->initiatingRefundSale = null;
        $this->initiateRefundReason = '';
        $this->initiateRefundReasonCode = '';
        $this->initiateRefundType = RefundLog::TYPE_REFUND;
        $this->initiateRefundItemIds = [];
        $this->resetErrorBag();
        $this->dispatch('hide-initiateRefundModal');
        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => "Refund request for #{$sale->transaction_id} submitted. Awaiting manager approval.",
        ]);
        // The optical layout has no toast listener; show it on the page instead.
        if ($this->businessLine === 'optical') {
            session()->flash('success', "Refund request for #{$sale->transaction_id} submitted. Awaiting manager approval.");
        }
    }

    /**
     * Approves and processes a refund or void as soon as it is asked for (plans without approvals).
     * If it can't be carried out, the request goes back to pending so a manager can decide it.
     */
    private function carryOutAtOnce(RefundLog $refund, Sales $sale): void
    {
        $processor = app(\App\Services\Finance\RefundProcessor::class);
        try {
            $processor->approve($refund);
            $done = $processor->process($refund->fresh('sale'));
        } catch (\RuntimeException $e) {
            $refund->update(['status' => RefundLog::STATUS_PENDING, 'approved_by' => null, 'approved_at' => null]);
            $this->dispatch('hide-initiateRefundModal');
            $this->dispatch('notify', ...['type' => 'error', 'message' => $e->getMessage().' The request is waiting under Approvals.']);
            return;
        }

        $this->initiatingRefundSale = null;
        $this->initiateRefundReason = '';
        $this->initiateRefundReasonCode = '';
        $this->initiateRefundType = RefundLog::TYPE_REFUND;
        $this->initiateRefundItemIds = [];
        $this->resetErrorBag();
        $this->dispatch('hide-initiateRefundModal');
        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => ucfirst($done->request_type)." {$done->refund_number} done for #{$sale->transaction_id}. Eligible stock was restored.",
        ]);
    }

    /** Renderless close for the optical refund drawer, which the browser has already closed (dismissCall). */
    #[\Livewire\Attributes\Renderless]
    /**
     * A void cancels a sale entered by mistake, the same day, before the day is closed; anything
     * later is a refund. Null when the sale can be voided.
     */
    public static function voidProblem(Sales $sale): ?string
    {
        if (!$sale->created_at?->isToday()) {
            return 'A void is only for a sale made today. Use a refund for older sales.';
        }
        if (app(\App\Services\Finance\DayCloseService::class)->isClosed($sale->created_at)) {
            return 'Today has been closed, so its sales can no longer be voided. Use a refund, or ask the owner to reopen the day.';
        }

        return null;
    }

    public function dismissRefundInitiation(): void
    {
        $this->cancelRefundInitiation();
    }

    public function cancelRefundInitiation()
    {
        $this->initiatingRefundSale = null;
        $this->initiateRefundReason = '';
        $this->initiateRefundReasonCode = '';
        $this->initiateRefundType = RefundLog::TYPE_REFUND;
        $this->initiateRefundItemIds = [];
        $this->resetErrorBag();
        $this->dispatch('hide-initiateRefundModal');
    }

    public function render()
    {
        $this->normalizeFilters();
        [$fromDate, $toDate] = $this->dateRange();

        $query = Sales::select('id', 'transaction_id', 'total_amount', 'amount_paid', 'payment_status', 'is_refunded', 'patient_id', 'customer_name', 'user_id', 'created_at',
                'discount_type', 'discount_value', 'discount_amount', 'discount_approved_by')
            ->where('business_line', $this->businessLine)
            ->with([
                'approvedBy:id,name',
                'items:id,sale_id,product_id,optical_product_id,prescribed_quantity,dispensed_quantity,selling_price,subtotal',
                'items.product:id,name',
                'items.opticalProduct:id,name',
                'patient:id,name',
                'user:id,name',
                'pendingRefundLog:id,sale_id,status',
            ])
            ->whereBetween('created_at', [$fromDate, $toDate]);
        $this->scanScope($query);

        if ($this->filterRefunded !== null) {
            $query->where('is_refunded', $this->filterRefunded);
        }

        if (!empty($this->searchTerm)) {
            $query->where(function($q) {
                $q->where('transaction_id', 'like', '%' . $this->searchTerm . '%')
                  ->orWhere('customer_name', 'like', '%' . $this->searchTerm . '%')
                  ->orWhereHas('patient', function($p) {
                      $p->where('name', 'like', '%' . $this->searchTerm . '%');
                  });
            });
        }

        // The totals follow the scans filter too.
        $inRange = fn () => $this->scanScope(Sales::where('business_line', $this->businessLine)->whereBetween('created_at', [$fromDate, $toDate]));
        // Old balances from the previous software are listed (marked) but are not sales of their date: what was
        // collected on them in these dates is shown on its own (App\Support\OldBalances).
        $totalSales = $inRange()->madeHere()->where('is_refunded', false)->sum('total_amount');

        $totalDiscounts = $inRange()->where('is_refunded', false)->sum('discount_amount');

        $totalReceipts = $inRange()->count();
        $refundCount = $inRange()->where('is_refunded', true)->count();
        $refundTotal = $inRange()->where('is_refunded', true)->sum('total_amount');

        if (!empty($this->searchTerm)) {
            $totalSales = $inRange()->madeHere()
                ->where('is_refunded', false)
                ->where(function($q) {
                    $q->where('transaction_id', 'like', '%' . $this->searchTerm . '%')
                      ->orWhere('customer_name', 'like', '%' . $this->searchTerm . '%')
                      ->orWhereHas('patient', function($p) {
                          $p->where('name', 'like', '%' . $this->searchTerm . '%');
                      });
                })
                ->sum('total_amount');
        }

        $layout = $this->businessLine === 'optical' ? 'layouts.optical' : 'layouts.clinic';

        $sales = $query->orderBy($this->sortColumn, $this->sortDirection)->paginate(10);
        // Optical draws every listed sale's panel, hidden, so View opens it in the browser without a call.
        $drawerIds = $this->businessLine === 'optical' ? $sales->pluck('id')->push($this->panelSaleId)->filter()->unique() : collect();
        $drawerSales = $drawerIds->isEmpty() ? collect() : Sales::where('business_line', 'optical')->whereIn('id', $drawerIds)
            ->with(['items.product', 'items.opticalProduct', 'patient', 'user', 'approvedBy', 'paymentTransactions', 'refundLogs', 'pendingRefundLog'])
            ->get()->sortBy(fn ($sale) => $drawerIds->search($sale->id))->values();

        return view($this->businessLine === 'optical' ? 'livewire.optical.optical-sales-component' : 'livewire.cashier.sales-records-component', [
            'sales' => $sales,
            'drawerSales' => $drawerSales,
            'saleOrders' => $drawerIds->isEmpty() ? collect() : \App\Models\LensOrder::whereIn('sale_id', $drawerIds)->get(['id', 'order_id', 'status', 'created_at', 'sale_id'])->groupBy('sale_id'),
            'totalSales' => $totalSales,
            'totalReceipts' => $totalReceipts,
            'totalDiscounts' => (float) $totalDiscounts,
            'refundCount' => $refundCount,
            'refundTotal' => $refundTotal,
            'oldBalancesCollected' => $this->businessLine === 'clinic'
                ? \App\Support\OldBalances::collected(\Carbon\Carbon::parse($fromDate), \Carbon\Carbon::parse($toDate)) : 0.0,
            'showScanFilter' => $this->scansFilterShown(),
            // Scan sales are tagged with their Scan Desk order.
            'scanOrders' => $this->businessLine === 'clinic' ? \App\Models\ScanOrder::withTrashed()->whereIn('sale_id', $sales->pluck('id'))->pluck('order_number', 'sale_id') : collect(),
            // Payments brought over from the clinic's previous software have a page of their own (owners only).
            'hasLegacyPayments' => $this->businessLine === 'clinic' && \App\Support\Access\Access::can('sales.manage')
                && \App\Models\PatientLegacyPayment::query()->exists(),
        ])->layout($layout, ['menu' => 'reception']);
    }

    public function paginationView(): string
    {
        return 'livewire::tailwind';
    }
}
