<?php

namespace App\Services;

use App\Mail\OwnerNoticeMail;
use App\Models\Branch;
use App\Models\ClearanceRevokeLog;
use App\Models\Clinic;
use App\Models\DiscountApprovalRequest;
use App\Models\OpticalStockCount;
use App\Models\PasswordResetRequest;
use App\Models\RefundLog;
use App\Models\Sales;
use App\Models\SubscriptionChangeRequest;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Approval emails to the clinic owner: something is waiting for a decision (a discount, a
 * refund, a staff password reset), or the platform has decided on the clinic's plan change.
 * The button opens the screen where the decision is made.
 */
class OwnerAlerts
{
    public function __construct(private readonly OwnerMailer $mailer) {}

    public function discountRequested(DiscountApprovalRequest $request): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $request->loadMissing(['cashier', 'patient']);
        $money = fn ($amount) => $this->money($clinic, $amount);
        $discount = $request->discount_type === 'percentage'
            ? rtrim(rtrim(number_format((float) $request->discount_value, 2), '0'), '.') . '% (' . $money($request->discount_amount) . ')'
            : $money($request->discount_amount);

        $this->notice($clinic, 'discount_request', 'discount:' . $request->id,
            'Discount waiting for approval',
            ($request->cashier?->name ?? 'A staff member') . ' asked to give a discount and needs your approval before the sale can go through.',
            array_filter([
                'Requested by' => $request->cashier?->name,
                'Customer' => $request->patient?->name ?? 'Walk-in',
                'Discount' => $discount,
                'Sale total' => $money($request->gross_amount),
                'After discount' => $money($request->final_amount),
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'Review discount', route('admin.approvals', ['type' => 'discount']));
    }

    public function refundRequested(RefundLog $refund, Sales $sale): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $type = $refund->request_type === 'void' ? 'Void' : 'Refund';

        $this->notice($clinic, 'refund_request', 'refund:' . $refund->id,
            "{$type} waiting for approval",
            (auth()->user()?->name ?? 'A staff member') . ' asked to ' . strtolower($type) . ' a sale. Nothing is paid back until you approve it.',
            array_filter([
                'Requested by' => auth()->user()?->name,
                'Transaction' => '#' . $sale->transaction_id,
                'Sale total' => $this->money($clinic, $sale->total_amount),
                'Reason' => RefundLog::REASON_CODES[$refund->reason_code] ?? null,
                'Note' => $refund->reason,
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'Review ' . strtolower($type), route('admin.approvals', ['type' => 'refund']));
    }

    /** A staff member asked for a password reset: every clinic they work at is told. */
    public function passwordResetRequested(PasswordResetRequest $request): void
    {
        $user = User::where('email', $request->email)->first();
        if (! $user) return;
        foreach ($this->resetInboxes($user) as [$clinic, $branches]) {
            $this->notice($clinic, 'password_reset_request', 'password_reset:' . $request->id,
                'Password reset waiting for approval',
                "{$user->name} forgot their password and asked for a reset. They can't sign in until you approve it.",
                array_filter(['Staff member' => $user->name, 'Email' => $user->email, 'Branches' => $branches,
                    'Requested' => $request->created_at?->timezone($this->timezone($clinic))->format('d M Y, g:i A')]),
                'Review request', route('admin.approvals', ['type' => 'password_reset']),
                "If {$user->name} didn't ask for this, reject it and let them know.");
        }
    }

    /**
     * A password reset link went to someone's own inbox: from "Forgot password" ($by null), or sent
     * by a manager. Nothing to approve; the owner is told so a reset nobody asked for is noticed.
     * Not when the owner sent it themselves.
     */
    public function passwordResetEmailed(User $user, ?User $by): void
    {
        if ($by?->hasRole('Super Admin')) return;
        foreach ($this->resetInboxes($user) as [$clinic, $branches]) {
            $this->notice($clinic, 'password_reset_emailed', 'password_reset_emailed:' . $user->id . ':' . now()->format('YmdHi'),
                'Password reset link sent',
                $by ? "{$by->name} emailed {$user->name} a link to choose a new password." : "{$user->name} used \"Forgot password\", so a link to choose a new password went to their email.",
                array_filter(['Staff member' => $user->name, 'Email' => $user->email, 'Branches' => $branches, 'Sent by' => $by?->name,
                    'When' => now()->timezone($this->timezone($clinic))->format('d M Y, g:i A')]),
                'View staff', route('admin.users'),
                "Nothing to do if this was expected. If {$user->name} didn't ask for it, their password has not changed; check with them.");
        }
    }

    /**
     * Who hears about a person's password reset: one email per owner inbox, not one per branch (an
     * owner's branches share an inbox), and never the person's own inbox: their reset email already
     * tells them. Each entry is [the first clinic for that inbox, its branch names when there are several].
     */
    private function resetInboxes(User $user): array
    {
        $own = strtolower(trim((string) $user->email));
        $byInbox = [];
        $clinics = $user->clinics()->where('clinics.status', 'active')->wherePivot('status', 'active')->orderBy('clinics.id')->get();
        foreach ($clinics as $clinic) {
            $inbox = OwnerMailer::ownerEmail($clinic);
            if ($inbox === null || $inbox === $own) continue;
            $byInbox[$inbox][] = $clinic;
        }

        return array_values(array_map(fn (array $list) => [$list[0], count($list) > 1 ? collect($list)->pluck('name')->implode(', ') : null], $byInbox));
    }

    /** The platform approved or rejected the clinic's request to change plan. */
    public function planRequestReviewed(SubscriptionChangeRequest $request): void
    {
        $request->loadMissing(['clinic', 'requestedPlan']);
        if (! $request->clinic || ! in_array($request->status, ['approved', 'rejected'], true)) return;
        $approved = $request->status === 'approved';

        $this->notice($request->clinic, 'plan_request_' . $request->status, 'plan_request:' . $request->id . ':' . $request->status,
            $approved ? 'Your plan change was approved' : 'Your plan change was not approved',
            $approved
                ? ($request->review_notes === 'Applied now.'
                    ? 'Your request to change plan was approved. The new plan and its features apply now.'
                    : 'Your request to change plan was approved. The new plan starts at the end of your current billing period.')
                : 'Your request to change plan was not approved. Your current plan continues unchanged.',
            array_filter([
                'Requested plan' => $request->requestedPlan?->name,
                'Billing' => $request->billing_interval ? ucfirst($request->billing_interval) : null,
                'Note' => $request->review_notes,
            ]),
            'View subscription', route('admin.subscription'));
    }

    /** A cashier asked to revoke a patient's clearance. */
    public function revokeRequested(ClearanceRevokeLog $log, string $patientName): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;

        $this->notice($clinic, 'revoke_request', 'revoke:' . $log->id,
            'Clearance revoke waiting for approval',
            (auth()->user()?->name ?? 'A staff member') . " asked to revoke {$patientName}'s clearance. It stays in place until you approve.",
            array_filter([
                'Requested by' => auth()->user()?->name,
                'Patient' => $patientName,
                'Reason' => $log->reason,
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'Review request', route('admin.approvals', ['type' => 'revoke']));
    }

    /** SMS credits fell below the warning level: patients stop getting messages when they run out. */
    public function smsCreditsLow(int $clinicId, int $balance): void
    {
        $clinic = Clinic::find($clinicId);
        if (! $clinic) return;

        $this->notice($clinic, 'sms_credits_low', 'sms_low:' . now()->toDateString(),
            'SMS credits are running low',
            "Only {$balance} SMS credits are left. When they run out, patients stop getting appointment, receipt and collection messages.",
            ['Credits left' => number_format($balance)],
            'Buy SMS credits', route('admin.sms-settings'));
    }

    /** An add-on was switched on for the clinic, with what it costs now and from the next renewal. */
    public function addonAdded(\App\Models\ClinicAddon $addon, ?\App\Models\PlatformInvoice $invoice): void
    {
        $clinic = Clinic::find($addon->clinic_id);
        if (! $clinic) return;
        $monthly = (float) $addon->monthly_price;

        $this->notice($clinic, 'addon_added', 'addon_added:' . $addon->id, "{$addon->name()} has been added",
            "{$addon->name()} is now switched on for {$clinic->name}." . ($invoice ? ' The rest of this billing period is charged now; after that it is added to each renewal.' : ''),
            array_filter([
                'Add-on' => $addon->name(),
                'Price' => $monthly > 0 ? $addon->currency . ' ' . number_format($monthly, 2) . ' a month' : 'Free',
                'Charged now' => $invoice ? $invoice->currency . ' ' . number_format((float) $invoice->total, 2) . " (invoice {$invoice->number}, due {$invoice->due_date?->format('j M Y')})" : null,
            ]),
            'View subscription', route('admin.subscription'));
    }

    /** An add-on was cancelled; it keeps working until the end of the paid period. */
    public function addonCancelled(\App\Models\ClinicAddon $addon): void
    {
        $clinic = Clinic::find($addon->clinic_id);
        if (! $clinic) return;
        $until = $addon->ends_at?->timezone($clinic->default_timezone ?: config('app.timezone'));

        $this->notice($clinic, 'addon_cancelled', 'addon_cancelled:' . $addon->id, "{$addon->name()} has been cancelled",
            $until && $until->isFuture()
                ? "{$addon->name()} keeps working until {$until->format('j M Y')}, the end of the period already paid for. It won't be charged again."
                : "{$addon->name()} has been switched off and won't be charged again.",
            ['Add-on' => $addon->name(), 'Works until' => $until?->format('j M Y')],
            'View subscription', route('admin.subscription'));
    }

    /** The platform turned down the clinic's request for an add-on. */
    public function addonRequestRejected(\App\Models\ClinicAddonRequest $request): void
    {
        $clinic = Clinic::find($request->clinic_id);
        if (! $clinic) return;

        $this->notice($clinic, 'addon_request_rejected', 'addon_request:' . $request->id . ':rejected', "Your request for {$request->name()} was not approved",
            "The platform did not approve {$clinic->name}'s request for {$request->name()}. Reply to this email if you'd like to discuss it.",
            array_filter(['Add-on' => $request->name(), 'Note' => $request->review_notes]),
            'View subscription', route('admin.subscription'));
    }

    /**
     * Attendance terminals that have stopped sending: one email per terminal per silence.
     * Safe to run every hour. Returns how many terminals were reported on.
     */
    public function terminalsSilent(Clinic $clinic, ?\Illuminate\Support\Carbon $now = null): int
    {
        $local = ($now ?? now())->copy()->setTimezone($this->timezone($clinic));
        $found = 0;
        \App\Support\Tenancy\ActAsClinic::eachBranch($clinic, function (Branch $branch) use ($clinic, $local, &$found) {
            if (! LicenseService::has(\App\Support\Feature::ATTENDANCE)) return;
            foreach (\App\Models\AttendanceDevice::silent($local) as $device) {
                $last = $device->last_seen_at->copy()->setTimezone($local->getTimezone());
                $this->notice($clinic, 'attendance_terminal_silent', "terminal:{$device->id}:" . $last->format('YmdHi'),
                    'Attendance terminal not sending',
                    "No punches have been received from {$device->name} since {$last->format('D j M, g:i A')}. Either the terminal is cut off or nobody has punched.",
                    ['Terminal' => $device->name, 'Branch' => $branch->name, 'Last heard from' => $last->format('D j M Y, g:i A')],
                    'Open attendance', route('admin.attendance'),
                    'Check it has power and is on the network. Punches made meanwhile stay on the terminal and normally arrive once it is back.');
                $found++;
            }
        });

        return $found;
    }

    /** A staff member asked for leave from their profile. */
    public function leaveRequested(\App\Models\AttendanceLeave $leave): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $leave->loadMissing('staff');
        $name = $leave->staff?->name ?? 'A staff member';

        $this->notice($clinic, 'leave_request', 'leave:' . $leave->id,
            'Leave waiting for approval',
            "{$name} asked for time off. It does not count on their attendance until you or a manager approves it.",
            array_filter([
                'Staff member' => $name,
                'When' => $leave->when(),
                'Type' => $leave->typeName(),
                'Reason' => $leave->note,
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'Review leave', route('admin.attendance'));
    }

    /** The answer to a leave request, to the person who asked (when their account has an email). */
    public function leaveReviewed(\App\Models\AttendanceLeave $leave): void
    {
        $clinic = $this->currentClinic();
        $asker = $leave->requested_by ? User::find($leave->requested_by) : null;
        if (! $clinic || ! $asker) return;
        $approved = $leave->status === \App\Models\AttendanceLeave::APPROVED;
        $heading = $approved ? 'Your leave was approved' : 'Your leave was not approved';

        $this->mailer->sendToAddress($clinic, $asker->email, 'leave_' . $leave->status, 'leave:' . $leave->id . ':' . $leave->status, $heading . ' - ' . $clinic->name,
            fn () => new OwnerNoticeMail($clinic->name, $heading,
                $approved ? 'Your request for time off was approved. It now shows on your attendance.' : 'Your request for time off was not approved, so you are expected at work as usual.',
                array_filter(['When' => $leave->when(), 'Type' => $leave->typeName(), 'Decided by' => auth()->user()?->name, 'Note' => $leave->review_note]),
                'My attendance', route('user.profile')));
    }

    /** A branch has used 80% of its SMS limit. */
    public function branchSmsLow(Branch $branch): void
    {
        $this->branchSmsNotice($branch, 'low', "{$branch->name} is running low on SMS",
            "{$branch->name} has used {$branch->sms_used} of its {$branch->sms_limit} SMS. When it runs out, its messages to patients stop until you add more.");
    }

    /** A branch has used all of its SMS limit: its messages have stopped. */
    public function branchSmsOut(Branch $branch): void
    {
        $this->branchSmsNotice($branch, 'out', "{$branch->name} has run out of SMS",
            "{$branch->name} has used all {$branch->sms_limit} of its SMS, so its messages to patients (receipts, reminders, collection messages) are not being sent. Add more to start them again.");
    }

    private function branchSmsNotice(Branch $branch, string $level, string $heading, string $intro): void
    {
        $clinic = Clinic::find($branch->clinic_id);
        if (! $clinic) return;

        $this->notice($clinic, 'branch_sms_' . $level, "branch_sms:{$branch->id}:{$level}:{$branch->sms_limit}", $heading, $intro,
            ['Branch' => $branch->name, 'Used' => number_format($branch->sms_used), 'Limit' => number_format($branch->sms_limit),
                'Left' => number_format(max(0, $branch->sms_limit - $branch->sms_used)), 'Clinic credits' => number_format(app(\App\Services\Messaging\SmsCreditService::class)->balance($clinic->id))],
            'Add SMS for ' . $branch->name, route('admin.sms-settings'));
    }

    /** Someone joined the clinic's staff. */
    public function staffAdded(User $staff, array $roles): void
    {
        $this->staffNotice($staff, 'added', 'New staff member added',
            (auth()->user()?->name ?? 'Someone') . " added {$staff->name} to the clinic's staff.", $roles);
    }

    /**
     * Staff added in bulk from a CSV file: one email for the whole import.
     *
     * @param  array<int, array{name: string, email: string, role: string}>  $people
     */
    public function staffImported(array $people): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic || ! $people) return;
        $count = count($people);
        $admins = array_values(array_filter($people, fn ($person) => in_array($person['role'], self::ADMIN_ROLES, true)));
        $details = [];
        foreach (array_slice($people, 0, 10) as $person) {
            $details[$person['name']] = $person['role'] . ' · ' . $person['email'];
        }
        if ($count > 10) $details['And'] = ($count - 10) . ' more';

        $this->notice($clinic, 'staff_imported', 'staff:imported:' . now()->format('YmdHisv'),
            $count === 1 ? '1 staff member imported' : "{$count} staff members imported",
            (auth()->user()?->name ?? 'Someone') . " added {$count} " . ($count === 1 ? 'person' : 'people') . " to the clinic's staff from a spreadsheet."
                . ($admins ? ' ' . count($admins) . ' of them ' . (count($admins) === 1 ? 'has' : 'have') . ' admin access: ' . implode(', ', array_column($admins, 'name')) . '.' : ''),
            $details,
            'View staff', route('admin.users'),
            "If you didn't expect this, check with " . (auth()->user()?->name ?? 'your team') . '.');
    }

    /** Someone was given Manager or Super Admin rights. */
    public function staffPromoted(User $staff, array $roles): void
    {
        $this->staffNotice($staff, 'promoted', 'Staff member given admin access',
            (auth()->user()?->name ?? 'Someone') . " gave {$staff->name} " . implode(' and ', array_intersect(self::ADMIN_ROLES, $roles)) . ' access. They can now manage staff and see the business figures.', $roles);
    }

    /**
     * Someone's own access went up (phase 4 switches): the owner hears about every increase.
     *
     * @param  list<string>  $added  permission labels switched on beyond the role
     */
    public function accessIncreased(User $staff, array $added): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic || ! $added) return;

        $details = [
            'Name' => $staff->name,
            'Email' => $staff->email,
            'Now allowed' => implode('; ', array_slice($added, 0, 10)) . (count($added) > 10 ? '; and ' . (count($added) - 10) . ' more' : ''),
            'Done by' => auth()->user()?->name,
        ];

        $this->notice($clinic, 'staff_access_increased', "staff:access:{$staff->id}:" . now()->format('YmdHisv'),
            'Staff member given more access',
            (auth()->user()?->name ?? 'Someone') . " gave {$staff->name} access beyond their role.",
            array_filter($details),
            'View their access', route('admin.users.access', $staff),
            "If you didn't expect this, check with " . (auth()->user()?->name ?? 'your team') . '.');
    }

