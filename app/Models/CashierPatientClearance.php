<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Models\Concerns\BelongsToBranch;

class CashierPatientClearance extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;
    protected $fillable = [
        'uuid',
        'user_id',
        'patient_id',
        'service_id',
        'payment_status',
        'doctor_status',
        'clearance_date',
        'sale_id',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected static function booted(): void
    {
        static::creating(function ($model) {
            $model->uuid ??= (string) Str::uuid();
        });
    }




    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    /** Note on every bill line that is a service of the clearance itself. */
    public const SERVICE_LINE = 'Clearance Service';

    /**
     * The services this clearance was for: [['name', 'amount']], the main one first. The bill lines say;
     * without a bill (or on older records) the main service. One refunded since is left out.
     */
    public function services(): \Illuminate\Support\Collection
    {
        $lines = $this->sale?->items->filter(fn ($item) => $item->notes === self::SERVICE_LINE) ?? collect();
        $open = $lines->filter(fn ($item) => $item->dispensed_quantity > $item->refunded_quantity);
        $lines = $open->isNotEmpty() ? $open : $lines;
        if ($lines->isEmpty()) {
            return collect($this->service ? [['name' => $this->service->name, 'amount' => (float) $this->service->selling_price]] : []);
        }

        return $lines->sortBy(fn ($item) => [(int) $item->product_id === (int) $this->service_id ? 0 : 1, $item->id])
            ->map(fn ($item) => ['name' => $item->display_product_name, 'amount' => (float) $item->subtotal])->values();
    }

    public function serviceNames(string $none = '—'): string
    {
        return $this->services()->pluck('name')->implode(', ') ?: $none;
    }

    /** The main service (the consultation when there is one); services() has them all. */
    public function service()
    {
        return $this->belongsTo(\App\Models\Product::class, 'service_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    public function consultation()
    {
        return $this->hasOne(\App\Models\Consultations::class, 'clearance_id');
    }

    public function revokeLog()
    {
        return $this->hasOne(ClearanceRevokeLog::class, 'clearance_id')->latest();
    }

    public function pendingRevokeLog()
    {
        return $this->hasOne(ClearanceRevokeLog::class, 'clearance_id')
            ->where('status', ClearanceRevokeLog::STATUS_PENDING);
    }

    public function sale()
    {
        return $this->belongsTo(\App\Models\Sales::class, 'sale_id');
    }
}
