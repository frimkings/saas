<?php

namespace App\Services\Inventory;

use App\Models\AuditTrail;
use App\Models\InventoryLot;
use App\Models\Product;
use App\Models\Stock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock Receiving (11 Dec 2026): one place for taking a delivery into stock (the form and the CSV import),
 * checking what a delivery's rules are, and reversing a delivery recorded by mistake.
 *
 * - Drugs (and categories set to keep them) need a batch number, manufacture date and expiry date;
 *   other products take none (Category::tracksBatchExpiry()).
 * - The product's cost follows the latest delivery. Its selling price changes only when a new one is
 *   given, by someone who manages inventory.
 * - A reversal never deletes: it adds a row with a negative quantity that points at the delivery, takes
 *   the units back out of that delivery's batch, and puts the cost and price back when nothing changed them since.
 */
class StockReceivingService
{
    public function __construct(private BranchInventoryService $inventory) {}

    /**
     * The checks a delivery line must pass, as messages keyed by field (empty when it can be received).
     *
     * @param array{quantity:mixed,cost_price:mixed,batch_number:?string,manufacture_date:?string,expiry_date:?string,new_selling_price:mixed} $line
     */
    public function problems(?Product $product, array $line, bool $canSetPrice): array
    {
        $errors = [];
        if (! $product) return ['product' => 'No such product.'];
        if ($product->made_to_order) {
            return ['product' => 'This product is made to order, so its stock is not counted. Untick "Made to order" on the product to keep it in stock.'];
        }
        $qty = $line['quantity'] ?? null;
        if (! is_numeric($qty) || (int) $qty != $qty || (int) $qty < 1 || (int) $qty > 1000000) $errors['quantity'] = 'Enter a whole quantity of at least 1.';
        $cost = $line['cost_price'] ?? '';
        if ($cost !== '' && $cost !== null && (! is_numeric($cost) || (float) $cost < 0)) $errors['cost_price'] = 'Enter a cost of 0 or more.';

        if ($product->tracksBatchExpiry()) {
            $batch = trim((string) ($line['batch_number'] ?? ''));
            if ($batch === '') $errors['batch_number'] = 'A drug needs its batch number.';
            elseif (mb_strlen($batch) > 100) $errors['batch_number'] = 'The batch number is too long.';
            $made = $this->date($line['manufacture_date'] ?? null);
            $expires = $this->date($line['expiry_date'] ?? null);
            if (! $made) $errors['manufacture_date'] = 'A drug needs its manufacture date.';
            if (! $expires) $errors['expiry_date'] = 'A drug needs its expiry date.';
            elseif ($made && $expires <= $made) $errors['expiry_date'] = 'The expiry date must be after the manufacture date.';
            elseif ($expires < now()->toDateString()) $errors['expiry_date'] = 'This delivery has already expired, so it cannot be received into stock.';
            if ($made && $made > now()->toDateString()) $errors['manufacture_date'] = 'The manufacture date cannot be in the future.';
        }

        $price = $line['new_selling_price'] ?? '';
        if ($price !== '' && $price !== null) {
            $costNow = ($cost === '' || $cost === null) ? (float) $product->cost_price : (float) $cost;
            if (! $canSetPrice) $errors['new_selling_price'] = 'Only staff who manage products can change the selling price.';
            elseif (! is_numeric($price) || (float) $price <= 0) $errors['new_selling_price'] = 'Enter a selling price above 0.';
            elseif ((float) $price < $costNow) $errors['new_selling_price'] = 'The selling price cannot be below the cost price.';
        }

        return $errors;
    }

