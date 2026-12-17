<?php

namespace App\Support\Optical;

use App\Models\Sales;
use Illuminate\Support\Str;

/**
 * Clinic spectacle orders (created from a refraction) are billed on the clinic's
 * consultation POS sale, not on an optical sale. This works out what the patient
 * owes for the frame and lens items on that bill.
 */
class ClinicSpectacleBilling
{
    /**
     * What a sale line is worth. A line held on a part-paid bill is not dispensed yet and keeps a
     * subtotal of 0 until the balance is paid, so it is valued at its price instead.
     */
    public static function lineValue($item): float
    {
        $subtotal = (float) ($item->subtotal ?? 0);
        if ($subtotal > 0 || (int) ($item->dispensed_quantity ?? 0) > 0) return $subtotal;

        return round((float) ($item->selling_price ?? 0) * (int) ($item->prescribed_quantity ?? 0), 2);
    }

    /** Orders whose money lives on the clinic consultation bill. */
    public static function appliesTo($order): bool
    {
        return $order->refraction_id && ! $order->sale_id;
    }

    /** The clinic's rule before glasses are ordered here or sent to an optical centre: a part or full payment at POS. */
    /**
     * Frame and lens the patient bought on the till sale, with the sold prices. The till takes their
     * stock, so an order reuses them rather than asking staff to pick (and deduct) them again.
     * Refunded lines are ignored.
     */
    public static function dispensedProducts(array $summary): array
    {
        $items = collect($summary['items'] ?? [])->filter(function ($item) {
            $refunded = (int) ($item->refunded_quantity ?? 0);
            return $item->product && ! ($refunded > 0 && $refunded >= (int) ($item->dispensed_quantity ?? 0));
        });
        $category = fn ($item) => strtolower((string) optional($item->product->category)->name);
        $frames = $items->filter(fn ($item) => str_contains($category($item), 'frame'));
        $lenses = $items->reject(fn ($item) => str_contains($category($item), 'frame'))
            ->filter(fn ($item) => str_contains($category($item), 'lens'));
        // Sale lines held on a part-paid bill have no subtotal yet: value them at their price.
        $price = fn ($group) => $group->isEmpty() ? null : (float) $group->sum(fn ($item) => $item->getAttribute('subtotal') !== null
            ? self::lineValue($item) : (float) $item->total);

        return [
            'frame'       => $frames->first()?->product,
            'lens'        => $lenses->first()?->product,
            'frame_price' => $price($frames),
            'lens_price'  => $price($lenses),
        ];
    }

    public static function paidEnough(array $summary): bool
    {
        return in_array($summary['status'] ?? null, ['partial', 'sold'], true) || (float) ($summary['paid'] ?? 0) > 0;
    }

    /**
     * The frame on the patient's POS bill for this refraction (not refunded), as "name" for the optical
     * centre, or null when no frame was sold. Used to fill the frame choice when sending the job out.
     */
    public static function paidFrame($refraction, ?array $summary = null): ?string
    {
        $summary ??= self::summary($refraction);
        if (! self::paidEnough($summary)) return null;
        $frame = collect($summary['items'] ?? [])->first(function ($item) {
            $refunded = (int) ($item->refunded_quantity ?? 0);
            return Str::contains(strtolower((string) optional(optional($item->product)->category)->name), 'frame')
                && ! ($refunded > 0 && $refunded >= (int) ($item->dispensed_quantity ?? 0));
        });

        return $frame ? (string) ($frame->product->name ?? 'Frame') : null;
    }

