<?php

namespace App\Support\Receipts;

use App\Models\Sales;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * Owner switch (Settings → Receipts: insured_receipt_sms, on by default). When off, no receipt SMS
 * goes out for a bill an insurer pays part or all of, co-pay included. Bills the patient pays in
 * full are not affected, and neither are printed receipts or the WhatsApp button.
 */
class InsuredReceiptSms
{
    public static function enabled(): bool
    {
        return (bool) (Setting::getSettings()->insured_receipt_sms ?? true);
    }

    public static function isInsured(Sales $sale): bool
    {
        return $sale->insurer_id && (float) $sale->insurer_amount > 0;
    }

    public static function allowedFor(Sales $sale): bool
    {
        return self::enabled() || !self::isInsured($sale);
    }

    /** A visit's SMS covers all its bills, so it is held back when any of them is insured. */
    public static function allowedForVisit(Collection $sales): bool
    {
        return self::enabled() || !$sales->contains(fn ($sale) => !$sale->is_refunded && self::isInsured($sale));
    }
}
