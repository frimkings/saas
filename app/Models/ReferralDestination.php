<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/** A hospital, specialist or clinic this clinic refers patients to, offered when the next letter is written. */
class ReferralDestination extends Model
{
    use BelongsToClinic;

    protected $guarded = ['id', 'clinic_id'];

    protected $casts = ['last_used_at' => 'datetime'];

    /** Remember a destination that was just used (the most used come first next time). */
    public static function used(string $name): void
    {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') return;

        $destination = static::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? static::create(['name' => $name]);
        $destination->forceFill(['times_used' => $destination->times_used + 1, 'last_used_at' => now()])->save();
    }

    /** @return list<string> most used first */
    public static function suggestions(int $limit = 30): array
    {
        return static::query()->orderByDesc('times_used')->orderByDesc('last_used_at')->limit($limit)->pluck('name')->all();
    }
}
