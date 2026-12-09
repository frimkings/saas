<?php

namespace Tests\Feature;

use App\Livewire\Admin\PrescribingSettingsComponent;
use App\Livewire\Cashier\CashierPatientClearanceComponent;
use App\Livewire\Doctor\PatientRecordsComponent;
use App\Livewire\Patient\PatientAlertsComponent;
use App\Models\{AuditTrail, CashierPatientClearance, Category, Patient, PatientAlert, Product, Setting};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** Patient alerts (10 Dec 2026): owner switch, pop-up once per visit, header strip, drug check, front desk. */
class PatientAlertsTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private Patient $patient;

    private function patientWithVisit(): CashierPatientClearance
    {
        $this->patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Ama Mensah', 'contact' => '0244111333', 'gender' => 'Female']);

        return CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $this->patient->id,
            'clearance_date' => today()->toDateString(), 'payment_status' => 'Paid', 'doctor_status' => false]);
    }

    private function switchOn(bool $ack = true, bool $desk = false): void
    {
        Setting::getSettings()->update(['patient_alerts_enabled' => true, 'patient_alerts_require_ack' => $ack, 'patient_alerts_front_desk' => $desk]);
    }

    private function alert(string $type, string $title, string $level = 'critical'): PatientAlert
    {
        return PatientAlert::create(['patient_id' => $this->patient->id, 'type' => $type, 'level' => $level, 'title' => $title, 'created_by' => auth()->id()]);
    }

    private function drug(string $name): Product
    {
        $category = Category::firstOrCreate(['name' => 'Drugs'], ['type' => 'drug', 'user_id' => auth()->id()]);

        return Product::create(['user_id' => auth()->id(), 'name' => $name, 'category_id' => $category->id, 'batch_number' => 'DRG-'.random_int(1000, 9999),
            'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYears(2)->toDateString(),
            'quantity' => 20, 'cost_price' => 20, 'selling_price' => 45]);
    }

    public function test_owner_turns_the_switch_on_and_off_is_the_default(): void
    {
        $this->signIn($this->ownerOn('clinic-pro'));
        $this->assertFalse((bool) Setting::getSettings()->patient_alerts_enabled);

        Livewire::test(PrescribingSettingsComponent::class)->assertSee('Patient alerts pop-up')
            ->set('patient_alerts_enabled', true)->set('patient_alerts_front_desk', true)->call('save')->assertHasNoErrors();
        $settings = Setting::getSettings()->fresh();
        $this->assertTrue((bool) $settings->patient_alerts_enabled);
        $this->assertTrue((bool) $settings->patient_alerts_require_ack);
        $this->assertTrue((bool) $settings->patient_alerts_front_desk);
    }

    public function test_switch_off_shows_nothing(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $visit = $this->patientWithVisit();
        $this->alert(PatientAlert::ALLERGY, 'Penicillin');

        Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit])->assertDontSeeHtml('data-tour="px-alerts"');
    }

    public function test_popup_once_per_visit_needs_the_tick_and_comes_back_when_alerts_change(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $this->switchOn();
        $visit = $this->patientWithVisit();
        $this->alert(PatientAlert::ALLERGY, 'Penicillin');
        $this->alert(PatientAlert::CHRONIC, 'Diabetes type 2', 'info');

        Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit])
            ->assertSeeHtml('data-tour="px-alerts"')->assertSee('Allergy: Penicillin')->assertSee('Diabetes type 2');

        $popup = Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id])
            ->assertSet('showPopup', true)->assertSee('Read before you start')
            ->call('acknowledge')->assertHasErrors('readTick')->assertSet('showPopup', true)
            ->set('readTick', true)->call('acknowledge')->assertSet('showPopup', false);

        // Same visit, same doctor: no pop-up again.
        Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id])->assertSet('showPopup', false);

        // A new alert since: it pops up again.
        $this->travel(1)->minutes();
        $this->alert(PatientAlert::RESISTANCE, 'Chloramphenicol');
        Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id])->assertSet('showPopup', true)->assertSee('Chloramphenicol');
    }

    public function test_without_required_tick_continue_closes_it(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $this->switchOn(ack: false);
        $this->patientWithVisit();
        $this->alert(PatientAlert::ALLERGY, 'Sulfa drugs');

        Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id])
            ->assertDontSee("I've read these alerts")->call('acknowledge')->assertSet('showPopup', false);
    }

    public function test_doctor_adds_and_resolves_alerts_nothing_is_deleted(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $this->switchOn();
        $this->patientWithVisit();

        $page = Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id])
            ->call('openManage')->set('title', '')->call('addAlert')->assertHasErrors('title')
            ->set('type', 'chronic')->assertSet('level', 'info')
            ->set('type', 'allergy')->assertSet('level', 'critical')
            ->set('title', 'Penicillin')->set('details', 'Rash 2024')->call('addAlert')->assertHasNoErrors()
            ->assertSee('Allergy: Penicillin');
        $alert = PatientAlert::firstOrFail();
        $this->assertSame($doctor->id, $alert->created_by);
        $this->assertDatabaseHas('audit_trails', ['event' => 'patient.alert_added']);

        $page->call('startResolve', $alert->id)->call('resolveAlert')->assertHasErrors('resolveReason')
            ->set('resolveReason', 'Allergy test negative')->call('resolveAlert')->assertHasNoErrors();
        $alert->refresh();
        $this->assertNotNull($alert->resolved_at);
        $this->assertSame('Allergy test negative', $alert->resolve_reason);
        $this->assertSame(1, PatientAlert::count());
    }

    public function test_front_desk_adds_but_cannot_resolve_and_sees_alerts_when_switch_allows(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Secretary'));
        $this->switchOn(desk: true);
        $this->patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Boat', 'contact' => '0244111444', 'gender' => 'Male']);

        Livewire::test(CashierPatientClearanceComponent::class)->assertSee('Alerts')
            ->call('openAlerts', $this->patient->id)->assertSet('alertsPatientId', $this->patient->id);

        $desk = Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id, 'mode' => 'desk'])
            ->set('title', 'Penicillin')->call('addAlert')->assertHasNoErrors();
        $alert = PatientAlert::firstOrFail();
        $desk->assertDontSee('Resolve');
        $desk->call('startResolve', $alert->id)->assertForbidden();

        // Clearance dialog shows them as a banner.
        Livewire::test(PatientAlertsComponent::class, ['patientId' => $this->patient->id, 'mode' => 'banner'])
            ->assertSee('Patient alerts')->assertSee('Penicillin');
    }

    public function test_matching_drug_needs_a_reason_and_is_audited(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $this->switchOn();
        $visit = $this->patientWithVisit();
        $this->alert(PatientAlert::ALLERGY, 'Penicillin');
        $amox = $this->drug('Amoxicillin + penicillin 500mg');
        $tears = $this->drug('Artificial tears');

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit])->call('switchTab', 'prescription')
            ->call('selectProduct', $tears->id)->assertSet('alertWarning', null)
            ->call('selectProduct', $amox->id)->assertSee('matches')->assertSee('Allergy: Penicillin');
        $this->assertCount(1, $page->get('productsList'));

        $page->call('dismissAlertWarning')->assertSet('alertWarning', null);
        $this->assertCount(1, $page->get('productsList'));

        $page->call('selectProduct', $amox->id)->call('confirmAlertOverride')->assertHasErrors('alertOverrideReason')
            ->set('alertOverrideReason', 'Tolerated in 2025')->call('confirmAlertOverride')->assertHasNoErrors()
            ->assertSet('alertWarning', null);
        $this->assertCount(2, $page->get('productsList'));
        $this->assertSame(1, AuditTrail::where('event', 'patient.alert_overridden')->count());

        // Not in stock → buy outside: same check.
        $page->set('productSearch', 'Benzathine penicillin')->call('addOutsideDrug')->assertNotSet('alertWarning', null);
        $this->assertCount(0, $page->get('outsideDrugs'));
    }

    public function test_drug_match_words(): void
    {
        $alert = new PatientAlert(['title' => 'Sulfa drugs, eye drops']);
        $this->assertSame(['sulfa'], $alert->matchWords());
        $this->assertTrue($alert->matchesDrug('Sulfacetamide 10%'));
        $this->assertFalse($alert->matchesDrug('Tobradex eye drops'));
    }

    public function test_follow_up_reason_other_takes_the_typed_reason(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $visit = $this->patientWithVisit();

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit])->call('switchTab', 'prescription')
            ->set('appointmentTitle', 'Other')->assertSeeHtml('wire:model="appointmentOtherReason"')
            ->set('appointmentScheduledAt', now()->addWeek()->format('Y-m-d\TH:i'))->set('appointmentReminderChannel', 'none')
            ->call('bookAppointmentFromConsultation')->assertHasErrors('appointmentOtherReason');
        $this->assertSame(0, \App\Models\Appointments::count());

        $page->set('appointmentOtherReason', 'Ptosis review')->call('bookAppointmentFromConsultation')->assertHasNoErrors();
        $appointment = \App\Models\Appointments::firstOrFail();
        $this->assertSame('Ptosis review', $appointment->title);

        // Editing it shows Other with the typed reason again.
        $page->call('editAppointment', $appointment->id)->assertSet('appointmentTitle', 'Other')->assertSet('appointmentOtherReason', 'Ptosis review');
    }
}
