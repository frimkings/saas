<?php

namespace App\Services\Finance;

use App\Models\AuditTrail;
use App\Models\Cart;
use App\Models\LensOrder;
use App\Models\PaymentTransaction;
use App\Models\Sales;
use App\Services\Visits\PatientVisits;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A payment towards a part-paid bill (Outstanding Balances, and Spectacles' "Take the balance" when the
 * glasses are collected). One place, so both screens release held lines, sync a glasses order and audit alike.
 */
class BalanceCollectionService
{
    /**
     * Record $amount on the bill. $key makes a repeat of the same payment (double click, retry) harmless.
     * Returns sale_id, fully_paid, amount, duplicate, elsewhere, optical.
     */
    public function collect(int $saleId, float $amount, string $method, ?string $notes, string $key): array
    {
        return DB::transaction(function () use ($saleId, $amount, $method, $notes, $key) {
            // A glasses order keeps its own paid amount: lock it first (same order as the optical
            // desk takes its payments) so both screens show the same balance afterwards.
            $lensOrder = LensOrder::withoutGlobalScope('branch')->where('sale_id', $saleId)
                ->whereNotIn('status', ['Quotation', 'Cancelled'])->lockForUpdate()->first();

            // Serialize collections for the same sale. Once this lock is
            // acquired, re-read and validate against the latest committed
            // amount_paid value before recording another payment.
            $sale = Sales::withoutGlobalScope('branch')->with('items.product')
                ->whereKey($saleId)
                ->lockForUpdate()
                ->firstOrFail();

            $existingPayment = PaymentTransaction::withoutGlobalScope('branch')->where(
                    'idempotency_key',
                    $key
                )
                ->where('sale_id', $sale->id)
                ->first();

            if ($existingPayment) {
                return [
                    'sale_id' => $sale->id,
                    'fully_paid' => $sale->payment_status === 'paid',
                    'amount' => (float) $existingPayment->amount,
                    'duplicate' => true,
                ];
            }

            $oldAmountPaid = (float) $sale->amount_paid;
            $oldPaymentStatus = $sale->payment_status;
            $balance = $sale->remaining_balance; // the patient's part only; the insurer pays the rest

            if ($amount > $balance || $balance <= 0) {
                throw ValidationException::withMessages([
                    'collectAmount' => 'Amount exceeds remaining balance of '
                        . currency() . ' ' . number_format($balance, 2),
                ]);
            }

            PaymentTransaction::create([
                'sale_id' => $sale->id,
                'idempotency_key' => $key,
                'amount' => $amount,
                'payment_method' => $method,
                'notes' => $notes ?: null,
                'collected_by' => Auth::id(),
            ]);

            $newAmountPaid = round($oldAmountPaid + $amount, 2);
            $fullyPaid = $newAmountPaid >= $sale->patient_share;

            // Only lines still on hold are released; lines already handed over (a bill the
            // insurer later refused, say) keep their quantity and price.
            $heldItems = $sale->items->filter(fn ($item) => (int) $item->prescribed_quantity > (int) $item->dispensed_quantity);

            $sale->update([
                'amount_paid' => $newAmountPaid,
                'payment_status' => $fullyPaid ? 'paid' : 'partial',
                'profit' => $fullyPaid && $heldItems->isNotEmpty() ? $this->recalculateProfit($sale) : $sale->profit,
            ]);

            if ($lensOrder) {
                $lensOrder->paid_amount = round((float) $lensOrder->paid_amount + $amount, 2);
                $lensOrder->save();
            }

            // Glasses bills have no clinic cart lines (their product ids are optical ones).
            if ($fullyPaid && ! $lensOrder) {
                foreach ($heldItems as $item) {
                    $item->update([
                        'dispensed_quantity' => $item->prescribed_quantity,
                        'subtotal' => (float) $item->subtotal > 0 ? $item->subtotal : round((int) $item->prescribed_quantity * (float) $item->selling_price, 2),
                    ]);
                }

                $cartIds = $sale->items->pluck('cart_id')->filter()->unique()->values();

                if ($cartIds->isNotEmpty()) {
                    Cart::withoutGlobalScope('branch')->whereIn('id', $cartIds)
                        ->where('is_dispensed', false)
                        ->update([
                            'purchased' => true,
                            'is_dispensed' => true,
                            'dispensed_at' => now(),
                            'dispensed_by' => Auth::id(),
                            'status' => 'completed',
                        ]);
                } elseif ($sale->patient_id) {
                    $productIds = $sale->items->pluck('product_id')->filter()->unique()->values();

                    Cart::withoutGlobalScope('branch')->where('patient_id', $sale->patient_id)
                        ->whereIn('product_id', $productIds)
                        ->where('purchased', true)
                        ->where('is_dispensed', false)
                        ->update([
                            'is_dispensed' => true,
                            'dispensed_at' => now(),
                            'dispensed_by' => Auth::id(),
                            'status' => 'completed',
                        ]);
                }
            }

            AuditTrail::record(
                $fullyPaid ? 'payment.completed' : 'payment.updated',
                ($fullyPaid ? 'Completed balance payment' : 'Collected part payment') . ' for sale ' . $sale->transaction_id,
                $sale,
                ['amount_paid' => $oldAmountPaid, 'payment_status' => $oldPaymentStatus],
                ['amount_paid' => $newAmountPaid, 'payment_status' => $fullyPaid ? 'paid' : 'partial', 'amount_collected' => $amount],
                $sale->patient_id
            );

            // Only when both are known: a single install (no branch context) has no other branch.
            $here = app(\App\Support\Tenancy\TenantContext::class)->branchId();
            $elsewhere = $here && $sale->branch_id && (int) $sale->branch_id !== (int) $here;
            if ($elsewhere) {
                AuditTrail::record('payment.other_branch', 'Took '.currency().' '.number_format($amount, 2).' here for sale '.$sale->transaction_id.' billed at '
                    .(\App\Models\Branch::withoutGlobalScopes()->whereKey($sale->branch_id)->value('name') ?? 'another branch'), $sale, [], ['amount' => $amount], $sale->patient_id);
            }

            if ($lensOrder) {
                // Special-order lenses are reported to the owner once the job is paid for.
                app(\App\Services\OpticalLensAvailabilityService::class)->reportSpecialOrder($lensOrder);
            }

            return [
                'sale_id' => $sale->id,
                'fully_paid' => $fullyPaid,
                'amount' => $amount,
                'duplicate' => false,
                'elsewhere' => $elsewhere,
                'optical' => $sale->business_line === 'optical',
            ];
        });

    }

