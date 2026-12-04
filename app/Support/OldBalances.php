<?php

namespace App\Support;

use App\Models\InsuranceClaim;
use App\Models\PaymentTransaction;
use App\Models\Sales;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a clinic brought over from its previous software and still collects in Nexus (4 Dec 2026):
 *
 *  - patients' unpaid balances: bills with no item lines, in the owner's name, dated on the old invoice
 *    (Sales::isOldBalance). They are not sales made in Nexus, so sales and revenue figures leave them
 *    out; what is collected on them is money in on the day it is taken, by whoever took it.
 *  - insurers' unpaid invoices: claims with no Nexus bill behind them. They are owed like any claim.
 *
 * Every finance page counts them the same way through here.
 */
class OldBalances
{
    /** Payments taken on old balances between two moments, on this branch (or every branch when $anyBranch). */
    public static function payments(CarbonInterface $from, CarbonInterface $to, ?Builder $query = null, bool $anyBranch = false): Builder
    {
        return ($query ?? PaymentTransaction::query())
            ->whereBetween('payment_transactions.created_at', [$from, $to])
            ->whereHas('sale', function ($q) use ($anyBranch) {
                if ($anyBranch) $q->withoutGlobalScope('branch');
                $q->oldBalances();
            });
    }

    /** Total collected on old balances between two moments. */
    public static function collected(CarbonInterface $from, CarbonInterface $to, ?Builder $query = null, bool $anyBranch = false): float
    {
        return round((float) self::payments($from, $to, $query, $anyBranch)->sum('payment_transactions.amount'), 2);
    }

    /** What patients still owe on old balances, whatever their date. */
    public static function owed(?Builder $query = null): float
    {
        return round((float) ($query ?? Sales::query())->oldBalances()->where('payment_status', 'partial')->where('is_refunded', false)
            ->sum(\Illuminate\Support\Facades\DB::raw(Sales::PATIENT_BALANCE_SQL)), 2);
    }

    /** Insurer invoices brought in from the previous software still open (no Nexus bill behind them). */
    public static function insurerClaims(?Builder $query = null): Builder
    {
        return ($query ?? InsuranceClaim::query())->whereNull('sale_id')->whereIn('status', InsuranceClaim::PAYABLE_STATUSES);
    }

    /** SQL for what the insurer still owes on a claim (see InsuranceClaim::outstandingAmount). */
    public const CLAIM_OUTSTANDING_SQL = 'GREATEST(COALESCE(approved_amount, claim_amount) - COALESCE(amount_received, 0), 0)';

    /** What insurers still owe on invoices from the previous software. */
    public static function insurerOwed(?Builder $query = null): float
    {
        return round((float) self::insurerClaims($query)->sum(\Illuminate\Support\Facades\DB::raw(self::CLAIM_OUTSTANDING_SQL)), 2);
    }
}
