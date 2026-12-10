<?php

namespace App\Livewire\Platform;

use App\Models\Clinic;
use App\Models\PlatformSetting;
use App\Services\PlatformAuditService;
use Livewire\Component;

/**
 * Platform Admin → New UI: when clinics get the redesigned patient folder (planned launch 1 Jan 2027).
 * Off (classic for everyone), on now, or on from a date. Once on, each clinic picks its default and
 * each person can still switch to the classic layout from the folder's ••• menu.
 */
class NewUiComponent extends Component
{
    public string $mode = 'off';   // off | on | date
    public string $startsOn = '2027-01-01';
    /** Clinics that get it before everyone else (early access). */
    public array $earlyClinics = [];
    public string $clinicSearch = '';

    public function mount(): void
    {
        $this->earlyClinics = PlatformSetting::newPatientFolderEarlyClinics();
        $value = (string) PlatformSetting::get(PlatformSetting::NEW_PATIENT_FOLDER_KEY, 'off');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            [$this->mode, $this->startsOn] = ['date', $value];
        } else {
            $this->mode = $value === 'on' ? 'on' : 'off';
        }
    }

    public function save(PlatformAuditService $audit): void
    {
        $this->validate([
            'mode' => 'required|in:off,on,date',
            'startsOn' => 'required_if:mode,date|nullable|date_format:Y-m-d',
        ], ['startsOn.required_if' => 'Pick the date it turns on.']);

        $old = PlatformSetting::get(PlatformSetting::NEW_PATIENT_FOLDER_KEY, 'off');
        $new = $this->mode === 'date' ? $this->startsOn : $this->mode;
        PlatformSetting::put([PlatformSetting::NEW_PATIENT_FOLDER_KEY => $new]);
        $audit->record('PLATFORM_NEW_UI_UPDATED', null, ['new_patient_folder' => $old], ['new_patient_folder' => $new]);

        session()->flash('new_ui_message', match (true) {
            $this->mode === 'on' => 'The new patient folder is on for every clinic.',
            $this->mode === 'date' => 'The new patient folder turns on for every clinic on '.\Carbon\Carbon::parse($this->startsOn)->format('j F Y').'.',
            default => 'The new patient folder is off: every clinic uses the classic layout.',
        });
    }

    public function addEarly(int $clinicId, PlatformAuditService $audit): void
    {
        if (! Clinic::whereKey($clinicId)->exists() || in_array($clinicId, $this->earlyClinics, true)) {
            return;
        }
        $this->saveEarly([...$this->earlyClinics, $clinicId], $audit);
        $this->clinicSearch = '';
    }

    public function removeEarly(int $clinicId, PlatformAuditService $audit): void
    {
        $this->saveEarly(array_values(array_diff($this->earlyClinics, [$clinicId])), $audit);
    }

    private function saveEarly(array $ids, PlatformAuditService $audit): void
    {
        $old = $this->earlyClinics;
        $this->earlyClinics = array_values(array_unique(array_map('intval', $ids)));
        PlatformSetting::put([PlatformSetting::NEW_PATIENT_FOLDER_EARLY_KEY => implode(',', $this->earlyClinics)]);
        $audit->record('PLATFORM_NEW_UI_EARLY_ACCESS', null, ['clinics' => $old], ['clinics' => $this->earlyClinics]);
    }

    public function render()
    {
        $term = trim($this->clinicSearch);

        return view('livewire.platform.new-ui-component', [
            'liveNow' => PlatformSetting::newPatientFolderForEveryone(),
            'early' => Clinic::whereIn('id', $this->earlyClinics)->orderBy('name')->get(['id', 'name']),
            'matches' => mb_strlen($term) >= 2
                ? Clinic::where('name', 'like', '%'.$term.'%')->whereNotIn('id', $this->earlyClinics)->orderBy('name')->limit(8)->get(['id', 'name'])
                : collect(),
        ])->layout('layouts.platform');
    }
}
