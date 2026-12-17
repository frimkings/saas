<?php

namespace App\Livewire\Admin;

use App\Models\AuditTrail;
use App\Models\Setting;
use App\Support\Access\Access;
use Livewire\Component;

/**
 * Settings → Prescribing (9 Dec 2026): whether doctors see prices, and whether the front desk
 * chooses and prices the lens after the doctor names the lens type, and whether the front desk may add
 * drugs and lenses to a patient's bill at the till. See PrescribingRules.
 */
class PrescribingSettingsComponent extends Component
{
    public bool $doctors_see_prices = true;
    public bool $desk_prices_lenses = false;
    public bool $desk_adds_rx_items = false;
    public bool $desk_changes_doctor_lens = false;
    public bool $doctors_see_lens_stock = false;
    public bool $doctors_see_inhouse_lens_prices = false;
    public bool $doctors_see_optical_lens_prices = false;
    public bool $patient_alerts_enabled = false;
    public bool $patient_alerts_require_ack = true;
    public bool $patient_alerts_front_desk = false;
    public bool $classic_patient_folder = false;

    public function mount(): void
    {
        abort_unless(Access::can('settings.manage'), 403);
        $this->loadFrom(Setting::getSettings());
    }

    public function save(): void
    {
        abort_unless(Access::can('settings.manage'), 403);
        $this->validate(['doctors_see_prices' => 'boolean', 'desk_prices_lenses' => 'boolean', 'desk_adds_rx_items' => 'boolean', 'desk_changes_doctor_lens' => 'boolean', 'doctors_see_lens_stock' => 'boolean', 'doctors_see_inhouse_lens_prices' => 'boolean', 'doctors_see_optical_lens_prices' => 'boolean',
            'patient_alerts_enabled' => 'boolean', 'patient_alerts_require_ack' => 'boolean', 'patient_alerts_front_desk' => 'boolean', 'classic_patient_folder' => 'boolean']);

        $setting = Setting::getSettings();
        $before = ['doctors_see_prices' => (bool) $setting->doctors_see_prices, 'desk_prices_lenses' => (bool) $setting->desk_prices_lenses,
            'desk_adds_rx_items' => (bool) $setting->desk_adds_rx_items,
            'desk_changes_doctor_lens' => (bool) $setting->desk_changes_doctor_lens,
            'doctors_see_lens_stock' => (bool) $setting->doctors_see_lens_stock,
            'doctors_see_inhouse_lens_prices' => (bool) $setting->doctors_see_inhouse_lens_prices,
            'doctors_see_optical_lens_prices' => (bool) $setting->doctors_see_optical_lens_prices,
            'patient_alerts_enabled' => (bool) $setting->patient_alerts_enabled,
            'patient_alerts_require_ack' => (bool) ($setting->patient_alerts_require_ack ?? true),
            'patient_alerts_front_desk' => (bool) $setting->patient_alerts_front_desk,
            'classic_patient_folder' => (bool) $setting->classic_patient_folder];
        $after = ['doctors_see_prices' => $this->doctors_see_prices, 'desk_prices_lenses' => $this->desk_prices_lenses,
            'desk_adds_rx_items' => $this->desk_adds_rx_items,
            'desk_changes_doctor_lens' => $this->desk_changes_doctor_lens,
            'doctors_see_lens_stock' => $this->doctors_see_lens_stock,
            'doctors_see_inhouse_lens_prices' => $this->doctors_see_inhouse_lens_prices,
            'doctors_see_optical_lens_prices' => $this->doctors_see_optical_lens_prices,
            'patient_alerts_enabled' => $this->patient_alerts_enabled,
            'patient_alerts_require_ack' => $this->patient_alerts_require_ack,
            'patient_alerts_front_desk' => $this->patient_alerts_front_desk,
            'classic_patient_folder' => $this->classic_patient_folder];
        // Only prescriptions saved from the moment it is turned on wait at the till for a lens.
        $since = $this->desk_prices_lenses
            ? ($before['desk_prices_lenses'] && $setting->desk_prices_lenses_since ? $setting->desk_prices_lenses_since : now())
            : null;
        $setting->update($after + ['desk_prices_lenses_since' => $since]);
        if ($before !== $after) {
            AuditTrail::record('settings.prescribing_changed', 'Prescribing settings changed', $setting, $before, $after);
        }
        $this->loadFrom($setting->fresh());

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Prescribing settings saved.']);
    }

    private function loadFrom(Setting $setting): void
    {
        $this->doctors_see_prices = (bool) ($setting->doctors_see_prices ?? true);
        $this->desk_prices_lenses = (bool) ($setting->desk_prices_lenses ?? false);
        $this->desk_adds_rx_items = (bool) ($setting->desk_adds_rx_items ?? false);
        $this->desk_changes_doctor_lens = (bool) ($setting->desk_changes_doctor_lens ?? false);
        $this->doctors_see_lens_stock = (bool) ($setting->doctors_see_lens_stock ?? false);
        $this->doctors_see_inhouse_lens_prices = (bool) ($setting->doctors_see_inhouse_lens_prices ?? false);
        $this->doctors_see_optical_lens_prices = (bool) ($setting->doctors_see_optical_lens_prices ?? false);
        $this->patient_alerts_enabled = (bool) ($setting->patient_alerts_enabled ?? false);
        $this->patient_alerts_require_ack = (bool) ($setting->patient_alerts_require_ack ?? true);
        $this->patient_alerts_front_desk = (bool) ($setting->patient_alerts_front_desk ?? false);
        $this->classic_patient_folder = (bool) ($setting->classic_patient_folder ?? false);
    }

    public function render()
    {
        return view('livewire.admin.prescribing-settings-component');
    }
}
