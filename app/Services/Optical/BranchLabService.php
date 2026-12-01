<?php

namespace App\Services\Optical;

use App\Models\AppNotification;
use App\Models\AuditTrail;
use App\Models\Branch;
use App\Models\LensOrder;
use App\Models\User;
use App\Services\OpticalLensAvailabilityService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One clinic, several branches, one of them with an optical lab (e.g. Kumasi sends to Accra).
 *
 * The order stays the sending branch's: its bill, its patient messages and the collection.
 * The lab branch only sees it on its Lab Workbench while it is there:
 *   sent (waiting at the lab) → bench (being glazed) → returned (on its way back).
 * Back at the sending branch, staff mark it Ready as usual, which texts the patient.
 * Stock is not moved: lenses and frames are taken where the order was sold.
 */
class BranchLabService
{
    public const STATUSES = ['sent' => 'Waiting at the lab', 'bench' => 'On the bench', 'returned' => 'Sent back'];

    /** Branches of this clinic that glaze for the others, apart from the given one. */
    public function labBranches(?int $exceptBranchId = null): Collection
    {
        $clinicId = app(TenantContext::class)->clinicId();
        if (! $clinicId) return collect();

        return Branch::query()->where('clinic_id', $clinicId)->where('is_active', true)->where('is_lab', true)
            ->when($exceptBranchId, fn ($q) => $q->whereKeyNot($exceptBranchId))
            ->orderBy('name')->get(['id', 'name', 'code']);
    }

    /**
     * The branch the person is working in has no lab of its own: the clinic has marked another
     * branch as its optical lab and this one is not it. Its glasses are made there, so it has no
     * Lab Workbench. A clinic that has marked no lab branch keeps the workbench everywhere.
     */
    public function hereSendsToLab(): ?Branch
    {
        $here = app(TenantContext::class)->branch();
        if (! $here || $here->is_lab) return null;

        return $this->labBranches($here->id)->first();
    }

    /**
     * A clinic branch with no optical shop: the clinic's glasses are made at its lab branch,
     * so here there is no Optical workspace. An optical-only business keeps it at every branch
     * (each sells frames), and a clinic that has marked no lab branch is unchanged.
     */
    public function hereHasNoOptical(): ?Branch
    {
        return \App\Support\OpticalMode::opticalOnly() ? null : $this->hereSendsToLab();
    }

    /** Jobs other branches sent to this lab branch (all of the clinic's branches, not only this one). */
    public function incomingQuery(int $labBranchId): Builder
    {
        return LensOrder::withoutGlobalScope('branch')
            ->where('lab_branch_id', $labBranchId)
            ->where('branch_id', '!=', $labBranchId)
            ->whereNotIn('status', ['Cancelled', 'Collected']);
    }

    /** Kumasi sends a waiting order to the Accra lab. */
    /** The order's prescription as lens measurements (sph/cyl/add per eye), for the stock check. */
    public function measurements(LensOrder $order): array
    {
        if ($order->prescription_snapshot) return (array) $order->prescription_snapshot;
        $refraction = $order->refraction;
        if (! $refraction) return [];

        return \App\Services\OpticalLinks\OpticalLinkService::rxFromRefraction($refraction);
    }

    /**
     * The lab branch's lens stock for this prescription: one option per lens design, each eye
     * "stock" (with how many are free) or "special_order". Same lenses the lab itself would offer.
     */
    public function checkLenses(LensOrder $order, int $labBranchId): array
    {
        $lab = $this->labBranches((int) $order->branch_id)->firstWhere('id', $labBranchId);
        if (! $lab) throw ValidationException::withMessages(['labBranchId' => 'Choose a branch with an optical lab.']);
        $measurements = $this->measurements($order);
        if (! is_numeric(data_get($measurements, 'od.sph')) || ! is_numeric(data_get($measurements, 'os.sph'))) {
            throw ValidationException::withMessages(['labBranchId' => 'The refraction has no sphere for both eyes, so lenses cannot be checked. The lab can still choose them.']);
        }

        return app(TenantContext::class)->atBranch(Branch::findOrFail($lab->id), fn () => collect(app(OpticalLensAvailabilityService::class)->stockOptions($measurements, $order->id))
            ->filter(fn ($option) => ! empty($option['split']))
            ->map(fn ($option) => [
                'key' => $option['key'], 'design' => $option['design'], 'status' => $option['status'], 'split' => $option['split'],
                'od' => ['source' => $option['split']['od'], 'free' => (int) $option['od_quantity']],
                'os' => ['source' => $option['split']['os'], 'free' => (int) $option['os_quantity']],
            ])->take(12)->values()->all());
    }

