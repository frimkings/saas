<?php

namespace App\Services\Messaging;

use App\Jobs\RunSmsBroadcast;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\SmsBroadcast;
use App\Models\SmsLog;
use App\Models\SmsTemplate;
use App\Services\SmsService;
use App\Support\Messaging\PhoneNumber;
use App\Support\Messaging\SmsAvailability;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sends a Communications → Broadcast in batches, oldest patient first, remembering where it got to.
 * Hosted clinics run the batches in the queue one after another; installs with no queue worker have
 * the open Broadcast page ask for the next batch. Either way no single request has to reach everyone.
 *
 * A number that already got this exact text as a broadcast in the last ALREADY_HAD_DAYS is skipped:
 * the same patient again, or family members sharing one phone. So sending the same message again
 * after a run was cut off only reaches the people still waiting.
 */
class SmsBroadcastRunner
{
    public const ALREADY_HAD_DAYS = 14;
    public const QUEUE_BATCH = 200;
    public const PAGE_BATCH = 40;
    /** This many failures one after another means something is wrong for everyone, not one number. */
    private const FAILURES_IN_A_ROW = 20;
    private const LOCK_MINUTES = 5;

    /** Patients in the chosen group with a number, leaving out those who asked for no SMS or no marketing. */
    public static function audience(string $audience, ?int $customMonths = null): Builder
    {
        $query = Patient::whereNotNull('contact')->where('contact', '!=', '')
            ->where(fn ($q) => $q->whereNull('sms_opt_out')->orWhere('sms_opt_out', false))
            ->where(fn ($q) => $q->whereNull('marketing_opt_out')->orWhere('marketing_opt_out', false));
        $today = now();

        if ($audience === 'this_year') {
            $query->whereHas('consultations', fn ($q) => $q->whereYear('created_at', $today->year));
        } elseif ($audience === 'last_24_months') {
            $query->whereHas('consultations', fn ($q) => $q->where('created_at', '>=', $today->copy()->subMonths(24)));
        } elseif ($audience === 'custom') {
            $months = max(1, (int) ($customMonths ?? 24));
            $query->whereHas('consultations', fn ($q) => $q->where('created_at', '>=', $today->copy()->subMonths($months)));
        }

        return $query;
    }

    /** The send still going (or stalled) for this clinic, if any. */
    public static function current(): ?SmsBroadcast
    {
        return SmsBroadcast::where('status', 'running')->latest('id')->first();
    }

    public function start(string $message, ?string $occasion, string $audience, ?int $customMonths, ?int $userId): SmsBroadcast
    {
        $broadcast = SmsBroadcast::create([
            'user_id' => $userId, 'message' => $message, 'occasion' => $occasion ?: null, 'audience' => $audience,
            'custom_months' => $audience === 'custom' ? $customMonths : null, 'status' => 'running',
            'total' => self::audience($audience, $customMonths)->count(),
        ]);
        $this->carryOn($broadcast);

        return $broadcast;
    }

    /** Hand the next batch to the queue, or (no queue) leave it for the open page to ask for. */
    public function carryOn(SmsBroadcast $broadcast): void
    {
        if ($broadcast->status === 'running' && app(MessageDispatcher::class)->queues()) {
            app(MessageDispatcher::class)->dispatch(new RunSmsBroadcast($broadcast->id));
        }
    }

    /** True when no batch has moved it on for a while: the queue lost it. */
    public static function stalled(SmsBroadcast $broadcast): bool
    {
        return $broadcast->status === 'running'
            && ($broadcast->locked_until === null || $broadcast->locked_until->isPast())
            && $broadcast->updated_at->lt(now()->subMinutes(3));
    }

    public function stop(SmsBroadcast $broadcast, string $reason): void
    {
        SmsBroadcast::whereKey($broadcast->id)->where('status', 'running')
            ->update(['status' => 'stopped', 'stop_reason' => mb_substr($reason, 0, 250), 'locked_until' => null, 'updated_at' => now()]);
        $broadcast->refresh();
    }

    /** Pick a stopped send up where it left off. */
    public function resume(SmsBroadcast $broadcast): void
    {
        SmsBroadcast::whereKey($broadcast->id)->where('status', 'stopped')
            ->update(['status' => 'running', 'stop_reason' => null, 'locked_until' => null, 'updated_at' => now()]);
        $broadcast->refresh();
        $this->carryOn($broadcast);
    }

