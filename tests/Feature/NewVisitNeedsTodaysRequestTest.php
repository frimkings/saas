<?php

namespace Tests\Feature;

use App\Livewire\Doctor\PatientRecordsComponent;
use App\Models\{CashierPatientClearance, Consultations, Diagnosis, Patient};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** A new consultation needs today's service request, paid and unused; otherwise the page shows and edits earlier records only. */
class NewVisitNeedsTodaysRequestTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private Patient $patient;

    private function request(string $date, string $status = 'Paid'): CashierPatientClearance
    {
        $this->patient ??= Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Ama Owusu', 'contact' => '0244111222', 'gender' => 'Female']);

        return CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $this->patient->id, 'clearance_date' => $date,
            'payment_status' => $status, 'doctor_status' => false]);
    }

    private function fillAndSave($page)
    {
        $diagnosis = Diagnosis::firstOrCreate(['name' => 'Conjunctivitis']);

        return $page->call('switchTab', 'consultation')->set('state.chiefComplaint', 'Red eye')
            ->call('addDiagnosis', $diagnosis->id, $diagnosis->name)->call('createConsultation');
    }

    public function test_todays_paid_request_opens_the_new_consultation_form(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today])->call('switchTab', 'consultation')
            ->assertSet('newVisitBlock', null)->assertDontSeeHtml('data-new-visit-block')->assertSee('Save Consultation');
        $this->fillAndSave($page)->assertHasNoErrors();
        $this->assertSame(1, Consultations::where('clearance_id', $today->id)->count());
    }

    public function test_an_earlier_days_request_shows_the_record_but_no_new_form_and_saving_is_refused(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $old = $this->request(today()->subDays(3)->toDateString());

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $old])->call('switchTab', 'consultation')
            ->assertSeeHtml('data-new-visit-block')->assertSee('No service request today')->assertSee(today()->subDays(3)->format('j M Y'))
            ->assertDontSee('Save Consultation');
        // Calling the save anyway (the form is not there) is refused too.
        $this->fillAndSave($page);
        $this->assertSame(0, Consultations::count());

        // A refraction has no visit to belong to either.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $old])
            ->set('state.subjective_od_sphere', -1)->set('state.subjective_os_sphere', -1)
            ->set('state.subjective_od_bcva', '6/6')->set('state.subjective_os_bcva', '6/6')
            ->call('saveRefraction')->assertHasNoErrors();
        $this->assertSame(0, \App\Models\Refractions::count());
    }

    public function test_an_unpaid_request_today_waits_for_payment_then_opens(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString(), 'Unpaid');

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today])->call('switchTab', 'consultation')
            ->assertSee('Waiting for payment')->assertDontSee('Save Consultation');
        $this->fillAndSave($page);
        $this->assertSame(0, Consultations::count());

        $today->update(['payment_status' => 'Paid']);
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'consultation')->assertSee('Save Consultation');
    }

    public function test_after_24_hours_nobody_edits_the_visit_or_its_prescription_not_even_its_doctor(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();
        $visit = Consultations::sole();

        // Within 24 hours its own doctor may still edit.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])
            ->assertSet('consultationFieldsLocked', false)->assertSet('prescriptionLocked', false);

        $this->travel(25)->hours();
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])
            ->assertSet('consultationFieldsLocked', true)->assertSet('prescriptionLocked', true)
            ->call('switchTab', 'consultation')->assertSee('nobody can edit it now, the doctor who recorded it included')->assertSee('Add Clinical Addendum')
            ->call('switchTab', 'prescription')->assertSeeHtml('data-prescription-locked');

        // Saving a changed prescription anyway is refused; nothing reaches the pharmacy.
        $page->set('productsList.0', ['product_id' => 999, 'name' => 'Added late', 'quantity' => 1, 'price' => 10, 'total' => 10])->call('savePrescription');
        $this->assertSame(0, \App\Models\Cart::where('consultation_id', $visit->id)->count());
        $this->assertSame($doctor->id, (int) $visit->fresh()->user_id);
    }

    public function test_a_used_request_opens_its_visit_for_editing_but_does_not_start_another(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();

        // Reopened: the saved visit is open for editing, not blocked.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->assertSet('isEditMode', true)->assertSet('newVisitBlock', null);

        // "New visit" on the same request is not allowed.
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('startNewConsultation')
            ->call('switchTab', 'consultation')->assertSee('Today\'s visit is already recorded');
        $this->fillAndSave($page);
        $this->assertSame(1, Consultations::count());
    }
}