    public function send(LensOrder $order, int $labBranchId, User $by, string $note = '', ?string $lensKey = null, array $lensSplit = []): LensOrder
    {
        $lab = $this->labBranches((int) $order->branch_id)->firstWhere('id', $labBranchId);
        if (! $lab) {
            throw ValidationException::withMessages(['labBranchId' => 'Choose a branch with an optical lab.']);
        }

        return DB::transaction(function () use ($order, $lab, $by, $note, $lensKey, $lensSplit) {
            $order = LensOrder::withoutGlobalScope('branch')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'Pending') {
                throw ValidationException::withMessages(['labBranchId' => 'Only an order that has not gone to a lab yet can be sent ('.$order->order_id.' is '.$order->status.').']);
            }

            $order->fill([
                'status' => 'In Lab',
                'lab_branch_id' => $lab->id,
                'branch_lab_status' => 'sent',
                'branch_lab_sent_at' => now(),
                'branch_lab_returned_at' => null,
                'sent_to_lab_at' => now(),
                'status_changed_at' => now(),
            ]);
            $lensText = $lensKey ? $this->holdLabLenses($order, Branch::findOrFail($lab->id), $lensKey, $lensSplit) : null;
            if ($lensText) $note = trim(trim($note).' Lenses: '.$lensText.'.');
            $this->note($order, 'Sent to the '.$lab->name.' lab by '.$by->name.' - '.now()->format('d M Y H:i').(trim($note) !== '' ? ': '.trim($note) : ''));
            $order->save();
            $this->audit('spectacles.sent_to_branch_lab', $order, ['status' => 'Pending'], ['status' => 'In Lab', 'lab_branch' => $lab->name]);

            $from = $order->branch()->value('name');
            $this->notifyBranch($lab->id, ['Optician', 'Lab Technician', 'Manager', 'Super Admin'], 'branch_lab_job',
                'New job from '.$from.': '.$order->order_id,
                $this->patientName($order).' — glasses to make for the '.$from.' branch.',
                route('optical.lab-workbench'), $order, $by);

            return $order;
        });
    }

    /** The lab takes the job onto the bench. */
    public function start(LensOrder $order, User $by): LensOrder
    {
        return $this->labStep($order, ['sent'], 'bench', $by, 'Started at the %s lab by %s');
    }

    /**
     * Hold the picked lenses in the lab branch's stock for this order (as the lab's own jobs do).
     * Eyes the lab doesn't stock become lenses to order in. Returns what was picked, for the note.
     */
    private function holdLabLenses(LensOrder $order, Branch $lab, string $key, array $split): string
    {
        $measurements = $this->measurements($order);
        $availability = app(OpticalLensAvailabilityService::class);

        return app(TenantContext::class)->atBranch($lab, function () use ($order, $key, $split, $measurements, $availability) {
            $option = $availability->resolveStockOption($measurements, $key, $split, $order->id);
            $productIds = collect($option['eyes'] ?? [])->where('source', 'stock')->pluck('product_id')->unique()->all();
            \App\Models\OpticalProductStock::whereIn('optical_product_id', $productIds)->lockForUpdate()->get();
            $option = $availability->resolveStockOption($measurements, $key, $option['split'], $order->id);
            $availability->writeLensLines($order, $option, true);

            return $option['design'].' (R '.($option['split']['od'] === 'stock' ? 'from stock' : 'to order').', L '.($option['split']['os'] === 'stock' ? 'from stock' : 'to order').')';
        });
    }

    /** Lenses held at the lab for this order go back on the shelf (called back or cancelled). */
    public function releaseLenses(LensOrder $order): void
    {
        \App\Models\OpticalOrderLensLine::withoutGlobalScope('branch')->where('lens_order_id', $order->id)
            ->whereIn('status', ['held', 'quoted', 'ordered'])->update(['status' => 'released']);
    }

    /** The lens lines for this order at its lab: held, taken from stock, or to order. */
    public static function lensLines(LensOrder $order)
    {
        return \App\Models\OpticalOrderLensLine::withoutGlobalScope('branch')->with('product:id,name')
            ->where('lens_order_id', $order->id)->where('status', '!=', 'released')->orderBy('eye')->get();
    }

    /** The lab is done: the glasses go back to the branch that took the order. */
    public function sendBack(LensOrder $order, User $by): LensOrder
    {
        $order = $this->labStep($order, ['sent', 'bench'], 'returned', $by, 'Glazed and sent back from the %s lab by %s');

        $lab = $order->labBranch()->value('name');
        $this->notifyBranch((int) $order->branch_id, ['Secretary', 'Manager', 'Super Admin'], 'branch_lab_returned',
            'Glasses on the way from '.$lab.': '.$order->order_id,
            $this->patientName($order).'\'s glasses are coming back from the '.$lab.' lab. Mark them Ready when they arrive.',
            route('secretary.spectacles'), $order, $by);

        return $order;
    }

    /** The sending branch takes the order back before the lab has started it. */
    public function recall(LensOrder $order, User $by): LensOrder
    {
        return DB::transaction(function () use ($order, $by) {
            $order = LensOrder::withoutGlobalScope('branch')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->branch_lab_status !== 'sent') {
                throw ValidationException::withMessages(['labBranchId' => $order->branch_lab_status === 'bench'
                    ? 'The lab has started this job, so it can no longer be called back. Ask them to send it back.'
                    : 'This order is not waiting at another branch\'s lab.']);
            }
            $lab = $order->labBranch()->value('name');
            $order->fill(['status' => 'Pending', 'lab_branch_id' => null, 'branch_lab_status' => null,
                'branch_lab_sent_at' => null, 'sent_to_lab_at' => null, 'status_changed_at' => now()]);
            $this->releaseLenses($order);
            $this->note($order, 'Called back from the '.$lab.' lab by '.$by->name.' - '.now()->format('d M Y H:i'));
            $order->save();
            $this->audit('spectacles.branch_lab_recalled', $order, ['status' => 'In Lab', 'lab_branch' => $lab], ['status' => 'Pending']);

            return $order;
        });
    }

    /** Short line for the sending branch's screens, e.g. "At the Accra lab · on the bench". */
    public static function label(LensOrder $order): ?string
    {
        if (! $order->lab_branch_id || ! $order->branch_lab_status) return null;
        $lab = $order->labBranch?->name ?? 'other branch';

        return match ($order->branch_lab_status) {
            'sent' => 'Sent to the '.$lab.' lab · waiting',
            'bench' => 'At the '.$lab.' lab · on the bench',
            'returned' => 'Back from the '.$lab.' lab'.($order->branch_lab_returned_at ? ' · sent '.$order->branch_lab_returned_at->format('d M H:i') : ''),
            default => null,
        };
    }

    private function labStep(LensOrder $order, array $from, string $to, User $by, string $noteFormat): LensOrder
    {
        $labBranchId = app(TenantContext::class)->branchId();

        return DB::transaction(function () use ($order, $from, $to, $by, $noteFormat, $labBranchId) {
            $order = $this->incomingQuery((int) $labBranchId)->whereKey($order->id)->lockForUpdate()->first();
            if (! $order) {
                throw ValidationException::withMessages(['job' => 'This job is no longer at this lab (it may have been cancelled or called back).']);
            }
            if (! in_array($order->branch_lab_status, $from, true)) {
                throw ValidationException::withMessages(['job' => 'This job has already moved on ('.(self::STATUSES[$order->branch_lab_status] ?? $order->branch_lab_status).').']);
            }
            $old = $order->branch_lab_status;
            // Glazing takes the held lenses out of this lab's stock (the lab is the branch working now).
            if ($old === 'sent') app(OpticalLensAvailabilityService::class)->consumeForGlazing($order);
            $order->branch_lab_status = $to;
            if ($to === 'returned') $order->branch_lab_returned_at = now();
            $this->note($order, sprintf($noteFormat, $order->labBranch()->value('name'), $by->name).' - '.now()->format('d M Y H:i'));
            $order->save();
            $this->audit('spectacles.branch_lab_'.$to, $order, ['branch_lab_status' => $old], ['branch_lab_status' => $to]);

            return $order;
        });
    }

    private function note(LensOrder $order, string $note): void
    {
        $order->notes = trim((string) $order->notes."\n[".$note.']');
    }

    private function audit(string $event, LensOrder $order, array $old, array $new): void
    {
        $patientId = $order->refraction?->consultation?->patient_id ?? $order->patient_id;
        AuditTrail::record($event, $event.' - '.$order->order_id, $order, $old, $new, $patientId);
    }

    private function patientName(LensOrder $order): string
    {
        return $order->refraction?->consultation?->patient?->name ?? $order->customer_name ?? 'A patient';
    }

    /**
     * Bell notifications for staff of another branch of the same clinic. NotificationService only
     * reaches the branch the sender is working in, so the rows are written here for the other one.
     */
    private function notifyBranch(int $branchId, array $roles, string $type, string $title, string $body, string $url, LensOrder $order, User $by): void
    {
        $clinicId = app(TenantContext::class)->clinicId();
        $userIds = DB::table('branch_user_role as bur')
            ->join('roles as r', 'r.id', '=', 'bur.role_id')
            ->join('branch_user as bu', fn ($join) => $join->on('bu.branch_id', '=', 'bur.branch_id')->on('bu.user_id', '=', 'bur.user_id'))
            ->join('clinic_user as cu', 'cu.user_id', '=', 'bur.user_id')
            ->where('bur.branch_id', $branchId)->where('cu.clinic_id', $clinicId)
            ->where('bu.status', 'active')->where('cu.status', 'active')
            ->whereIn('r.name', $roles)->where('bur.user_id', '!=', $by->id)
            ->distinct()->pluck('bur.user_id');

        foreach ($userIds as $userId) {
            $notification = AppNotification::create([
                'user_id' => $userId, 'type' => $type, 'title' => $title, 'body' => $body,
                'icon' => 'fas fa-glasses', 'icon_color' => 'text-info',
                'action_url' => parse_url($url, PHP_URL_PATH) ?: $url, 'data' => ['order_id' => $order->id],
            ]);
            $notification->forceFill(['branch_id' => $branchId])->save();
        }
    }
}