    /** Someone was removed from the clinic's staff. */
    public function staffRemoved(User $staff): void
    {
        $this->staffNotice($staff, 'removed', 'Staff member removed',
            (auth()->user()?->name ?? 'Someone') . " removed {$staff->name} from the clinic's staff. They can no longer sign in here.", []);
    }

    /** A stock count was approved and stock was corrected: the owner sees what went missing. */
    public function stockCountApproved(OpticalStockCount $count): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $count->loadMissing('lines.product');
        $lines = $count->lines->filter(fn ($line) => $line->variance());
        if ($lines->isEmpty()) return;

        $short = $lines->filter(fn ($line) => $line->variance() < 0);
        $over = $lines->filter(fn ($line) => $line->variance() > 0);
        $value = fn ($set) => $set->sum(fn ($line) => abs($line->variance()) * (float) $line->unit_cost);
        $worst = $short->sortBy(fn ($line) => $line->variance() * (float) $line->unit_cost)->take(3)
            ->map(fn ($line) => ($line->product?->name ?? 'Item') . ' (' . $line->variance() . ')')->implode(', ');

        $this->notice($clinic, 'stock_count', 'count:' . $count->id,
            $short->isNotEmpty() ? 'Stock count found missing stock' : 'Stock count found extra stock',
            "Count {$count->count_number} was approved by " . (auth()->user()?->name ?? 'a manager') . ' and stock was corrected to match what was counted.',
            array_filter([
                'Items short' => $short->isNotEmpty() ? $short->sum(fn ($line) => abs($line->variance())) . ' units · ' . $this->money($clinic, $value($short)) . ' at cost' : null,
                'Items over' => $over->isNotEmpty() ? $over->sum(fn ($line) => $line->variance()) . ' units · ' . $this->money($clinic, $value($over)) . ' at cost' : null,
                'Biggest shortfalls' => $worst ?: null,
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'View count', route('optical.stock-counts'),
            $short->isNotEmpty() ? 'Missing stock can mean theft, breakages or sales not recorded. Worth asking the team.' : null);
    }

    /**
     * Staff typed the price of a special-order lens (there was no stock price for it), so
     * the owner can check it covers what the lab will charge.
     *
     * @param  array<string, string>  $eyes  "OS lens" => "SPH -2.00, ADD +2.50 · GHS 180.00"
     */
    public function specialLensPriced(\App\Models\LensOrder $order, array $eyes, string $lens): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $this->notice($clinic, 'special_lens_priced', 'special_lens:'.$order->id,
            'Special-order lens priced by staff',
            (auth()->user()?->name ?? 'Someone')." placed order {$order->order_id} for {$order->display_customer_name} with a special-order lens priced by hand.",
            array_filter(['Lens' => $lens ?: null] + $eyes + ['Order total' => $this->money($clinic, $order->total), 'Branch' => app(TenantContext::class)->branch()?->name]),
            'View orders', route('optical.orders'),
            'Check the price covers what the lab will charge for this lens.');
    }

