<?php

namespace App\Support\Clinical;

use App\Models\CashierPatientClearance;
use App\Models\PatientAlert;
use App\Models\Setting;
use App\Support\Access\Access;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Patient alerts (10 Dec 2026), owner switch in Settings → Prescribing.
 *
 * - Pop-up when a record is opened: once per visit (today's request, else the day) per staff member,
 *   and again if an alert was added or changed since they last read them.
 * - Doctors, nurses and the front desk add alerts; only clinical staff resolve them.
 * - A prescribed drug matching an allergy or resistance asks for a reason before it is added.
 */
final class PatientAlerts
{
    public static function enabled(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->patient_alerts_enabled ?? false);
    }

    public static function requireAck(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->patient_alerts_require_ack ?? true);
    }

    public static function frontDeskSees(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->patient_alerts_front_desk ?? false);
    }

    public static function canAdd(): bool
    {
        return Access::can('clinical.records') || Access::can('clearance.manage');
    }

    public static function canResolve(): bool
    {
        return Access::can('clinical.records');
    }

    /** Active alerts, critical first, newest first. */
    public static function active(int $patientId): Collection
    {
        return PatientAlert::with('author:id,name')->where('patient_id', $patientId)->active()
            ->orderByRaw("CASE WHEN level = 'critical' THEN 0 ELSE 1 END")->latest('id')->get();
    }

    /** One visit = today's request for the patient, else the day. */
    public static function visitKey(int $patientId): string
    {
        $clearanceId = CashierPatientClearance::withoutGlobalScope('branch')->where('patient_id', $patientId)
            ->where('clearance_date', now()->toDateString())->latest('id')->value('id');

        return $clearanceId ? 'c:'.$clearanceId : 'd:'.now()->toDateString();
    }

    /** Should the pop-up open for the signed-in person on this patient now? */
    public static function needsPopup(int $patientId, ?Collection $alerts = null): bool
    {
        if (! self::enabled() || ! Auth::id()) {
            return false;
        }
        $alerts ??= self::active($patientId);
        if ($alerts->isEmpty()) {
            return false;
        }

        $readAt = DB::table('patient_alert_reads')->where('patient_id', $patientId)->where('user_id', Auth::id())
            ->where('visit_key', self::visitKey($patientId))->value('read_at');

        return ! $readAt || $alerts->max('updated_at')?->gt(\Illuminate\Support\Carbon::parse($readAt));
    }

    public static function markRead(int $patientId): void
    {
        DB::table('patient_alert_reads')->updateOrInsert(
            ['patient_id' => $patientId, 'user_id' => Auth::id(), 'visit_key' => self::visitKey($patientId)],
            ['read_at' => now()],
        );
    }

    /** Active allergy / resistance alerts a drug name matches. */
    public static function drugMatches(int $patientId, string $drugName): Collection
    {
        if (! self::enabled()) {
            return collect();
        }

        return PatientAlert::where('patient_id', $patientId)->active()
            ->whereIn('type', [PatientAlert::ALLERGY, PatientAlert::RESISTANCE])->get()
            ->filter(fn (PatientAlert $a) => $a->matchesDrug($drugName))->values();
    }
}
