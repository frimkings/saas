<?php

namespace App\Services\Finance;

use App\Models\AuditTrail;
use App\Models\Product;
use App\Models\RefundLog;
use App\Models\Sales;
use App\Services\Insurance\InsuranceBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carries out an approved refund or void: stock back, the insurer's share off its draft claim,
 * the refund numbered and recorded. Used by the approvals page, and straight from the request
 * on plans without approvals. Throws \RuntimeException with a message for the person when it can't.
 */
class RefundProcessor
{
    /** Marks a pending request approved by the signed-in person. */
    public function approve(RefundLog $log): void
    {
        $log->update(['status' => RefundLog::STATUS_APPROVED, 'approved_by' => auth()->id(), 'approved_at' => now()]);
        AuditTrail::record(
            'refund.approved',
            ucfirst($log->request_type) . " approved for sale {$log->sale->transaction_id}",
            $log,
            ['status' => RefundLog::STATUS_PENDING],
            ['status' => RefundLog::STATUS_APPROVED, 'approved_by' => auth()->id()],
            $log->sale->patient_id,
            true
        );
    }

    public function process(RefundLog $log): RefundLog
    {
        $sale = $log->sale;
        if (!$sale) {
            throw new \RuntimeException('Sale record not found for this refund.');
        }
        // The money goes out today; a closed day stays as it was counted (the same rule as voids).
        if (app(DayCloseService::class)->isClosed(now())) {
            throw new \RuntimeException('Today has been closed, so a refund can no longer be paid out today. Ask the owner to reopen the day, or pay it out tomorrow.');
        }

        return DB::transaction(function () use ($log, $sale) {
            // Pessimistic locks prevent two concurrent requests from double-processing
            $lockedLog  = RefundLog::lockForUpdate()->findOrFail($log->id);
            $lockedSale = Sales::with(['items.product', 'items.opticalProduct', 'paymentTransactions'])
                ->lockForUpdate()
                ->findOrFail($sale->id);

            if ($lockedSale->is_refunded) {
                throw new \RuntimeException('This sale has already been refunded.');
            }
            // Requests now close a paid visit bill when made; older requests may still be open.
            if (!$lockedSale->finalizeForRefund()) {
                throw new \RuntimeException('This bill still has a balance owing. Settle it under Outstanding Balances first.');
            }
            if ($lockedLog->status !== RefundLog::STATUS_APPROVED) {
                throw new \RuntimeException('This refund is no longer in approved status.');
            }

            $paymentReferences = $lockedSale->paymentTransactions
                ->map(fn ($payment) => [
                    'payment_transaction_id' => $payment->id,
                    'amount' => (float) $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'collected_by' => $payment->collected_by,
                    'collected_at' => $payment->created_at?->toISOString(),
                ])
                ->values()
                ->all();

            if (!$paymentReferences) {
                $paymentReferences[] = [
                    'payment_transaction_id' => null,
                    'amount' => (float) $lockedSale->amount_paid,
                    'payment_method' => 'legacy',
                    'collected_by' => $lockedSale->user_id,
                    'collected_at' => $lockedSale->created_at?->toISOString(),
                ];
            }

            $selectedItemIds = collect($lockedLog->sale_item_ids ?: $lockedSale->items->pluck('id')->all())
                ->map(fn ($id) => (int) $id)->unique();
            // A line held for a part payment counts: it was taken from stock when sold.
            $refundableItems = $lockedSale->items
                ->whereIn('id', $selectedItemIds)
                ->filter(fn ($item) => $item->refundable_quantity > 0);
            if ($refundableItems->count() !== $selectedItemIds->count()) {
                throw new \RuntimeException('One or more selected items are invalid or were already refunded.');
            }
            // Requests made before the doctor saved a consultation, or by older versions, may include the fee.
            // The owner may allow refunding it (checked now, not when it was asked for).
            if (($blocked = $selectedItemIds->intersect($lockedSale->refundLockedItemIds()))->isNotEmpty()) {
                throw new \RuntimeException($lockedSale->refundLockMessage($blocked->all()).' Reject this request and ask for a new one without them.');
            }
            $earnedRefunded = $selectedItemIds->intersect($lockedSale->lockedConsultationFeeItemIds())->values();

            // The insurer's share of these items was never paid by the patient, so it is
            // not refunded to them; it comes off the insurer's draft claim instead.
            $selectedInsurer = round((float) $refundableItems->sum('insurer_amount'), 2);
            if ($selectedInsurer > 0 && app(InsuranceBilling::class)->claimIsLocked($lockedSale)) {
                throw new \RuntimeException('These items were billed to the insurer and the claim has already been submitted. Adjust the claim with the insurer before refunding.');
            }

            // Worked out before any line changes: the bill's balance decides how the money is returned.
            $money = $lockedSale->refundSummary($refundableItems);

            // Glasses ordered from these lines: cancelled with the refund, unless already handed over.
            $spectacleOrders = $this->spectacleOrdersFor($lockedSale, $refundableItems);
            if ($collected = $spectacleOrders->firstWhere('status', 'Collected')) {
                throw new \RuntimeException("The glasses on order {$collected->order_id} were already collected, so their frame or lens can't be refunded here. Use a remake or return on the Spectacles page.");
            }

            // A held line was never handed over: it is released and returned in one step, so the
            // records show it sold and came back (its stock, taken when sold, goes back below).
            foreach ($refundableItems as $item) {
                if ($item->is_on_hold) {
                    $item->update([
                        'dispensed_quantity' => $item->prescribed_quantity,
                        'subtotal' => (float) $item->subtotal > 0 ? $item->subtotal : round((int) $item->prescribed_quantity * (float) $item->selling_price, 2),
                        'notes' => 'Refunded while on hold (part payment)',
                    ]);
                }
            }

            $stockRestoration = [];
            $productIds = $refundableItems
                ->where('dispensed_quantity', '>', 0)
                ->pluck('product_id')
                ->filter()
                ->unique()
                ->sort()
                ->values();
            $products = Product::whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($refundableItems as $item) {
                $quantity = (int) $item->dispensed_quantity - (int) $item->refunded_quantity;
                $product = $products->get($item->product_id);
                if ($quantity <= 0) continue;
                if ($product) {
                    $before = (int) $product->quantity;
                    app(\App\Services\Inventory\BranchInventoryService::class)->increase($product, $quantity);
                    $product->refresh();
                    $stockRestoration[] = [
                        'sale_item_id' => $item->id, 'product_id' => $product->id,
                        'product_name' => $product->name, 'quantity_restored' => $quantity,
                        'quantity_before' => $before, 'quantity_after' => (int) $product->quantity,
                    ];
                } elseif ($item->optical_product_id) {
                    $opticalProduct = $item->opticalProduct;
                    if (! $opticalProduct) throw new \RuntimeException('The optical product for this refund is unavailable.');
                    $before = \App\Models\OpticalProductStock::where('optical_product_id', $opticalProduct->id)->value('quantity') ?? 0;
                    app(\App\Services\OpticalProductInventoryService::class)->increase($opticalProduct, $quantity, 'Refund for sale #'.$lockedSale->id);
                    $stockRestoration[] = [
                        'sale_item_id' => $item->id, 'optical_product_id' => $opticalProduct->id,
                        'product_name' => $opticalProduct->name, 'quantity_restored' => $quantity,
                        'quantity_before' => $before, 'quantity_after' => $before + $quantity,
                    ];
                }
                $item->update(['refunded_quantity' => $item->dispensed_quantity]);
            }

            $refundNumber = 'RF-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(6));
            // Never more than was paid and not refunded yet; on a bill with a balance owing, only what
            // was paid above what the bill comes down to.
            $refundedAmount = $money['cash'];
            // A line still held for a part payment (nothing handed over yet) is not refunded.
            $allItemsRefunded = $lockedSale->items->every(fn ($item) =>
                ! $item->is_on_hold && $item->refunded_quantity >= $item->dispensed_quantity
            );

            $lockedSale->update([
                'is_refunded'   => $allItemsRefunded,
                'refund_reason' => $allItemsRefunded ? $lockedLog->reason : $lockedSale->refund_reason,
                'refunded_at'   => $allItemsRefunded ? now() : $lockedSale->refunded_at,
                'refunded_by'   => $allItemsRefunded ? auth()->id() : $lockedSale->refunded_by,
            ]);

            if ($selectedInsurer > 0) {
                $lockedSale->update(['insurer_amount' => max(0, round((float) $lockedSale->insurer_amount - $selectedInsurer, 2))]);
            }

            // A bill with a balance owing: the returned lines come off it, so the patient no longer
            // owes for them. Recorded as an adjustment (adjustments are never changed or deleted).
            if ($money['reduces_bill'] && $money['value'] > 0) {
                $before = $lockedSale->only(['total_amount', 'amount_paid', 'insurer_amount', 'payment_status', 'profit']);
                $newTotal = max(0, round((float) $lockedSale->total_amount - $money['value'], 2));
                $fullyPaid = (float) $lockedSale->amount_paid >= max(0, round($newTotal - (float) $lockedSale->insurer_amount, 2));
                $lockedSale->update(['total_amount' => $newTotal, 'payment_status' => $fullyPaid ? 'paid' : 'partial']);
                \App\Models\SaleAdjustment::create([
                    'sale_id' => $lockedSale->id, 'type' => 'returned_items', 'amount' => $money['value'],
                    'approved_by' => $lockedLog->approved_by, 'created_by' => auth()->id(),
                    'reason' => "{$refundNumber}: returned before the bill was paid in full",
                ]);
                if ($fullyPaid) {
                    $this->releaseHeldLines($lockedSale);
                }
                AuditTrail::record('refund.bill_reduced', "Bill {$lockedSale->transaction_id} reduced by ".currency().' '.number_format($money['value'], 2)." for returned items ({$refundNumber})",
                    $lockedSale, $before, $lockedSale->fresh()->only(['total_amount', 'amount_paid', 'insurer_amount', 'payment_status', 'profit']) + ['cash_returned' => $refundedAmount],
                    $lockedSale->patient_id, true);
            }

            // A refund never leaves the patient owing more than worked out above: nothing on a bill that was
            // paid, nothing once every item came back (a shared insurer's share coming off its claim, say,
            // would otherwise move onto the patient).
            $owedAfter = $allItemsRefunded ? 0.0 : $money['balance_after'];
            if ($lockedSale->fresh()->remaining_balance > $owedAfter + 0.004) {
                $lockedSale->refresh()->lowerBalanceForReturns($owedAfter, "{$refundNumber}: items refunded", $lockedLog->approved_by);
            }

            if ($selectedInsurer > 0) {
                app(InsuranceBilling::class)->syncDraftClaim($lockedSale);
            }

            // Only the refunded lines' cart rows: the rest of the visit's items still stand.
            $cartIds = $refundableItems->pluck('cart_id')->filter()->unique();
            if ($allItemsRefunded) {
                $cartIds = $lockedSale->items->pluck('cart_id')->filter()->unique();
            }
            if ($cartIds->isNotEmpty()) {
                \App\Models\Cart::whereIn('id', $cartIds)->update(['status' => 'refunded']);
            }

            foreach ($spectacleOrders as $order) {
                $this->cancelSpectacleOrder($order, $refundNumber, $lockedSale);
            }

            $lockedLog->update([
                'status'       => RefundLog::STATUS_PROCESSED,
                'processed_by' => auth()->id(),
                'processed_at' => now(),
                'refund_number' => $refundNumber,
                'refunded_amount' => $refundedAmount,
                'original_payment_references' => $paymentReferences,
                'stock_restoration' => $stockRestoration,
                'sale_item_ids' => $selectedItemIds->values()->all(),
            ]);

            if ($earnedRefunded->isNotEmpty()) {
                AuditTrail::record('refund.earned_service_refunded',
                    "Consultation fee refunded after the doctor saved a consultation ({$refundNumber}, sale {$lockedSale->transaction_id}): the owner allows it",
                    $lockedLog, [], ['sale_item_ids' => $earnedRefunded->all(), 'refund_number' => $refundNumber,
                        'items' => $lockedSale->items->whereIn('id', $earnedRefunded->all())->map(fn ($item) => $item->display_product_name)->values()->all()],
                    $lockedSale->patient_id, true);
            }

            AuditTrail::record(
                'refund.processed',
                ucfirst($lockedLog->request_type) . " {$refundNumber} processed for sale {$lockedSale->transaction_id}",
                $lockedLog,
                ['status' => RefundLog::STATUS_APPROVED],
                [
                    'status' => RefundLog::STATUS_PROCESSED,
                    'refund_number' => $refundNumber,
                    'refunded_amount' => $refundedAmount,
                    'reason_code' => $lockedLog->reason_code,
                    'original_payment_references' => $paymentReferences,
                    'stock_restoration' => $stockRestoration,
                ],
                $lockedSale->patient_id,
                true
            );

            return $lockedLog->fresh(['sale']);
        });
    }

