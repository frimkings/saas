<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Stock extends Model
{
    use HasFactory, BelongsToBranch;

    protected $table = 'stock_movements';

    protected $fillable = [
        'product_id',
        'inventory_lot_id',
        'reverses_id',
        'user_id',
        'reference_no',
        'movement_type',
        'supplier',
        'batch_number',
        'quantity_before',
        'quantity',
        'quantity_after',
        'cost_price',
        'cost_price_before',
        'selling_price_before',
        'selling_price_after',
        'manufacture_date',
        'expiry_date',
        'notes',
    ];

    protected $casts = [
        'quantity_before' => 'integer',
        'quantity' => 'integer',
        'quantity_after' => 'integer',
        'cost_price' => 'decimal:2',
        'cost_price_before' => 'decimal:2',
        'selling_price_before' => 'decimal:2',
        'selling_price_after' => 'decimal:2',
        'manufacture_date' => 'date',
        'expiry_date' => 'date',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** The delivery a reversal row undoes. */
    public function reverses()
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    /** Reversal rows of this delivery (their quantities are negative). */
    public function reversals()
    {
        return $this->hasMany(self::class, 'reverses_id');
    }

    /** Units of this delivery already taken back out by reversals. */
    public function reversedQuantity(): int
    {
        return -(int) ($this->relationLoaded('reversals') ? $this->reversals->sum('quantity') : $this->reversals()->sum('quantity'));
    }
}
