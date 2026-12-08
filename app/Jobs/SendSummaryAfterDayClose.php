<?php

namespace App\Jobs;

use App\Models\Clinic;
use App\Services\OwnerSummaryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A branch has just closed its day at the till. For an owner whose daily summary waits for the
 * day close, send it now if that was the last branch (OwnerSummaryService::sendDue decides; it
 * goes once, and not before 8 AM). Queued so the cashier is not kept waiting for the email.
 */
class SendSummaryAfterDayClose implements ShouldQueue, RunsOutsideClinicContext
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public array $backoff = [30, 120];

    public function __construct(public int $clinicId) {}

    public function handle(OwnerSummaryService $summaries): void
    {
        $clinic = Clinic::where('status', 'active')->find($this->clinicId);
        if (! $clinic) return;

        $summaries->sendDue($clinic);
    }
}