    /**
     * The clinic's own glasses orders (Spectacles page) made from these sale lines: for the visit's
     * refractions, open or collected, using a refunded frame or lens taken from this sale's stock.
     */
    private function spectacleOrdersFor(Sales $sale, $items)
    {
        if (($sale->business_line ?? 'clinic') !== 'clinic' || !$sale->consultation_id) {
            return collect();
        }
        $productIds = $items->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();
        if (!$productIds) {
            return collect();
        }
        $refractionIds = \App\Models\Refractions::where('consultation_id', $sale->consultation_id)->pluck('id');
        if ($refractionIds->isEmpty()) {
            return collect();
        }

        return \App\Models\LensOrder::withoutGlobalScope('branch')->whereIn('refraction_id', $refractionIds)
            ->whereNotIn('status', ['Cancelled', 'Quotation'])
            ->where(fn ($q) => $q->where(fn ($f) => $f->where('frame_stock_from_sale', true)->whereIn('frame_product_id', $productIds))
                ->orWhere(fn ($l) => $l->where('lens_stock_from_sale', true)->whereIn('lens_product_id', $productIds)))
            ->lockForUpdate()->get();
    }

    /** As the Spectacles page cancels an order; the refund has already put the till's stock back. */
    private function cancelSpectacleOrder(\App\Models\LensOrder $order, string $refundNumber, Sales $sale): void
    {
        $old = $order->only(['status', 'cancelled_at']);
        $order->update([
            'status' => 'Cancelled', 'cancelled_at' => now(),
            'cancellation_reason' => "Refunded at the till ({$refundNumber})",
            'notes' => trim((string) $order->notes."\n[Cancelled - its frame or lens was refunded on sale {$sale->transaction_id} ({$refundNumber}) - ".(auth()->user()->name ?? 'staff').']'),
        ]);
        // Lenses held for it at the clinic's lab branch go back on their shelf.
        if ($order->lab_branch_id) {
            app(\App\Services\Optical\BranchLabService::class)->releaseLenses($order);
        }
        // Stock the order took itself (not from the till sale) goes back too.
        if ($order->stock_reserved_at) {
            $inventory = app(\App\Services\Inventory\BranchInventoryService::class);
            if ($order->frame_product_id && !$order->frame_stock_from_sale) $inventory->increase((int) $order->frame_product_id, 1);
            if ($order->lens_product_id && !$order->lens_stock_from_sale) $inventory->increase((int) $order->lens_product_id, 1);
            $order->update(['stock_reserved_at' => null]);
        }
        AuditTrail::record('spectacles.cancelled', "spectacles.cancelled - {$order->order_id} (its frame or lens was refunded, {$refundNumber})",
            $order, $old, ['status' => 'Cancelled', 'refund_number' => $refundNumber], $sale->patient_id, true);
    }

