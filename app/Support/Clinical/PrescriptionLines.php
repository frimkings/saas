<?php

namespace App\Support\Clinical;

use App\Models\User;
use App\Support\Access\Access;
use App\Support\RequestMemo;

/**
 * Who may change or remove a line on a visit's prescription (cart).
 *
 * Until a line is sold or dispensed, any doctor at the visit may change or remove it, whoever added
 * it (11 Dec 2026; it used to be the adding doctor only). Sold and dispensed lines are locked by the
 * callers, not here.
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
        return true;
    }
}