    /** Takes one checked line into this branch's stock and records it under $reference. */
    public function receive(Product $product, array $line, string $reference, ?string $supplier = null, ?string $notes = null): Stock
    {
        return DB::transaction(function () use ($product, $line, $reference, $supplier, $notes) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $tracked = $product->tracksBatchExpiry();
            $qty = (int) $line['quantity'];
            $cost = ($line['cost_price'] ?? '') === '' || $line['cost_price'] === null ? (float) $product->cost_price : (float) $line['cost_price'];
            $batch = $tracked ? trim((string) $line['batch_number']) : null;
            $made = $tracked ? $this->date($line['manufacture_date'] ?? null) : null;
            $expires = $tracked ? $this->date($line['expiry_date'] ?? null) : null;
            $newPrice = ($line['new_selling_price'] ?? '') === '' || $line['new_selling_price'] === null ? null : round((float) $line['new_selling_price'], 2);
            if ($newPrice !== null && abs($newPrice - (float) $product->selling_price) < 0.005) $newPrice = null;

            $before = $this->inventory->quantity($product);
            $old = ['quantity' => $before, 'cost_price' => (float) $product->cost_price, 'selling_price' => (float) $product->selling_price];

            $product->cost_price = $cost;
            if ($newPrice !== null) $product->selling_price = $newPrice;
            $product->save();
            $this->inventory->increase($product, $qty, ['batch_number' => $batch, 'manufacture_date' => $made, 'expiry_date' => $expires, 'unit_cost' => $cost]);
            // A dated delivery becomes a stock batch of its own: remember which, so a reversal takes from it.
            $lotId = ($batch || $expires) ? InventoryLot::withoutGlobalScopes()->where('product_id', $product->id)
                ->where('branch_id', app(TenantContext::class)->branchId())->orderByDesc('id')->value('id') : null;

            $movement = Stock::create([
                'product_id' => $product->id, 'inventory_lot_id' => $lotId, 'user_id' => Auth::id(),
                'reference_no' => $reference, 'movement_type' => 'received', 'supplier' => $supplier ?: null,
                'batch_number' => $batch, 'quantity_before' => $before, 'quantity' => $qty, 'quantity_after' => $before + $qty,
                'cost_price' => $cost, 'cost_price_before' => $old['cost_price'],
                'selling_price_before' => $newPrice !== null ? $old['selling_price'] : null, 'selling_price_after' => $newPrice,
                'manufacture_date' => $made, 'expiry_date' => $expires, 'notes' => $notes ?: null,
            ]);

            AuditTrail::record('stock.received', "Received {$qty} unit(s) of {$product->name} - {$reference}"
                . ($newPrice !== null ? '; selling price ' . number_format($old['selling_price'], 2) . ' → ' . number_format($newPrice, 2) : ''),
                $movement, $old, [
                    'quantity' => $before + $qty, 'received_quantity' => $qty, 'supplier' => $movement->supplier, 'batch_number' => $batch,
                    'cost_price' => $cost, 'selling_price' => (float) $product->selling_price, 'manufacture_date' => $made, 'expiry_date' => $expires,
                    'reference_no' => $reference,
                ]);

            return $movement;
        });
    }

    /**
     * How many units of a delivery can still be reversed, and why not when none can.
     *
     * @return array{0:int,1:?string} [units, reason when 0 or fewer than were received]
     */
    public function reversible(Stock $delivery): array
    {
        if ($delivery->movement_type !== 'received' || $delivery->reverses_id || ! str_starts_with((string) $delivery->reference_no, 'GRN-')) {
            return [0, 'Only deliveries recorded on Stock Receiving can be reversed here.'];
        }
        $left = (int) $delivery->quantity - $delivery->reversedQuantity();
        if ($left <= 0) return [0, 'This delivery has already been reversed.'];

        $lot = $this->lotOf($delivery);
        if ($lot === false) return [0, 'The stock batch this delivery went into could not be found, so it cannot be reversed safely. Correct it with a stock count instead.'];
        $onHand = $lot ? (int) $lot->quantity : $this->inventory->quantity($delivery->product, $delivery->branch_id);
        $units = max(0, min($left, $onHand));
        if ($units === 0) return [0, 'All of this delivery has already been sold or used, so there is nothing to take back.'];

        return [$units, $units < $left ? ($left - $units) . ' of these units were already sold or used and stay as they are.' : null];
    }

    /** Takes a mistaken delivery's units back out of stock (as many as are still there) and records why. */
    public function reverse(Stock $delivery, string $reason): Stock
    {
        return DB::transaction(function () use ($delivery, $reason) {
            $delivery = Stock::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            [$units, $why] = $this->reversible($delivery);
            if ($units <= 0) throw ValidationException::withMessages(['reverse' => $why]);

            $product = Product::whereKey($delivery->product_id)->lockForUpdate()->firstOrFail();
            $lot = $this->lotOf($delivery) ?: null;
            $before = $this->inventory->quantity($product, $delivery->branch_id);
            $this->inventory->decrease($product, $units, $delivery->branch_id, $lot?->id);

            $restored = [];
            $later = Stock::where('product_id', $product->id)->where('id', '>', $delivery->id)->where('movement_type', 'received');
            if ($delivery->cost_price_before !== null && (clone $later)->doesntExist()
                && abs((float) $product->cost_price - (float) $delivery->cost_price) < 0.005) {
                $restored['cost_price'] = (float) $delivery->cost_price_before;
            }
            if ($delivery->selling_price_after !== null && (clone $later)->whereNotNull('selling_price_after')->doesntExist()
                && abs((float) $product->selling_price - (float) $delivery->selling_price_after) < 0.005) {
                $restored['selling_price'] = (float) $delivery->selling_price_before;
            }
            if ($restored) $product->forceFill($restored)->save();

            $n = $delivery->reversals()->count();
            $reversal = Stock::create([
                'product_id' => $product->id, 'inventory_lot_id' => $lot?->id, 'reverses_id' => $delivery->id, 'user_id' => Auth::id(),
                'reference_no' => 'REV-' . $delivery->reference_no . ($n ? '-' . ($n + 1) : ''), 'movement_type' => 'reversed',
                'supplier' => $delivery->supplier, 'batch_number' => $delivery->batch_number,
                'quantity_before' => $before, 'quantity' => -$units, 'quantity_after' => $before - $units,
                'cost_price' => $delivery->cost_price, 'manufacture_date' => $delivery->manufacture_date, 'expiry_date' => $delivery->expiry_date,
                'notes' => $reason,
            ]);

            AuditTrail::record('stock.reversed', "Reversed {$units} unit(s) of {$product->name} from {$delivery->reference_no}: {$reason}", $reversal,
                ['quantity' => $before, 'cost_price' => (float) $delivery->cost_price, 'selling_price' => $delivery->selling_price_after !== null ? (float) $delivery->selling_price_after : null],
                ['quantity' => $before - $units] + $restored, null, true);

            return $reversal;
        });
    }

    /**
     * The stock batch a delivery went into: the one it remembers, or for older deliveries the only batch
     * matching its batch number, expiry and size. Null when the product keeps no batches at this branch;
     * false when it does but none matches (reversing would take from the wrong batch).
     */
    private function lotOf(Stock $delivery): InventoryLot|false|null
    {
        $lots = InventoryLot::withoutGlobalScopes()->where('product_id', $delivery->product_id)->where('branch_id', $delivery->branch_id);
        if ($delivery->inventory_lot_id) return (clone $lots)->whereKey($delivery->inventory_lot_id)->first() ?: false;
        if ((clone $lots)->doesntExist()) return null;
        // An undated delivery went into no batch of its own; with batches on the shelf we can't tell which units were its.
        if (! $delivery->batch_number && ! $delivery->expiry_date) return false;

        $match = (clone $lots)->where('opening_quantity', (int) $delivery->quantity)
            ->when($delivery->batch_number, fn ($q, $b) => $q->where('batch_number', $b), fn ($q) => $q->whereNull('batch_number'))
            ->when($delivery->expiry_date, fn ($q, $e) => $q->whereDate('expiry_date', $e->toDateString()), fn ($q) => $q->whereNull('expiry_date'))
            ->get();

        return $match->count() === 1 ? $match->first() : false;
    }

    private function date($value): ?string
    {
        if ($value === null || trim((string) $value) === '') return null;
        try {
            return \Carbon\Carbon::parse(trim((string) $value))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
