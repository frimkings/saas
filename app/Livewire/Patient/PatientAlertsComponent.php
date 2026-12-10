<?php

namespace App\Livewire\Patient;

use App\Models\AuditTrail;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Support\Clinical\PatientAlerts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * A patient's alerts (allergies, drug resistance, chronic conditions, important notes), 10 Dec 2026.
 *
 * mode "header": the red strip in the patient file header, plus the pop-up on opening the record.
 * mode "desk":   the list and add form in the front desk's Alerts dialog.
 * mode "banner": read-only list, e.g. in the front desk's clearance dialog.
 * Shown only while the owner's switch (Settings → Prescribing) is on.
 */
class PatientAlertsComponent extends Component
{
    #[\Livewire\Attributes\Locked]
    public int $patientId;
    #[\Livewire\Attributes\Locked]
    public string $mode = 'header';

    public bool $showPopup = false;
    public bool $readTick = false;
    public bool $showManage = false;

    public string $type = PatientAlert::ALLERGY;
    public string $level = PatientAlert::CRITICAL;
    public string $title = '';
    public string $details = '';

    public ?int $resolvingId = null;
    public string $resolveReason = '';

    public function mount(int $patientId, string $mode = 'header'): void
    {
        // Only a patient of this clinic (Patient is clinic-scoped).
        $this->patientId = Patient::findOrFail($patientId)->id;
        $this->mode = $mode;
        if (in_array($mode, ['header', 'bar'], true) && PatientAlerts::needsPopup($patientId)) {
            $this->showPopup = true;
        }
    }

    public function acknowledge(): void
    {
        if (PatientAlerts::requireAck() && ! $this->readTick) {
            $this->addError('readTick', 'Tick to confirm you have read the alerts.');

            return;
        }
        PatientAlerts::markRead($this->patientId);
        $this->showPopup = false;
        $this->readTick = false;
        $this->resetErrorBag('readTick');
    }

    public function openManage(): void
    {
        $this->showManage = true;
        $this->resetForm();
    }

    public function closeManage(): void
    {
        $this->showManage = false;
        $this->resetForm();
    }

    public function updatedType(string $type): void
    {
        // Allergies and resistance are red by default; conditions and notes amber.
        $this->level = in_array($type, [PatientAlert::ALLERGY, PatientAlert::RESISTANCE], true) ? PatientAlert::CRITICAL : PatientAlert::INFO;
    }

    public function addAlert(): void
    {
        abort_unless(PatientAlerts::enabled() && PatientAlerts::canAdd(), 403);
        $this->validate([
            'type' => ['required', Rule::in(array_keys(PatientAlert::TYPES))],
            'level' => ['required', Rule::in([PatientAlert::CRITICAL, PatientAlert::INFO])],
            'title' => 'required|string|min:2|max:150',
            'details' => 'nullable|string|max:1000',
        ], [], ['title' => 'alert']);

        $patient = Patient::findOrFail($this->patientId);
        $alert = PatientAlert::create([
            'patient_id' => $patient->id,
            'branch_id' => app(\App\Support\Tenancy\TenantContext::class)->branchId(),
            'type' => $this->type,
            'level' => $this->level,
            'title' => trim($this->title),
            'details' => trim($this->details) ?: null,
            'created_by' => Auth::id(),
        ]);
        AuditTrail::record('patient.alert_added', 'Added patient alert: '.$alert->shortLabel(), $alert, [],
            $alert->only(['type', 'level', 'title', 'details']), $patient->id);
        // The person who added it has read it.
        PatientAlerts::markRead($patient->id);

        $this->resetForm();
        $this->dispatch('patient-alerts-changed', patientId: $patient->id);
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Alert added to the patient.']);
    }

    public function startResolve(int $id): void
    {
        abort_unless(PatientAlerts::canResolve(), 403);
        $this->resolvingId = $id;
        $this->resolveReason = '';
        $this->resetErrorBag('resolveReason');
    }

    public function cancelResolve(): void
    {
        $this->resolvingId = null;
        $this->resolveReason = '';
    }

    public function resolveAlert(): void
    {
        abort_unless(PatientAlerts::enabled() && PatientAlerts::canResolve(), 403);
        $this->validate(['resolveReason' => 'required|string|min:3|max:255'], [], ['resolveReason' => 'reason']);
        $alert = PatientAlert::where('patient_id', $this->patientId)->active()->findOrFail($this->resolvingId);
        $alert->update(['resolved_at' => now(), 'resolved_by' => Auth::id(), 'resolve_reason' => trim($this->resolveReason)]);
        AuditTrail::record('patient.alert_resolved', 'Resolved patient alert: '.$alert->shortLabel(), $alert, [],
            ['resolve_reason' => $alert->resolve_reason], $this->patientId);

        $this->cancelResolve();
        $this->dispatch('patient-alerts-changed', patientId: $this->patientId);
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Alert marked resolved. It stays in the history.']);
    }

    #[\Livewire\Attributes\On('patient-alerts-changed')]
    public function refreshAlerts(): void
    {
        // Re-render; alerts are read fresh in render().
    }

    private function resetForm(): void
    {
        $this->type = PatientAlert::ALLERGY;
        $this->level = PatientAlert::CRITICAL;
        $this->title = '';
        $this->details = '';
        $this->resolvingId = null;
        $this->resolveReason = '';
        $this->resetValidation();
    }

    public function render()
    {
        $enabled = PatientAlerts::enabled();
        $alerts = $enabled ? PatientAlerts::active($this->patientId) : collect();
        $resolved = $enabled && ($this->showManage || $this->mode === 'desk')
            ? PatientAlert::with(['author:id,name', 'resolver:id,name'])->where('patient_id', $this->patientId)
                ->whereNotNull('resolved_at')->latest('resolved_at')->limit(10)->get()
            : collect();

        return view('livewire.patient.patient-alerts-component', [
            'enabled' => $enabled,
            'alerts' => $alerts,
            'resolved' => $resolved,
            'requireAck' => PatientAlerts::requireAck(),
            'canAdd' => PatientAlerts::canAdd(),
            'canResolve' => PatientAlerts::canResolve(),
            'types' => PatientAlert::TYPES,
        ]);
    }
}
