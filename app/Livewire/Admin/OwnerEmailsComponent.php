<?php

namespace App\Livewire\Admin;

use App\Models\OwnerEmail;
use App\Services\OwnerMailer;
use App\Services\OwnerSummaryService;
use App\Support\OwnerReportSchedule;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Livewire\Component;

/**
 * Settings > Owner Emails: where the clinic's emails go, which summaries its plan includes,
 * when each summary goes, and what has been sent. The owner email is the billing email and the
 * platform decides the summaries per plan; the owner picks each one's hour (8 AM–7 PM) and
 * whether it covers the same day/week/month or the one before (OwnerReportSchedule).
 */
class OwnerEmailsComponent extends Component
{
    /** Shown on the optical Settings page (optical styling) rather than the clinic Settings tabs. */
    #[\Livewire\Attributes\Locked]
    public bool $optical = false;

    /** @var array<string, array{on: bool, hour: int, timing: string}> */
    public array $schedule = [];

    public function mount(): void
    {
        abort_unless(\App\Support\Access\Access::can('settings.manage'), 403);
        $this->schedule = OwnerReportSchedule::all(app(TenantContext::class)->requireClinic());
    }

    /** Save when each sales summary goes. */
    public function saveSchedule(): void
    {
        abort_unless(\App\Support\Access\Access::can('settings.manage'), 403);
        $this->validate([
            'schedule.*.hour' => 'required|integer|min:' . OwnerReportSchedule::FIRST_HOUR . '|max:' . OwnerReportSchedule::LAST_HOUR,
            'schedule.*.timing' => 'required|in:' . implode(',', OwnerReportSchedule::TIMINGS),
        ], [], ['schedule.*.hour' => 'time', 'schedule.*.timing' => 'timing']);

        $clinic = app(TenantContext::class)->requireClinic();
        $clinic->forceFill(['owner_report_schedule' => OwnerReportSchedule::normalise($this->schedule)])->save();
        $this->schedule = OwnerReportSchedule::all($clinic);
        $this->dispatch('notify', type: 'success', message: 'Email times saved.');
    }

    /** Send yesterday's daily summary now, to check the owner email works. */
    public function sendTest(OwnerSummaryService $summaries): void
    {
        abort_unless(\App\Support\Access\Access::can('settings.manage'), 403);
        $clinic = app(TenantContext::class)->requireClinic();
        if (! OwnerMailer::ownerEmail($clinic)) {
            $this->dispatch('notify', type: 'error', message: 'Add an owner email under Subscription → Billing profile first.');
            return;
        }

        $local = Carbon::now($clinic->default_timezone ?: config('app.timezone'));
        [$from, $to] = OwnerSummaryService::period('daily', $local);
        $status = $summaries->send($clinic, 'daily', $from, $to, 'test:' . now()->format('YmdHisv'));
        $this->dispatch('notify', ...$status === OwnerEmail::SENT
            ? ['type' => 'success', 'message' => 'Test summary sent to ' . OwnerMailer::ownerEmail($clinic) . '.']
            : ['type' => 'error', 'message' => 'The email could not be sent. See the list below for the reason.']);
    }

    public function render(OwnerSummaryService $summaries)
    {
        $clinic = app(TenantContext::class)->requireClinic();

        return view($this->optical ? 'livewire.optical.owner-emails-panel' : 'livewire.admin.owner-emails-component', [
            'ownerEmail' => OwnerMailer::ownerEmail($clinic),
            'timezone' => $clinic->default_timezone ?: config('app.timezone'),
            'hours' => OwnerReportSchedule::hourOptions(),
            // The daily summary can wait for the day close at the till only with the cash book.
            'cashBook' => $summaries->includes($clinic, \App\Support\Feature::CASH_BOOK),
            // Hosted: quiet days (Sunday) wake the server once, at the last day hour.
            'quietNote' => config('tenancy.enabled') && \App\Support\HostedSchedule::quietDays() !== []
                ? 'On Sundays the server wakes once, so emails due that day arrive at ' . \Illuminate\Support\Carbon::today()->setTime(\App\Support\HostedSchedule::hours()[1], 0)->format('g A') . ' (7 PM ones at 7 PM).'
                : null,
            'included' => collect(OwnerSummaryService::PERIODS + ['alerts' => \App\Support\Feature::MORNING_ALERTS])->map(fn ($feature) => $summaries->includes($clinic, $feature))->all(),
            // Emails about this clinic sent to the platform's own inbox aren't the clinic's to see.
            'emails' => OwnerEmail::where('clinic_id', $clinic->id)->where('kind', 'not like', 'platform\_%')->latest('id')->limit(25)->get(),
        ]);
    }
}
