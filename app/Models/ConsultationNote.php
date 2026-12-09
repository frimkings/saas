<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToBranch;

class ConsultationNote extends Model
{
    use BelongsToBranch;

    /** A signed note added to the clinical notes after the consultation locked. */
    public const CLINICAL = 'clinical_addendum';
    /** A signed note added to the management note after it locked (9 Dec 2026). */
    public const MANAGEMENT = 'management_addendum';

    protected $fillable = [
        'consultation_id',
        'patient_id',
        'user_id',
        'note_type',
        'note',
    ];

    public function consultation()
    {
        return $this->belongsTo(Consultations::class, 'consultation_id');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
