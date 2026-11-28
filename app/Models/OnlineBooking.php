<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Models\Concerns\BelongsToBranch;

class OnlineBooking extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = [
        'uuid',
        'name',
        'phone',
        'email',
        'gender',
        'dob',
        'service',
        'preferred_date',
        'preferred_time',
        'notes',
        'status',
        'source',
        'converted_patient_id',
        'converted_appointment_id',
        'handled_by',
        'handled_at',
        'decline_reason',
    ];

    /** What the patient can pick for the time of day; staff set the exact time when confirming. */
    public const TIMES = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'any' => 'Any time'];

    /** Services offered on the booking page. */
    public const SERVICES = ['Eye examination', 'Glasses / spectacles', 'Contact lenses', 'Follow-up review', 'Other'];

    protected $casts = [
        'preferred_date' => 'datetime',
        'dob' => 'date',
        'handled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function ($model) {
            $model->uuid ??= (string) Str::uuid();
        });
    }

    public function convertedPatient()
    {
        return $this->belongsTo(Patient::class, 'converted_patient_id');
    }

    public function handledBy()
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function convertedAppointment()
    {
        return $this->belongsTo(Appointments::class, 'converted_appointment_id');
    }
}
