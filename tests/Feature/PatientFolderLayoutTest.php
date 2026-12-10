<?php

namespace Tests\Feature;

use App\Livewire\Doctor\PatientRecordsComponent;
use App\Livewire\Platform\NewUiComponent;
use App\Models\{CashierPatientClearance, Consultations, Patient, PlatformSetting, Setting, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * Patient folder redesign (10 Dec 2026): nobody gets it until Platform Admin → New UI turns it on (planned for
 * 1 Jan 2027). Then it is the default, the clinic can make the classic one its default, and each person can
 * switch for themselves from the ••• menu.
 */
class PatientFolderLayoutTest extends TestCase
{
    use GivesClinicsAccess, \Tests\Concerns\ClinicOnPlan, DatabaseTransactions;

    private function platformSwitch(string $value): void
    {
        PlatformSetting::put([PlatformSetting::NEW_PATIENT_FOLDER_KEY => $value]);
    }

    private function openFolder(): \Livewire\Features\SupportTesting\Testable
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Layout', 'contact' => '0244998871', 'gender' => 'Male']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blurred vision']);

        return Livewire::test(PatientRecordsComponent::class, ['clearance' => $clearance]);
    }

    public function test_classic_for_everyone_until_the_platform_turns_it_on(): void
    {
        $this->ownerOn('clinic-starter');
        $this->signIn($doctor = $this->staff('Doctor'));
        $doctor->forceFill(['classic_patient_folder' => false])->save();

        $folder = $this->openFolder();
        $this->assertTrue($folder->instance()->folderClassic());
        $folder->assertDontSee('Classic layout')->call('toggleClassicFolder');
        $this->assertFalse((bool) $doctor->fresh()->classic_patient_folder);

        $this->platformSwitch(now()->addDay()->toDateString());
        $this->assertFalse(PlatformSetting::newPatientFolder());
        $this->platformSwitch(now()->toDateString());
        $this->assertTrue(PlatformSetting::newPatientFolder());
        $this->assertFalse($this->openFolder()->instance()->folderClassic());
    }

    public function test_platform_admin_sets_the_launch(): void
    {
        $this->actingAs(User::factory()->create(['is_platform_admin' => true]));

        Livewire::test(NewUiComponent::class)->assertSet('mode', 'off')
            ->set('mode', 'date')->set('startsOn', '2027-01-01')->call('save')->assertHasNoErrors();
        $this->assertSame('2027-01-01', PlatformSetting::get(PlatformSetting::NEW_PATIENT_FOLDER_KEY));

        Livewire::test(NewUiComponent::class)->assertSet('mode', 'date')->assertSet('startsOn', '2027-01-01')
            ->set('mode', 'on')->call('save');
        $this->assertTrue(PlatformSetting::newPatientFolder());
    }

    public function test_an_early_access_clinic_gets_it_before_everyone(): void
    {
        $this->ownerOn('clinic-starter');
        $this->signIn($this->staff('Doctor'));
        $clinicId = app(\App\Support\Tenancy\TenantContext::class)->clinicId();
        $this->assertTrue($this->openFolder()->instance()->folderClassic());

        $admin = User::factory()->create(['is_platform_admin' => true]);
        $doctor = auth()->user();
        $this->actingAs($admin);
        Livewire::test(NewUiComponent::class)->call('addEarly', $clinicId)->assertSet('earlyClinics', [$clinicId]);
        $this->assertTrue(PlatformSetting::newPatientFolder($clinicId));
        $this->assertFalse(PlatformSetting::newPatientFolder($clinicId + 99999));
        $this->assertFalse(PlatformSetting::newPatientFolderForEveryone());

        $this->signIn($doctor);
        $this->assertFalse($this->openFolder()->instance()->folderClassic());

        $this->actingAs($admin);
        Livewire::test(NewUiComponent::class)->call('removeEarly', $clinicId)->assertSet('earlyClinics', []);
        $this->assertFalse(PlatformSetting::newPatientFolder($clinicId));
    }

    public function test_new_layout_by_default_and_each_person_switches_for_themselves(): void
    {
        $this->platformSwitch('on');
        $this->ownerOn('clinic-starter');
        $this->signIn($doctor = $this->staff('Doctor'));

        $folder = $this->openFolder();
        $this->assertFalse($folder->instance()->folderClassic());
        $folder->assertSee('Classic layout')->call('switchTab', 'prescription')->assertSee('Note to the patient')->assertSee('tour-replay-mg', false)
            ->call('switchTab', 'refraction')->assertSee('tour-replay-rf', false)->call('switchTab', 'prescription');

        $folder->call('toggleClassicFolder');
        $this->assertTrue((bool) $doctor->fresh()->classic_patient_folder);
        $this->assertTrue($folder->instance()->folderClassic());
        $folder->assertDontSee('Note to the patient');

        $folder->call('toggleClassicFolder');
        $this->assertFalse((bool) $doctor->fresh()->classic_patient_folder);
    }

    public function test_the_clinic_default_applies_until_the_person_chooses(): void
    {
        $this->platformSwitch('on');
        $this->ownerOn('clinic-starter');
        $this->signIn($doctor = $this->staff('Doctor'));
        Setting::getSettings()->update(['classic_patient_folder' => true]);

        $this->assertTrue($this->openFolder()->instance()->folderClassic());

        $doctor->forceFill(['classic_patient_folder' => false])->save();
        $this->assertFalse($this->openFolder()->instance()->folderClassic());
    }
}
