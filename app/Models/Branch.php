<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Branch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid',
        'clinic_id',
        'code',
        'name',
        'address',
        'contact',
        'email',
        'timezone',
        'receipt_prefix',
        'public_booking_key',
        'online_booking_enabled',
        'map_link',
        'whatsapp_link',
        'is_default',
        'is_active',
        'is_lab',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'till_float' => 'decimal:2',
        'is_active' => 'boolean',
        'online_booking_enabled' => 'boolean',
        // Glazes spectacle orders for the clinic's other branches (App\Services\Optical\BranchLabService).
        'is_lab' => 'boolean',
        // SMS limit (App\Services\Messaging\BranchSmsLimits); set through that service, not mass assignment.
        'sms_limit' => 'integer',
        'sms_used' => 'integer',
        'sms_warned_at' => 'datetime',
        'sms_out_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Branch $branch): void {
            $branch->uuid ??= (string) Str::uuid();
            // Every branch can take website bookings once switched on (the key alone does nothing).
            $branch->public_booking_key ??= Str::random(48);
        });
    }

    public function clinic()
    {
        return $this->belongsTo(Clinic::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['status', 'is_default', 'joined_at', 'left_at'])
            ->withTimestamps();
    }

    public function patients()
    {
        return $this->hasMany(Patient::class, 'home_branch_id');
    }

    public function appointments()
    {
        return $this->hasMany(Appointments::class);
    }

    public function consultations()
    {
        return $this->hasMany(Consultations::class);
    }

    public function clearances()
    {
        return $this->hasMany(CashierPatientClearance::class);
    }

    public function lensOrders()
    {
        return $this->hasMany(LensOrder::class);
    }
}
