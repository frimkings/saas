<?php

namespace App\Support\Clinical;

use App\Models\User;
use App\Support\Access\Access;
use App\Support\RequestMemo;

/**
 * Who may change or remove a line on a visit's prescription (cart).
 *
 * A doctor's line is theirs: another doctor sees it but leaves it alone. A line the desk put on
 * at the till (a frame, a case, or anything added by someone who does not see patients) belongs
 * to no doctor, so any doctor at the visit may change or remove it.
 */
final class PrescriptionLines
{
    /** True when this person sees patients (consultations and prescriptions). */
    public static function addedByPrescriber(mixed $addedBy): bool
    {
        if ($addedBy === null || $addedBy === '' || (int) $addedBy <= 0) {
            return false;
        }

        $id = (int) $addedBy;

        return app(RequestMemo::class)->remember('prescriber:'.$id, fn () => Access::allows(User::find($id), 'clinical.records'));
    }

    /** May the signed-in doctor change or remove a line this person added? */
    public static function canChange(mixed $addedBy, mixed $me): bool
    {
        if ($addedBy === null || $addedBy === '' || (int) $addedBy === (int) $me) {
            return true;
        }

        return ! self::addedByPrescriber($addedBy);
    }
}
