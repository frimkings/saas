<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Concerns\BelongsToBranch;

class Sales extends Model
{
    use SoftDeletes, BelongsToBranch;

    protected static function booted(): void
    {
        // A scan bill that becomes fully paid, is refunded, or comes down (an insurer shortfall written off) changes what its referrer earns.
        static::saved(function (self $sale): void {
            if (($sale->business_line ?? 'clinic') !== 'clinic' || ! $sale->patient_id) return;
            if ($sale->wasRecentlyCreated || $sale->wasChanged(['payment_status', 'is_refunded', 'total_amount'])) {
                app(\App\Services\Scans\ScanCommissionService::class)->syncForSale($sale);
            }
        });
    }


protected $fillable = [
    'business_line',
    'user_id',
    'patient_id',
    'patient_visit_id',
    'insurer_id',
    'customer_name',
    'customer_phone',
    'consultation_id',
    'transaction_id',
    'idempotency_key',
    'total_amount',
    'amount_paid',
    'insurer_amount',
    'payment_status',
    'bill_status',
    'bill_version',
    'expires_at',
    'finalized_at',
    'finalized_by',
    'profit',
    'discount_type',
    'discount_value',
    'discount_amount',
    'discount_approved_by',
    'is_refunded',
    'refunded_at',
    'refunded_by',
    'refund_reason',
];

protected $casts = [
    'is_refunded'     => 'boolean',
    'refunded_at'     => 'datetime',
    'total_amount'    => 'decimal:2',
    'amount_paid'     => 'decimal:2',
    'insurer_amount'  => 'decimal:2',
    'discount_value'  => 'decimal:2',
    'discount_amount' => 'decimal:2',
    'finalized_at'     => 'datetime',
    'expires_at'       => 'datetime',
    'bill_version'     => 'integer',
];

/**
 * What the patient still owes, in SQL. The insurer's share is not the patient's debt:
 * it is collected from the insurer (see insurer receivables).
 */
public const PATIENT_BALANCE_SQL = 'GREATEST(total_amount - insurer_amount - amount_paid, 0)';

public function getRemainingBalanceAttribute(): float
{
    return max(0, round((float) $this->total_amount - (float) $this->insurer_amount - (float) $this->amount_paid, 2));
}

/** The part of the bill the patient pays (the whole bill when no insurer is billed). */
public function getPatientShareAttribute(): float
{
    return max(0, round((float) $this->total_amount - (float) $this->insurer_amount, 2));
}

/** Insurer shortfalls written off a bill (they lowered total_amount), in SQL. */
public const WRITTEN_OFF_SQL = "(SELECT COALESCE(SUM(sa.amount), 0) FROM sale_adjustments sa WHERE sa.sale_id = sales.id AND sa.type = 'insurance_write_off')";

/** Insurer shortfalls moved onto the patient's part of a bill, in SQL. */
public const MOVED_TO_PATIENT_SQL = "(SELECT COALESCE(SUM(ic.shortfall_amount), 0) FROM insurance_claims ic WHERE ic.sale_id = sales.id AND ic.deleted_at IS NULL AND ic.shortfall_action = 'bill_patient')";

/** The bill before insurer write-offs: what was charged, as the income statement counts it. */
public const BILLED_SQL = '(total_amount + ' . self::WRITTEN_OFF_SQL . ')';

/** What was first billed to the insurer: its share now, plus what it later did not pay. */
public const INSURER_BILLED_SQL = '(insurer_amount + ' . self::WRITTEN_OFF_SQL . ' + ' . self::MOVED_TO_PATIENT_SQL . ')';

/** What the insurer still owes on a bill: its share less anything received on the claim, in SQL. */
public const INSURER_OWED_SQL = '(insurer_amount - COALESCE((SELECT ic.amount_received FROM insurance_claims ic WHERE ic.sale_id = sales.id AND ic.deleted_at IS NULL LIMIT 1), 0))';

/** Insured bills the insurer has neither paid nor rejected yet. */
public function scopeAwaitingInsurer($query)
{
    return $query->where('insurer_amount', '>', 0)
        ->where('is_refunded', false)
        ->whereDoesntHave('insuranceClaim', fn ($claim) => $claim->whereIn('status', ['paid', 'rejected']));
}

public function visit()
{
    return $this->belongsTo(PatientVisit::class, 'patient_visit_id');
}

public function insurer()
{
    return $this->belongsTo(Insurer::class);
}

public function insuranceClaim(): HasOne
{
    return $this->hasOne(InsuranceClaim::class, 'sale_id');
}

public function getCustomerDisplayNameAttribute(): string
{
    return $this->patient?->name ?: ($this->customer_name ?: 'Walk-in');
}

public function isFullyPaid(): bool
{
    return $this->payment_status === 'paid';
}

/**
 * A balance brought in from the previous software (iTestEMR "Outstanding balances"): a bill for the amount
 * still owed, with no item lines, created in the owner's name by the import. Who serves it is whoever
 * takes the payment in Nexus, and the money counts when it is collected (4 Dec 2026).
 */
public const OLD_BALANCE_PREFIX = 'ITE-INV-';

public function isOldBalance(): bool
{
    return str_starts_with((string) $this->transaction_id, self::OLD_BALANCE_PREFIX);
}

/** The invoice number the previous software gave the balance, for receipts. */
public function getOldInvoiceNumberAttribute(): ?string
{
    return $this->isOldBalance() ? substr((string) $this->transaction_id, strlen(self::OLD_BALANCE_PREFIX)) : null;
}

public function scopeOldBalances($query)
{
    return $query->where($query->qualifyColumn('transaction_id'), 'like', self::OLD_BALANCE_PREFIX.'%');
}

/** Bills made in Nexus: everything except old balances, which are not sales of this period (see App\Support\OldBalances). */
public function scopeMadeHere($query)
{
    return $query->where(fn ($q) => $q->whereNull($q->qualifyColumn('transaction_id'))
        ->orWhere($q->qualifyColumn('transaction_id'), 'not like', self::OLD_BALANCE_PREFIX.'%'));
}

public function paymentTransactions()
{
    // A bill can be paid at any branch (21 Nov 2026): every payment on it, wherever it was taken.
    return $this->hasMany(\App\Models\PaymentTransaction::class, 'sale_id')->withoutGlobalScope('branch')->orderBy('created_at');
}

public function scopeClinicSales($query)
{
    return $query->where('business_line', 'clinic');
}

public function scopeOpticalSales($query)
{
    return $query->where('business_line', 'optical');
}

public function clearance()
{
    return $this->hasOne(CashierPatientClearance::class, 'sale_id');
}

public function isOpenVisitBill(): bool
{
    return $this->bill_status === 'open'
        && (!$this->expires_at || $this->expires_at->isFuture());
}

/**
 * Consultation fee lines that may no longer be refunded: the doctor has saved a consultation
 * for this clearance (the record only exists once findings are saved), so the fee was earned.
 * Only the clearance's main service is locked: an extra service that was not done can still be refunded.
 * Other items on the same visit bill stay refundable.
 */
public function lockedConsultationFeeItemIds(): array
{
    $clearance = $this->clearance;
    if (!$clearance || !$clearance->consultation()->exists()) {
        return [];
    }

    return $this->items
        ->filter(fn ($item) => $item->notes === CashierPatientClearance::SERVICE_LINE && (int) $item->product_id === (int) $clearance->service_id)
        ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
}

/** Owner switch (Settings → Receipts & Payments): a consultation fee already earned may be refunded too. */
public static function earnedServiceRefundsAllowed(): bool
{
    return (bool) (Setting::getSettings()->refund_earned_services ?? false);
}

/**
 * Lines that can't be refunded now. The owner's choice on the product (else its category) decides:
 * No locks the line; Yes opens it, an earned consultation fee too. With no choice, an earned
 * consultation fee is locked unless Settings allows it for every service; other lines are open.
 */
public function refundLockedItemIds(): array
{
    return array_keys($this->refundLockReasons());
}

/** Locked line id => why: 'consultation' (fee earned) or 'owner' (set as not refundable). */
public function refundLockReasons(): array
{
    $this->loadMissing('items.product.category');
    $earned = self::earnedServiceRefundsAllowed() ? [] : $this->lockedConsultationFeeItemIds();
    $reasons = [];
    foreach ($this->items as $item) {
        $choice = $item->product?->refundChoice();
        if ($choice === false) {
            $reasons[(int) $item->id] = 'owner';
        } elseif ($choice === null && in_array((int) $item->id, $earned, true)) {
            $reasons[(int) $item->id] = 'consultation';
        }
    }

    return $reasons;
}

public const OWNER_LOCKED = 'The owner has set these items as not refundable (Products or Categories).';

/** Why the chosen (or, with none given, any) locked lines can't be refunded. */
public function refundLockMessage(?array $itemIds = null): string
{
    $reasons = $this->refundLockReasons();
    if ($itemIds !== null) {
        $reasons = array_intersect_key($reasons, array_flip(array_map('intval', $itemIds)));
    }

    $parts = array_filter([
        in_array('consultation', $reasons, true) ? self::CONSULTATION_FEE_LOCKED : null,
        in_array('owner', $reasons, true) ? self::OWNER_LOCKED : null,
    ]);

    return $parts ? implode(' ', $parts) : self::OWNER_LOCKED;
}

/**
 * Items that can still be refunded: not yet refunded (a line held for a part payment counts),
 * and not a consultation fee already earned, unless the owner allows refunding those.
 */
public function refundableItems()
{
    $locked = $this->refundLockedItemIds();

    return $this->items->filter(fn ($item) => $item->refundable_quantity > 0
        && !in_array((int) $item->id, $locked, true))->values();
}

/**
 * What refunding these lines does to the money, before it is done: their value after the sale's
 * discount, the insurer's part of it, and the cash that goes back to the patient. On a bill that is
 * fully paid that is the patient's part of the lines. On a bill with a balance still owing the lines
 * come off the bill first and only what was paid above the new bill goes back (never more than was
 * paid and not yet refunded). Returns value, insurer, cash, owing (balance owed now), balance_after,
 * reduces_bill (the bill had a balance, so its total comes down).
 */
public function refundSummary($items): array
{
    $items = collect($items);
    $lineValue = fn ($item) => $item->is_on_hold
        ? round((int) $item->prescribed_quantity * (float) $item->selling_price, 2)
        : (float) $item->subtotal;
    $gross = (float) $items->sum($lineValue);
    $saleGross = max(0.01, (float) $this->items->sum($lineValue));
    $value = round(max(0, $gross - (float) $this->discount_amount * ($gross / $saleGross)), 2);
    $insurer = round(min($value, (float) $items->sum('insurer_amount')), 2);
    $patientPart = round($value - $insurer, 2);

    $owing = $this->remaining_balance;
    $alreadyRefunded = $this->exists ? (float) $this->refundLogs()->where('status', RefundLog::STATUS_PROCESSED)->sum('refunded_amount') : 0.0;
    $paidLeft = max(0, round((float) $this->amount_paid - $alreadyRefunded, 2));

    if ($owing > 0) {
        $newShare = max(0, round((float) $this->total_amount - $value - max(0, (float) $this->insurer_amount - $insurer), 2));
        $cash = min($patientPart, max(0, round($paidLeft - $newShare, 2)));
        $balanceAfter = max(0, round($newShare - (float) $this->amount_paid, 2));
    } else {
        $cash = min($patientPart, $paidLeft);
        $balanceAfter = 0.0;
    }

    return ['value' => $value, 'insurer' => $insurer, 'cash' => round($cash, 2), 'owing' => $owing,
        'balance_after' => $balanceAfter, 'reduces_bill' => $owing > 0];
}

/**
 * Brings what the patient still owes down to $owed (never up) by taking returned items off the bill:
 * the total comes down, recorded as a 'returned_items' adjustment (never changed or deleted) and in
 * the audit trail, and the bill is marked paid once nothing is owed. Returns the amount taken off.
 */
public function lowerBalanceForReturns(float $owed, string $reason, ?int $approvedBy = null): float
{
    $cut = round($this->remaining_balance - max(0, $owed), 2);
    if ($cut <= 0.004) {
        return 0.0;
    }
    $before = $this->only(['total_amount', 'amount_paid', 'insurer_amount', 'payment_status']);
    $this->total_amount = max(0, round((float) $this->total_amount - $cut, 2));
    $this->payment_status = $this->remaining_balance <= 0.004 ? 'paid' : 'partial';
    $this->save();
    SaleAdjustment::create(['sale_id' => $this->id, 'type' => 'returned_items', 'amount' => $cut,
        'approved_by' => $approvedBy, 'created_by' => auth()->id(), 'reason' => mb_substr($reason, 0, 255)]);
    AuditTrail::record('refund.balance_cleared', "Balance on {$this->transaction_id} lowered by ".currency().' '.number_format($cut, 2).": {$reason}",
        $this, $before, $this->only(['total_amount', 'amount_paid', 'insurer_amount', 'payment_status']), $this->patient_id, true);

    return $cut;
}

public const CONSULTATION_FEE_LOCKED = 'The doctor has already saved a consultation for this visit, so the consultation fee can\'t be refunded.';

/**
 * A refund needs a closed bill. An open visit bill (e.g. today's consultation fee, which stays open
 * until the end of the day, or a part-paid bill) is closed now, as the till does before a separate
 * sale; later items for the visit start a new bill. A balance still owed stays owed (Outstanding
 * Balances), less what the refund takes off. Optical bills keep their balance on the glasses order,
 * so one with a balance owing is not closed here: returns false for it.
 */
public function finalizeForRefund(): bool
{
    if ($this->bill_status !== 'open') {
        return true;
    }
    if ($this->payment_status !== 'paid' && ($this->business_line ?? 'clinic') !== 'clinic') {
        return false;
    }

    $old = $this->only(['bill_status', 'bill_version', 'finalized_at']);
    $this->update([
        'bill_status' => 'finalized',
        'finalized_at' => now(),
        'finalized_by' => auth()->id(),
        'bill_version' => (int) $this->bill_version + 1,
    ]);
    AuditTrail::record('visit_bill.finalized_for_refund', "Visit bill {$this->transaction_id} finalized for a refund request",
        $this, $old, $this->only(['bill_status', 'bill_version', 'finalized_at', 'finalized_by']), $this->patient_id, true);

    return true;
}

public function adjustments()
{
    return $this->hasMany(SaleAdjustment::class, 'sale_id');
}


    public function items()
    {
        return $this->hasMany(SaleItem::class,  'sale_id')->withoutGlobalScope('branch');
    }

   

public function patient()
{
    return $this->belongsTo(Patient::class);
}

public function consultation()
{
    return $this->belongsTo(Consultations::class, 'consultation_id');
}

public function user()
{
    return $this->belongsTo(User::class);
}


public function approvedBy()
{
    return $this->belongsTo(User::class, 'discount_approved_by');
}

public function refundedBy()
{
    return $this->belongsTo(User::class, 'refunded_by');
}

public function refundLogs()
{
    return $this->hasMany(\App\Models\RefundLog::class, 'sale_id')->orderBy('created_at', 'desc');
}

public function pendingRefundLog(): HasOne
{
    return $this->hasOne(RefundLog::class, 'sale_id')
                ->whereIn('status', [RefundLog::STATUS_PENDING, RefundLog::STATUS_APPROVED])
                ->latest();
}






}
