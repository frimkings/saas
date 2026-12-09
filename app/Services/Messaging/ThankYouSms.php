<?php

namespace App\Services\Messaging;

use App\Models\Patient;
use App\Models\Sales;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\SmsTemplate;
use App\Services\SmsService;
use App\Support\Messaging\SmsAvailability;
use App\Support\Receipts\InsuredReceiptSms;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/**
 * "Thank you for visiting" — a sign-off SMS sent straight after a sale at the till.
 *  - The message is switched on and worded under Communications → Messages (thank_you_visit).
 *  - Once per patient per clinic day, whatever number of sales they make.
 *  - Part-paid bills and insurance patients: owner switches in Settings → Receipts
 *    (thank_you_sms_part_paid, thank_you_sms_insured; both on by default). Unpaid bills never.
 *  - [NEXT_VISIT] is the next eye exam date the doctor set; with none, the sentence holding it
 *    is left out so the text never shows a gap.
 *  - A thank-you that carried the review link counts as the feedback request (FollowUpSms).
 */
class ThankYouSms
{
    public const KEY = 'thank_you_visit';

    private const NEXT_VISIT_MARK = "\u{2063}NEXT_VISIT\u{2063}";

    public function afterSale(Sales $sale): bool
    {
        if (!$sale->patient_id || $sale->is_refunded || !$this->billQualifies($sale)) {
            return false;
        }

        $patient = Patient::find($sale->patient_id);
        if (!$patient || !trim((string) $patient->contact) || $this->thankedToday($patient->id)) {
            return false;
        }

        $message = self::messageFor($patient, $sale->branch);
        if ($message === '' || !SmsAvailability::check()['available']) {
            return false;
        }

        return (bool) (app(SmsService::class)->send($patient->contact, $message, $patient->id, self::KEY)['success'] ?? false);
    }

    /** The text this patient would get, or '' when the message is switched off. */
    public static function messageFor(Patient $patient, $branch = null): string
    {
        $message = SmsTemplate::render(self::KEY, [
            '[NAME]'       => $patient->name,
            '[NEXT_VISIT]' => self::NEXT_VISIT_MARK,
        ], $branch);
        if ($message === '') {
            return '';
        }

        $due = $patient->next_exam_due_on ? Carbon::parse($patient->next_exam_due_on) : null;
        if ($due && $due->isFuture()) {
            return str_replace(self::NEXT_VISIT_MARK, $due->format('D j M Y'), $message);
        }

        // No date set: drop the sentence that mentions it.
        $message = preg_replace('/[^.!?]*' . preg_quote(self::NEXT_VISIT_MARK, '/') . '[^.!?]*[.!?]?\s*/u', '', $message);

        return trim(preg_replace('/\s{2,}/', ' ', $message));
    }

    private function billQualifies(Sales $sale): bool
    {
        $settings = Setting::getSettings();

        if ($sale->payment_status === 'partial' && !($settings->thank_you_sms_part_paid ?? true)) {
            return false;
        }
        if (!in_array($sale->payment_status, ['paid', 'partial'], true)) {
            return false;
        }

        return ($settings->thank_you_sms_insured ?? true) || !InsuredReceiptSms::isInsured($sale);
    }

    private function thankedToday(int $patientId): bool
    {
        $timezone = app(TenantContext::class)->clinic()?->default_timezone ?: config('app.timezone');
        $start = Carbon::now($timezone)->startOfDay()->utc();

        return SmsLog::where('template_key', self::KEY)->where('patient_id', $patientId)
            ->whereNotIn('status', ['skipped', 'failed'])
            ->where('created_at', '>=', $start)
            ->exists();
    }
}