    public static function summary($refraction): array
    {
        $consultation = $refraction->consultation;

        if (!$consultation) {
            return [
                'status' => 'none',
                'label' => 'No POS order',
                'class' => 'none',
                'amount' => 0,
                'paid' => 0,
                'balance' => 0,
                'discount' => 0,
                'transaction' => null,
                'items' => collect(),
            ];
        }

        $isOpticalProduct = function ($item) {
            $category = strtolower((string) optional(optional($item->product)->category)->name);

            return Str::contains($category, ['frame', 'lens']);
        };

        $opticalCarts = $consultation->cartItems
            ? $consultation->cartItems->filter($isOpticalProduct)
            : collect();

        // A visit's frame and lenses can be paid on more than one bill (e.g. the frame on the
        // visit bill, the lenses later), so add up every clinical sale for the consultation.
        $sales = Sales::withoutGlobalScope('branch')->with('items.product.category')
            ->where('consultation_id', $consultation->id)
            ->where('business_line', 'clinic')
            ->where('is_refunded', false)
            ->orderBy('id')
            ->get()
            ->filter(fn ($sale) => $sale->items->contains($isOpticalProduct));

        if ($sales->isNotEmpty()) {
            $amount = $paid = $insurer = $discount = $billBalance = 0.0;
            $saleItems = collect();

            foreach ($sales as $sale) {
                $items           = $sale->items->filter($isOpticalProduct);
                $opticalSubtotal = (float) $items->sum(fn ($item) => self::lineValue($item));
                $allSubtotal     = (float) $sale->items->sum(fn ($item) => self::lineValue($item));
                $total           = (float) $sale->total_amount;
                // Apply the sale-level discount (or write-off) proportionally to the optical items.
                $share = $allSubtotal > 0 && $total > 0 ? $opticalSubtotal * ($total / $allSubtotal) : $opticalSubtotal;
                $share = round($share, 2);

                // The insurer's share is recorded on each line; the patient pays the rest, and
                // their payments are spread over their part of the bill.
                $lineInsurer  = min($share, round((float) $items->sum('insurer_amount'), 2));
                $patientPart  = max(0, $share - $lineInsurer);
                $billPatient  = max(0, $total - (float) $sale->insurer_amount);
                $paidRatio    = $billPatient > 0 ? min(1, (float) $sale->amount_paid / $billPatient) : 1;

                $amount   += $share;
                $insurer  += $lineInsurer;
                $paid     += round($patientPart * $paidRatio, 2);
                $discount += (float) ($sale->discount_amount ?? 0);
                $billBalance += max(0, $total - (float) $sale->insurer_amount - (float) $sale->amount_paid);
                $saleItems = $saleItems->merge($items);
            }

            $paid    = min($amount, round($paid, 2));
            $insurer = min(round($amount - $paid, 2), round($insurer, 2));
            $balance = max(0, round($amount - $paid - $insurer, 2));
            $isPaid  = $balance <= 0.005;

            return [
                'status' => $isPaid ? 'sold' : 'partial',
                'label' => $isPaid ? 'Sold at POS' : 'Part-paid at POS',
                'class' => $isPaid ? 'sold' : 'partial',
                'amount' => round($amount, 2),
                'paid' => $paid,
                'insurer' => $insurer,
                'balance' => $balance,
                'discount' => $discount,
                'transaction' => $sales->pluck('transaction_id')->implode(', '),
                'items' => $saleItems,
                // What is still owed on the whole bill(s), exactly; collection waits for it.
                'bill_balance' => round($billBalance, 2),
            ];
        }

        if ($opticalCarts->where('purchased', true)->isNotEmpty()) {
            $items = $opticalCarts->where('purchased', true);

            return [
                'status' => 'sold',
                'label' => 'Sold at POS',
                'class' => 'sold',
                'amount' => (float) $items->sum('total'),
                'paid' => (float) $items->sum('total'),
                'balance' => 0,
                'discount' => 0,
                'transaction' => null,
                'items' => $items,
            ];
        }

        if ($opticalCarts->where('purchased', false)->isNotEmpty()) {
            $items = $opticalCarts->where('purchased', false);

            return [
                'status' => 'pending',
                'label' => 'Pending at POS',
                'class' => 'pending',
                'amount' => (float) $items->sum('total'),
                'paid' => 0,
                'balance' => (float) $items->sum('total'),
                'discount' => 0,
                'transaction' => null,
                'items' => $items,
            ];
        }

        return [
            'status' => 'none',
            'label' => 'Not sent to POS',
            'class' => 'none',
            'amount' => 0,
            'paid' => 0,
            'balance' => 0,
            'discount' => 0,
            'transaction' => null,
            'items' => collect(),
        ];
        }
}