    /** Send the next batch. Only one batch of a send runs at a time; a second caller just returns. */
    public function runBatch(SmsBroadcast $broadcast, int $size): bool
    {
        $claimed = SmsBroadcast::whereKey($broadcast->id)->where('status', 'running')
            ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<', now()))
            ->update(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)]);
        if (! $claimed) return false;

        try {
            $broadcast->refresh();
            $this->send($broadcast, $size);
        } finally {
            SmsBroadcast::whereKey($broadcast->id)->update(['locked_until' => null]);
            $broadcast->refresh();
        }

        return true;
    }

    private function send(SmsBroadcast $broadcast, int $size): void
    {
        if (! SmsService::planIncludesPatientMessages()) {
            $this->stop($broadcast, 'Patient SMS is not included in your plan.');
            return;
        }
        $availability = SmsAvailability::check();
        if (! $availability['available']) {
            $this->stop($broadcast, $availability['reason']);
            return;
        }

        $patients = self::audience($broadcast->audience, $broadcast->custom_months)
            ->where('patients.id', '>', $broadcast->last_patient_id)->orderBy('patients.id')->limit($size)
            ->with('homeBranch')->get(['id', 'name', 'contact', 'home_branch_id']);

        $clinic = Setting::getSettings()->clinic_name ?? 'the clinic';
        $texts = [];
        foreach ($patients as $patient) {
            $texts[$patient->id] = SmsTemplate::fillMessage($broadcast->message,
                ['[NAME]' => $patient->name, '[CLINIC]' => $clinic, '[OCCASION]' => (string) $broadcast->occasion], $patient->homeBranch);
        }
        $had = $this->alreadyHad($patients->map(fn ($p) => PhoneNumber::normalize($p->contact))->unique()->all());

        $sms = new SmsService();
        $inARow = 0;
        foreach ($patients as $patient) {
            $key = self::key(PhoneNumber::normalize($patient->contact), $texts[$patient->id]);
            if (isset($had[$key])) {
                $broadcast->already_had++;
            } else {
                try {
                    $result = $sms->send($patient->contact, $texts[$patient->id], $patient->id, 'custom_broadcast');
                } catch (\Throwable $e) {
                    // One patient's bad record must not stop the send for everyone after them.
                    report($e);
                    $result = ['success' => false, 'error' => 'Could not send: ' . $e->getMessage()];
                }
                if ($result['success']) {
                    $broadcast->sent++;
                    $had[$key] = true;
                    $inARow = 0;
                } else {
                    $broadcast->failed++;
                    $inARow++;
                    // Out of credits, paused, gateway gone: stop here and keep this patient for the resume.
                    $now = SmsAvailability::check();
                    if (! $now['available'] || $inARow >= self::FAILURES_IN_A_ROW) {
                        // Not this number's fault when SMS itself stopped: it is tried again on resume.
                        if (! $now['available']) $broadcast->failed--;
                        $broadcast->save();
                        $this->stop($broadcast, ! $now['available'] ? $now['reason']
                            : "Stopped after {$inARow} failures in a row: " . ($result['error'] ?? 'unknown error'));
                        return;
                    }
                }
            }
            $broadcast->last_patient_id = $patient->id;
            $broadcast->save();
        }

        if ($patients->count() < $size) {
            $broadcast->forceFill(['status' => 'finished', 'finished_at' => now()])->save();
        } else {
            $broadcast->touch();
        }
    }

    /** Numbers that already got a broadcast in the last few days, keyed by number + exact text. */
    private function alreadyHad(array $numbers): array
    {
        if (! $numbers) return [];
        $had = [];
        SmsLog::where('template_key', 'custom_broadcast')->whereIn('recipient', $numbers)
            ->whereIn('status', ['queued', 'sent'])->where('created_at', '>=', now()->subDays(self::ALREADY_HAD_DAYS))
            ->get(['recipient', 'message'])
            ->each(function ($log) use (&$had) { $had[self::key($log->recipient, $log->message)] = true; });

        return $had;
    }

    private static function key(string $number, string $text): string
    {
        return $number . '|' . md5(trim($text));
    }
}
