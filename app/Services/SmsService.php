<?php

namespace App\Services;

use App\Jobs\SendSmsMessage;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Services\Messaging\BranchSmsLimitReachedException;
use App\Services\Messaging\BranchSmsLimits;
use App\Services\Messaging\InsufficientSmsCreditsException;
use App\Services\Messaging\MessageDispatcher;
use App\Services\Messaging\SmsCreditService;
use App\Services\Messaging\SmsCredentialResolver;
use App\Services\Messaging\SmsDriver;
use App\Services\Messaging\SmsNotConfiguredException;
use App\Support\Messaging\MessageCategory;
use App\Support\Messaging\PhoneNumber;
use App\Support\Messaging\SmsSegments;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SmsService
{
    /**
     * Validate, meter and log an SMS, then hand it to the queue (hosted clinics) or
     * deliver it inline (offline installs, which usually run no queue worker).
     *
     * Returns ['success' => true,  'queued' => bool, 'log_id' => int]
     *      or ['success' => false, 'error' => '...'] (plus 'skipped' => true for opt-outs)
     */
    public function send(string $to, string $message, ?int $patientId = null, ?string $templateKey = null): array
    {
        return $this->accept($to, $message, $patientId, $templateKey, false);
    }

    /** Deliver immediately and report the gateway result (used by the settings "test send"). */
    public function sendNow(string $to, string $message, ?int $patientId = null, ?string $templateKey = null): array
    {
        return $this->accept($to, $message, $patientId, $templateKey, true);
    }

    /**
     * Called by SendSmsMessage (or inline) to push a logged message through the gateway.
     * Credits are returned when the message fails for good; a retryable failure keeps them
     * until the queue gives up ($finalAttempt).
     */
    public function deliver(SmsLog $log, bool $finalAttempt = true): array
    {
        try {
            $credentials = app(SmsCredentialResolver::class)->resolve();
        } catch (SmsNotConfiguredException $e) {
            $log->update(['status' => 'failed', 'success' => false, 'error' => $e->getMessage()]);
            app(SmsCreditService::class)->refund($log);
            app(BranchSmsLimits::class)->giveBack($log);
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $result = app(SmsDriver::class)->send($credentials, $log->recipient, $log->message);

        $log->update([
            'attempts'            => $log->attempts + 1,
            'sender_id'           => $credentials->sender,
            'status'              => $result['success'] ? 'sent' : 'failed',
            'success'             => $result['success'],
            'provider_message_id' => $result['message_id'] ?? null,
            'sent_at'             => $result['success'] ? now() : null,
            'error'               => $result['success'] ? null : ($result['error'] ?? 'Unknown gateway error.'),
        ]);

        if (!$result['success'] && ($finalAttempt || !($result['retryable'] ?? false))) {
            app(SmsCreditService::class)->refund($log);
            app(BranchSmsLimits::class)->giveBack($log);
        }

        return $result['success']
            ? ['success' => true, 'response' => $result['response'] ?? []]
            : ['success' => false, 'error' => $log->error, 'retryable' => $result['retryable'] ?? false];
    }

    /** Check the gateway balance. Hosted clinics use prepaid platform credits instead. */
    public function checkBalance(): array
    {
        if (app(ClinicAccessService::class)->hosted()) {
            return ['success' => false, 'error' => 'SMS credits are bought from the platform. Your credit balance is shown above.'];
        }

        try {
            $credentials = app(SmsCredentialResolver::class)->resolve();
        } catch (SmsNotConfiguredException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return app(SmsDriver::class)->balance($credentials);
    }

    private function accept(string $to, string $message, ?int $patientId, ?string $templateKey, bool $immediate): array
    {
        app(ClinicAccessService::class)->assertWritable();
        $s = Setting::getSettings();

        $phone    = PhoneNumber::normalize($to);
        $segments = SmsSegments::count($message);
        $log      = [
            'patient_id'   => $patientId,
            'template_key' => $templateKey,
            'channel'      => 'sms',
            'recipient'    => $phone,
            'message'      => $message,
            'segments'     => $segments,
        ];

        // Every attempt is logged, including the ones refused here, so staff can see why a patient got nothing.
        // No phone number is longer than 15 digits: refuse it here (the log keeps what fits) rather than fail the save.
        if (strlen($phone) > 15 || strlen($phone) < 9) {
            $log['recipient'] = substr($phone, 0, 30);
            return $this->refused($log, 'failed', 'Not a valid phone number.');
        }
        if (isset($s->sms_enabled) && !$s->sms_enabled) {
            return $this->refused($log, 'skipped', 'SMS notifications are currently paused.');
        }

        // Patient messages come with the plan (Standard and up, the optical shop). A clinic that moved down keeps its
        // switches on, so the sending itself stops here rather than spending credits the plan does not cover.
        if (!self::planIncludesPatientMessages()) {
            return $this->refused($log, 'skipped', 'Patient SMS is not included in your plan.');
        }

        // Surface configuration problems to the caller now rather than failing silently in a worker.
        try {
            $credentials = app(SmsCredentialResolver::class)->resolve($s);
        } catch (SmsNotConfiguredException $e) {
            return $this->refused($log, 'failed', $e->getMessage());
        }

        if ($reason = $this->optOutReason($patientId, $templateKey)) {
            SmsLog::create($log + ['status' => 'skipped', 'success' => false, 'error' => $reason]);
            return ['success' => false, 'skipped' => true, 'error' => $reason];
        }

        $log += ['status' => 'queued', 'success' => false];
        $limits = app(BranchSmsLimits::class);
        $branchId = $limits->branchFor($patientId, $templateKey);
        $clinicId = SmsLog::clinicIdForWrite();

        // The branch's share and the clinic wallet are both taken in one transaction: if either
        // is short, nothing is counted and nothing is sent.
        try {
            [$log, $taken] = DB::transaction(function () use ($log, $limits, $branchId, $segments, $credentials, $clinicId) {
                $taken = $limits->take($branchId, $segments);
                // Hosted clinics pay for platform SMS with prepaid credits, taken under a wallet lock.
                $log = $credentials->platformManaged
                    ? app(SmsCreditService::class)->charge($clinicId, $segments, fn () => SmsLog::create($log))
                    : SmsLog::create($log);
                if ($branchId) $log->forceFill(['branch_id' => $branchId, 'branch_counted' => $taken ? $segments : 0])->save();

                return [$log, $taken];
            });
        } catch (BranchSmsLimitReachedException $e) {
            $skipped = SmsLog::create(['status' => 'skipped', 'success' => false, 'error' => $e->getMessage()] + $log);
            if ($branchId) $skipped->forceFill(['branch_id' => $branchId])->save();
            $this->notifyBranchLimitReached($clinicId, $e->branchName);
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (InsufficientSmsCreditsException $e) {
            $this->notifyCreditsExhausted($clinicId);
            $refused = $this->refused($log, 'failed', $e->getMessage());
            if ($branchId) SmsLog::whereKey($refused['log_id'])->update(['branch_id' => $branchId]);

            return $refused;
        }
        $limits->announce($taken);

        if ($immediate || !app(MessageDispatcher::class)->queues()) {
            return $this->deliver($log) + ['queued' => false, 'log_id' => $log->id];
        }

        app(MessageDispatcher::class)->dispatch(new SendSmsMessage($log->id));

        return ['success' => true, 'queued' => true, 'log_id' => $log->id];
    }

    /** Log an SMS that was not sent (no credit used) and report why. */
    /** SMS and WhatsApp to patients: with patient messages or SMS campaigns on the plan (or an add-on). */
    public static function planIncludesPatientMessages(): bool
    {
        return LicenseService::has(\App\Support\Feature::PATIENT_MESSAGES) || LicenseService::has(\App\Support\Feature::SMS_CAMPAIGNS);
    }

    private function refused(array $log, string $status, string $reason): array
    {
        $row = SmsLog::create(['status' => $status, 'success' => false, 'error' => $reason] + $log);

        return ['success' => false, 'error' => $reason, 'log_id' => $row->id];
    }

    /** Tell clinic admins once a day per branch that the branch's SMS share is used up. */
    private function notifyBranchLimitReached(int $clinicId, string $branchName): void
    {
        if (!Cache::add("sms-branch-limit:{$clinicId}:{$branchName}:" . now()->toDateString(), true, now()->endOfDay())) {
            return;
        }

        NotificationService::sendToRoles(
            ['Super Admin'],
            'sms_branch_limit_reached',
            "{$branchName} is out of SMS",
            "{$branchName} has used its SMS limit, so its messages are not being sent. Add more in Communications → SMS Credits & Sending.",
            'fas fa-sms',
            'text-danger',
            route('admin.sms-settings', [], absolute: false)
        );
    }

    /** Tell clinic admins once a day (per branch) that sends are being refused, instead of once per patient. */
    private function notifyCreditsExhausted(int $clinicId): void
    {
        $branchId = app(TenantContext::class)->branchId();
        if (!Cache::add("sms-credits-exhausted:{$clinicId}:{$branchId}:" . now()->toDateString(), true, now()->endOfDay())) {
            return;
        }

        NotificationService::sendToRoles(
            ['Super Admin'],
            'sms_credits_exhausted',
            'Out of SMS credits',
            'SMS messages are not being sent because the clinic has run out of SMS credits. Buy a bundle in Communications → SMS Credits & Sending; WhatsApp links and email are unaffected.',
            'fas fa-sms',
            'text-danger',
            route('admin.sms-settings', [], absolute: false)
        );
    }

    private function optOutReason(?int $patientId, ?string $templateKey): ?string
    {
        $patient = $patientId ? Patient::find($patientId) : null;

        if (!$patient) {
            return null;
        }

        if ($patient->sms_opt_out) {
            return 'Patient has opted out of SMS messages.';
        }

        if ($patient->marketing_opt_out && MessageCategory::for($templateKey) === MessageCategory::MARKETING) {
            return 'Patient has opted out of marketing messages.';
        }

        return null;
    }
}
