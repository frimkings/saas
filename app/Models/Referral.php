<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\BelongsToBranch;

class Referral extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = [
        'letter_type',
        'referred_by',
        'patient_id',
        'consultation_id',
        'referral_to',
        'urgency',
        'referral_date',
        'patient_name',
        'patient_age_sex',
        'patient_contact',
        // Referral fields
        'complaint',
        'history',
        'va_od',
        'va_os',
        'refraction',
        'anterior_segment',
        'posterior_segment',
        'iop',
        'diagnosis',
        'reason_for_referral',
        'management',
        // Medical Report fields
        'clinical_findings',
        'treatment',
        'recommendation',
        // Excuse Duty fields
        'excuse_from_date',
        'excuse_to_date',
        'excuse_notes',
        'status',
        'updated_by',
        'issued_by',
        'issued_at',
        'printed_by',
        'printed_at',
    ];

    /** How soon the patient should be seen; the usual three referral priorities. */
    public const URGENCIES = [
        'routine' => 'Routine',
        'urgent' => 'Urgent (within a week)',
        'emergency' => 'Emergency (same day)',
    ];

    public function consultation()
    {
        return $this->belongsTo(Consultations::class, 'consultation_id');
    }

    /** The longest excuse from duty one letter may give; longer needs a medical report and review. */
    public const MAX_EXCUSE_DAYS = 60;

    protected $casts = [
        'referral_date'    => 'date',
        'excuse_from_date' => 'date',
        'excuse_to_date'   => 'date',
        'printed_at'       => 'datetime',
    ];

    public static array $letterTypeLabels = [
        'referral'       => 'Referral Letter',
        'medical_report' => 'Medical Report',
        'excuse_duty'    => 'Excuse Duty Letter',
    ];

    public static function defaultExcuseNotes(): string
    {
        return "The patient has been advised to be excused from work / school duties from {excused_from} to {excused_until} due to medical reasons.\n\n"
            . "The patient is expected to resume normal duties thereafter, unless otherwise reviewed.\n\n"
            . "Please accord this letter the necessary attention. Thank you.";
    }

    public function getLetterTypeLabelAttribute(): string
    {
        return self::$letterTypeLabels[$this->letter_type] ?? ucfirst($this->letter_type);
    }

    public function getDiagnosisDisplayAttribute(): string
    {
        if (!$this->diagnosis) return '';
        $decoded = json_decode($this->diagnosis, true);
        return is_array($decoded) ? implode(', ', $decoded) : $this->diagnosis;
    }

    public function referredBy()
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