    /** The receipt to print once a bill is paid in full, or null. */
    public static function receiptUrl(array $result): ?string
    {
        if (! $result['fully_paid']) return null;
        // A bill of another branch: print its till receipt here (its visit receipt belongs to that branch).
        // A glasses bill has no visit receipt (that is the clinic's), so it prints its own till receipt.
        if (! empty($result['elsewhere']) || ! empty($result['optical'])) return route('cashier.receipt.show', $result['sale_id']);

        // With one receipt per visit, settling the balance prints the visit's final receipt.
        return PatientVisits::enabled() ? route('cashier.visit-receipt.sale', $result['sale_id']) : route('cashier.receipt.show', $result['sale_id']);
    }

    private function recalculateProfit(Sales $sale): float
    {
        $grossProfit = (float) $sale->items->sum(function ($item) {
            $cost = $item->unit_cost ?? $item->product->cost_price ?? 0; // cost when sold
            $quantity = max((int) $item->prescribed_quantity, (int) $item->dispensed_quantity);

            return ((float) $item->selling_price - (float) $cost) * $quantity;
        });
        // Insurer shortfalls the clinic wrote off already came off the bill.
        $writtenOff = (float) \App\Models\SaleAdjustment::where('sale_id', $sale->id)->where('type', 'insurance_write_off')->sum('amount');

        return max(0, $grossProfit - (float) $sale->discount_amount - $writtenOff);
    }

}
