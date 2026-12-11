<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\RecordsUnitCost;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Enums\ProductFrequency;
class SaleItem extends Model
{
    use BelongsToBranch;
    use HasFactory, SoftDeletes, RecordsUnitCost;

    protected $fillable = [
        'sale_id',
        'cart_id',
        'product_id',
        'optical_product_id',
        'prescribed_quantity',   // What doctor prescribed
        'dispensed_quantity',    // What was actually given
        'refunded_quantity',
        'selling_price',
        'unit_cost',
        'subtotal',
        'insurer_amount',
        'list_price',
        'price_increase',
        'price_increase_reason',
        'price_raised_by',
        'notes',
        'frequency',
        'duration_value',
        'duration_unit',
        'eye',
        'instructions',
        'taper',
        'dosage_form',
        'dose',
        'meal_timing',
    ];

    protected $casts = [
        'cart_id' => 'integer',
        'prescribed_quantity' => 'integer',
        'dispensed_quantity' => 'integer',
        'refunded_quantity' => 'integer',
        'selling_price' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'list_price' => 'decimal:2',
        'price_increase' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'insurer_amount' => 'decimal:2',
        'frequency' => ProductFrequency::class,
        'duration_value' => 'integer',
        'taper' => 'boolean',
    ];

    /**
     * Get the product associated with this item
     */
    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function opticalProduct()
    {
        return $this->belongsTo(OpticalProduct::class)->withTrashed();
    }

    public function getDisplayProductNameAttribute(): string
    {
        return $this->opticalProduct?->name ?? $this->product?->name ?? 'Item';
    }

    /**
     * Get the sale that owns the item
     */
    public function sale()
    {
        return $this->belongsTo(Sales::class);
    }

    /** Who raised this line's price at the till (add-on). */
    public function raisedBy()
    {
        return $this->belongsTo(User::class, 'price_raised_by');
    }

    public function cart()
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * Calculate subtotal
     */
    public function calculateSubtotal()
    {
        $this->subtotal = $this->dispensed_quantity * $this->selling_price;
        return $this->subtotal;
    }

    /**
     * Check if fully dispensed
     */
    public function isFullyDispensed()
    {
        return $this->dispensed_quantity >= $this->prescribed_quantity;
    }

    /**
     * Check if partially dispensed
     */
    public function isPartiallyDispensed()
    {
        return $this->dispensed_quantity > 0 && $this->dispensed_quantity < $this->prescribed_quantity;
    }

    /**
     * Get dispensing percentage
     */
    public function getDispensingPercentageAttribute()
    {
        if ($this->prescribed_quantity == 0) {
            return 100;
        }
        
        return round(($this->dispensed_quantity / $this->prescribed_quantity) * 100, 2);
    }

    /**
     * Get undispensed quantity
     */
    public function getUndispensedQuantityAttribute()
    {
        return max(0, $this->prescribed_quantity - $this->dispensed_quantity);
    }

    /**
     * Held for a part payment: ordered (prescribed) but not handed over yet. Its stored
     * subtotal is 0 until the balance is paid (OutstandingBalancesComponent fills it in).
     */
    public function getIsOnHoldAttribute(): bool
    {
        return (int) $this->dispensed_quantity === 0 && (int) $this->prescribed_quantity > 0;
    }

    /**
     * Units that can still be refunded: a held line's whole quantity (it was taken from stock
     * when sold), otherwise what was handed over less what already came back.
     */
    public function getRefundableQuantityAttribute(): int
    {
        return $this->is_on_hold
            ? (int) $this->prescribed_quantity
            : max(0, (int) $this->dispensed_quantity - (int) $this->refunded_quantity);
    }

    /** Quantity to show on receipts and records: what was sold, including items on hold. */
    public function getShownQuantityAttribute(): int
    {
        return $this->is_on_hold ? (int) $this->prescribed_quantity : (int) $this->dispensed_quantity;
    }

    /**
     * Nothing was sold on this line: a doctor's item left at quantity 0 that went through the
     * till. Kept in the records, but left off receipts and lists.
     */
    public function getIsEmptyLineAttribute(): bool
    {
        return $this->shown_quantity === 0 && (int) $this->refunded_quantity === 0 && (float) $this->subtotal == 0.0;
    }

    /** Line amount to show: an on-hold item is still part of the sale's total. */
    public function getShownSubtotalAttribute(): float
    {
        return $this->is_on_hold
            ? round((int) $this->prescribed_quantity * (float) $this->selling_price, 2)
            : (float) $this->subtotal;
    }

    /**
     * Boot method to auto-calculate subtotal
     */
    protected function unitCostSources(): array
    {
        return ['unit_cost' => ['product_id' => Product::class, 'optical_product_id' => OpticalProduct::class]];
    }

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($saleItem) {
            if ($saleItem->isDirty(['dispensed_quantity', 'selling_price'])) {
                $saleItem->subtotal = $saleItem->dispensed_quantity * $saleItem->selling_price;
            }
        });

        // A refunded scan stops earning its referrer commission.
        static::updated(function ($saleItem) {
            if ($saleItem->product_id && $saleItem->wasChanged('refunded_quantity') && $saleItem->sale_id) {
                $sale = Sales::withoutGlobalScope('branch')->find($saleItem->sale_id);
                if ($sale) app(\App\Services\Scans\ScanCommissionService::class)->syncForSale($sale);
            }
        });
    }
}