    /**
     * A bill paid in full by a refund that took lines off it: lines still held are handed over and
     * its profit is counted, as Outstanding Balances does when the last of a balance is paid.
     */
    private function releaseHeldLines(Sales $sale): void
    {
        $sale->load('items.product');
        $held = $sale->items->filter(fn ($item) => $item->is_on_hold);
        foreach ($held as $item) {
            $item->update([
                'dispensed_quantity' => $item->prescribed_quantity,
                'subtotal' => (float) $item->subtotal > 0 ? $item->subtotal : round((int) $item->prescribed_quantity * (float) $item->selling_price, 2),
            ]);
        }
        $cartIds = $held->pluck('cart_id')->filter()->unique();
        if ($cartIds->isNotEmpty()) {
            \App\Models\Cart::withoutGlobalScope('branch')->whereIn('id', $cartIds)->where('is_dispensed', false)
                ->update(['purchased' => true, 'is_dispensed' => true, 'dispensed_at' => now(), 'dispensed_by' => auth()->id(), 'status' => 'completed']);
        }

        // Kept lines only: returned units earn nothing.
        $gross = (float) $sale->items->sum(function ($item) {
            $kept = max(0, (int) $item->dispensed_quantity - (int) $item->refunded_quantity);
            $cost = $item->unit_cost ?? $item->product->cost_price ?? 0;

            return ((float) $item->selling_price - (float) $cost) * $kept;
        });
        $keptGross = (float) $sale->items->sum(fn ($item) => (int) $item->dispensed_quantity > 0
            ? (float) $item->subtotal * max(0, (int) $item->dispensed_quantity - (int) $item->refunded_quantity) / (int) $item->dispensed_quantity : 0);
        $allGross = max(0.01, (float) $sale->items->sum('subtotal'));
        $discount = (float) $sale->discount_amount * ($keptGross / $allGross);
        $writtenOff = (float) \App\Models\SaleAdjustment::where('sale_id', $sale->id)->where('type', 'insurance_write_off')->sum('amount');
        $sale->update(['profit' => max(0, round($gross - $discount - $writtenOff, 2))]);
    }
}
