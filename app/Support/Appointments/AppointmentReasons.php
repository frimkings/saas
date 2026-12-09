<?php

namespace App\Support\Appointments;

use App\Models\AppointmentReason;
use App\Models\AuditTrail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The clinic's appointment reasons (10 Dec 2026). Staff add and rename them from the reason picker.
 * A clinic with none yet gets the former built-in list. "Other" always comes last and is not stored:
 * choosing it asks for the reason to be typed.
 */
final class AppointmentReasons
{
    public const OTHER = 'Other';

    public const DEFAULTS = [
        'Comprehensive Eye Exam', 'Contact Lens Fitting', 'Follow-up Visit', 'Glaucoma Review', 'Diabetic Review',
        'Post-op Review', 'Glasses Pickup', 'Glaucoma Evaluation', 'Diabetic Eye Exam', 'To submit Report',
        'Fundus Dilation', 'Cyclorefraction', 'Refraction Update',
    ];

    /** @return list<string> the clinic's reasons in order, then "Other". */
    public static function names(): array
    {
        $names = AppointmentReason::orderBy('sort')->orderBy('name')->pluck('name')->all();
        if ($names === [] && AppointmentReason::clinicIdForWrite() !== null) {
            foreach (self::DEFAULTS as $i => $name) {
                AppointmentReason::firstOrCreate(['name' => $name], ['sort' => $i + 1]);
            }
            $names = AppointmentReason::orderBy('sort')->orderBy('name')->pluck('name')->all();
        }
        if ($names === []) {
            $names = self::DEFAULTS;
        }

        return [...array_values(array_diff($names, [self::OTHER])), self::OTHER];
    }

    private static function clean(string $name): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', trim($name)) ?? '', 0, 200);
    }

    private static function check(string $name, ?int $ignoreId = null): void
    {
        if (mb_strlen($name) < 3 || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['reason' => 'A reason needs 3 to 100 characters.']);
        }
        if (strcasecmp($name, self::OTHER) === 0) {
            throw ValidationException::withMessages(['reason' => '"Other" is already on the list.']);
        }
        $taken = AppointmentReason::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['reason' => 'That reason is already on the list. Pick it instead.']);
        }
    }

    /** Add a reason to the clinic's list; returns its name. */
    public static function add(string $name): string
    {
        self::names(); // make sure the defaults are in before the new one
        $name = self::clean($name);
        $existing = AppointmentReason::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('name');
        if ($existing) {
            return $existing;
        }
        self::check($name);
        $reason = AppointmentReason::create(['name' => $name, 'sort' => (int) AppointmentReason::max('sort') + 1, 'created_by' => Auth::id()]);
        AuditTrail::record('appointments.reason_added', 'Added appointment reason "'.$name.'"', $reason, [], ['name' => $name]);

        return $reason->name;
    }

    /** Fix a reason's name on the list. Appointments already booked keep the name they were booked with. */
    public static function rename(string $old, string $new): string
    {
        $reason = AppointmentReason::where('name', $old)->first();
        if (! $reason) {
            throw ValidationException::withMessages(['reason' => 'That reason can\'t be renamed.']);
        }
        $new = self::clean($new);
        if ($new === $reason->name) {
            return $new;
        }
        self::check($new, $reason->id);
        $reason->update(['name' => $new]);
        AuditTrail::record('appointments.reason_renamed', 'Renamed appointment reason "'.$old.'" to "'.$new.'"', $reason, ['name' => $old], ['name' => $new]);

        return $new;
    }
}