    /**
     * A paid job needs lenses bought in. Nothing is made until someone puts them on a
     * supplier order, so the owner is told as soon as the order is placed.
     */
    public function specialOrderPlaced(\App\Models\LensOrder $order, string $lenses, float $charged): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;
        $this->notice($clinic, 'special_order_placed', 'special_order:'.$order->id,
            'Special-order lenses to buy',
            ($order->user?->name ?? auth()->user()?->name ?? 'Someone')." placed order {$order->order_id} for {$order->display_customer_name}".((float) $order->paid_amount > 0 ? ' and payment has been taken' : '').". Its lenses are not in stock and need to be ordered from a supplier.",
            array_filter([
                'Lenses' => $lenses,
                'Charged to customer' => $this->money($clinic, $charged),
                'Paid so far' => $this->money($clinic, $order->paid_amount),
                'Promised for' => $order->pickUpDate ? \Illuminate\Support\Carbon::parse($order->pickUpDate)->format('j M Y') : null,
                'Branch' => app(TenantContext::class)->branch()?->name,
            ]),
            'Order the lenses', route('optical.purchasing', ['tab' => 'special']),
            'The job cannot be made until these lenses are on a supplier order and have arrived.');
    }

    private const ADMIN_ROLES = ['Manager', 'Super Admin'];

    /** Whether a role list gives admin access that the old list didn't. */
    public static function grantsAdmin(array $before, array $after): bool
    {
        return array_diff(array_intersect(self::ADMIN_ROLES, $after), $before) !== [];
    }

    private function staffNotice(User $staff, string $event, string $heading, string $intro, array $roles): void
    {
        $clinic = $this->currentClinic();
        if (! $clinic) return;

        $this->notice($clinic, 'staff_' . $event, "staff:{$event}:{$staff->id}:" . now()->format('YmdHis'), $heading, $intro,
            array_filter([
                'Name' => $staff->name,
                'Email' => $staff->email,
                'Roles' => $roles ? implode(', ', $roles) : null,
                'Done by' => auth()->user()?->name,
            ]),
            'View staff', route('admin.users'),
            "If you didn't expect this, check with " . (auth()->user()?->name ?? 'your team') . '.');
    }

    private function notice(Clinic $clinic, string $kind, string $key, string $heading, string $intro, array $details, string $button, string $url, ?string $footnote = null): void
    {
        $this->mailer->send($clinic, $kind, $key, $heading . ' - ' . $clinic->name,
            fn () => new OwnerNoticeMail($clinic->name, $heading, $intro, $details, $button, $url, $footnote));
    }

    private function currentClinic(): ?Clinic
    {
        return app(TenantContext::class)->clinic()
            ?? (config('tenancy.enabled') ? null : \App\Models\Setting::first()?->clinic);
    }

    private function money(Clinic $clinic, $amount): string
    {
        return trim(($clinic->default_currency ?: currency()) . ' ' . number_format((float) $amount, 2));
    }

    private function timezone(Clinic $clinic): string
    {
        return $clinic->default_timezone ?: config('app.timezone');
    }
}
