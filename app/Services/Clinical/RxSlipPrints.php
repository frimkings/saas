<?php

namespace App\Services\Clinical;

use App\Models\AuditTrail;
use App\Models\Consultations;
use App\Models\RxSlipPrint;
use App\Support\SupportSession;
use Illuminate\Support\Collection;

/**
 * Prescription slips the front desk prints for a patient: each print is recorded, and printing the
 * same prescription again marks the slip as a copy. A slip changed since the last print is an original.
 */
class RxSlipPrints
{
    /** Opened again by the same person this soon (a refresh, a paper jam): still the same print. */
    private const SAME_PRINT_MINUTES = 2;

    /** Not written on the slip: a change to these alone does not make it a new prescription. */
    private const NOT_ON_SLIP = ['id', 'user_id', 'prescribed_by', 'clinic_id', 'branch_id', 'created_at', 'updated_at',
        'dispensing_authorized_at', 'dispensing_authorized_by', 'dispensing_required'];

    /** Records the print. True when this same prescription was already printed, so the slip says Copy. */
    public function record(Consultations $consultation, string $kind, Collection $rows): bool
    {
        $hash = $this->hash($rows);
        $earlier = RxSlipPrint::withoutGlobalScope('branch')
            ->where('consultation_id', $consultation->id)->where('kind', $kind)->where('content_hash', $hash)
            ->oldest('id')->get();

        $last = $earlier->last();
        if ($last && (int) $last->user_id === (int) auth()->id() && $last->created_at->gt(now()->subMinutes(self::SAME_PRINT_MINUTES))) {
            return $earlier->count() > 1;
        }

        // A platform admin looking in leaves no trace in the clinic's records.
        if (! SupportSession::active()) {
            $print = RxSlipPrint::create(['consultation_id' => $consultation->id, 'user_id' => auth()->id(), 'kind' => $kind, 'content_hash' => $hash]);
            AuditTrail::record('rx.printed', ($earlier->isEmpty() ? 'Printed' : 'Reprinted (copy)')
                .($kind === RxSlipPrint::DRUG ? ' the drug prescription' : ' the spectacle prescription')
                .' of '.$consultation->created_at->format('d M Y').' at the front desk', $print, [], [], $consultation->patient_id);
        }

        return $earlier->isNotEmpty();
    }

    private function hash(Collection $rows): string
    {
        return hash('sha256', json_encode($rows->map(fn ($row) => collect($row->getAttributes())->except(self::NOT_ON_SLIP)
            ->filter(fn ($value) => $value !== null && $value !== '')->map(fn ($value) => (string) $value)->sortKeys()->all())->values()->all()));
    }
}
