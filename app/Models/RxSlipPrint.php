<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** One prescription slip opened to print at the front desk. */
class RxSlipPrint extends Model
{
    use BelongsToBranch;

    public const SPECTACLE = 'spectacle';
    public const DRUG = 'drug';

    protected $guarded = ['id', 'clinic_id', 'branch_id'];

    public function user() { return $this->belongsTo(User::class); }
    public function consultation() { return $this->belongsTo(Consultations::class, 'consultation_id')->withoutGlobalScope('branch'); }
}
