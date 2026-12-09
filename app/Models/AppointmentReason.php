<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/** A clinic's follow-up / appointment reason (see App\Support\Appointments\AppointmentReasons). */
class AppointmentReason extends Model
{
    use BelongsToClinic;

    protected $fillable = ['clinic_id', 'name', 'sort', 'created_by'];
}
