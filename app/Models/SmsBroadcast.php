<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/** One Communications → Broadcast send and how far it has got (see SmsBroadcastRunner). */
class SmsBroadcast extends Model
{
    use BelongsToClinic;

    protected $fillable = ['user_id', 'message', 'occasion', 'audience', 'custom_months', 'status', 'total', 'sent',
        'already_had', 'failed', 'last_patient_id', 'stop_reason', 'locked_until', 'finished_at'];

    protected $casts = ['locked_until' => 'datetime', 'finished_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function done(): int
    {
        return $this->sent + $this->already_had + $this->failed;
    }

    public function percent(): int
    {
        return $this->total > 0 ? min(100, (int) floor($this->done() * 100 / $this->total)) : 100;
    }
}
