<?php

namespace Tests\Feature;

use App\Livewire\Doctor\PatientRecordsComponent;
use App\Models\{CashierPatientClearance, Consultations, Patient, Setting};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * Patient folder redesign (10 Dec 2026): the new layout by default, the clinic can make the classic one its default,
 * and each person can switch for themselves from the ••• menu.
 */
class PatientFolderLayoutTest extends TestCase
{
    use GivesClinicsAccess, \Tests\Concerns\ClinicOnPlan, DatabaseTransactions;

    private function openFolder(): \Livewire\Features\SupportTesting\Testable
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Layout', 'contact' => '0244998871', 'gender' => 'Male']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blurred vision']);

        return Livewire::test(PatientRecordsComponent::class, ['clearance' => $clearance]);
    }

    public function test_new_layout_by_default_and_each_person_switches_for_themselves(): void
    {
        $this->ownerOn('clinic-starter');
        $this->signIn($doctor = $this->staff('Doctor'));

        $folder = $this->openFolder();
        $this->assertFalse($folder->instance()->folderClassic());
        $folder->assertSee('Classic layout')->call('switchTab', 'prescription')->assertSee('Note to the patient');

        $folder->call('toggleClassicFolder');
        $this->assertTrue((bool) $doctor->fresh()->classic_patient_folder);
        $this->assertTrue($folder->instance()->folderClassic());
        $folder->assertDontSee('Note to the patient');

        $folder->call('toggleClassicFolder');
        $this->assertFalse((bool) $doctor->fresh()->classic_patient_folder);
    }

    public function test_the_clinic_default_applies_until_the_person_chooses(): void
    {
        $this->ownerOn('clinic-starter');
        $this->signIn($doctor = $this->staff('Doctor'));
        Setting::getSettings()->update(['classic_patient_folder' => true]);

        $this->assertTrue($this->openFolder()->instance()->folderClassic());

        $doctor->forceFill(['classic_patient_folder' => false])->save();
        $this->assertFalse($this->openFolder()->instance()->folderClassic());
    }
}
