<?php

namespace Tests\Feature;

use App\Livewire\Cashier\CashierPatientClearanceComponent;
use App\Livewire\Doctor\DoctorDashboardComponent;
use App\Livewire\Doctor\PatientAwaitingComponent;
use App\Livewire\Doctor\PatientRecordsComponent;
use App\Livewire\Secretary\PatientsComponent;
use App\Models\{AuditTrail, CashierPatientClearance, Consultations, Insurer, OutsidePrescription, Patient, Refractions, RxSlipPrint, Setting};
use App\Support\Access\RoleMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** Front desk prints the spectacle and drug slips; doctors see whether a patient is insured. */
class RxSlipPrintTest extends TestCase
{
    use ClinicOnPlan, RefreshDatabase;

    private function visit(): Consultations
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Mensah', 'contact' => '0240000001', 'dob' => '1980-02-01', 'gender' => 'Male']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'payment_status' => 'Paid', 'doctor_status' => false, 'clearance_date' => now()->toDateString()]);

        return Consultations::create(['patient_id' => $patient->id, 'user_id' => auth()->id(), 'clearance_id' => $clearance->id, 'chiefComplaint' => 'SecretComplaint']);
    }

    private function refraction(Consultations $visit): Refractions
    {
        return Refractions::create(['user_id' => auth()->id(), 'consultation_id' => $visit->id, 'refractionOD' => '', 'refractionOS' => '', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'subjective_od_sphere' => 1, 'subjective_os_sphere' => 1.25, 'pd' => 64, 'lensType' => 'SV']);
    }

    private function drug(Consultations $visit): OutsidePrescription
    {
        return OutsidePrescription::create(['patient_id' => $visit->patient_id, 'consultation_id' => $visit->id, 'name' => 'Maxidex', 'prescribed_by' => auth()->id()]);
    }

    public function test_only_the_front_desk_roles_get_the_slips_and_not_the_clinical_printouts(): void
    {
        $this->assertTrue(RoleMap::grants(['Secretary'], 'rx.print'));
        $this->assertTrue(RoleMap::grants(['Manager'], 'rx.print'));
        $this->assertFalse(RoleMap::grants(['Cashier'], 'rx.print'));
        $this->assertFalse(RoleMap::grants(['Secretary'], 'clinical.print'));

        $this->ownerOn('clinic-pro');
        $visit = $this->visit();
        $this->refraction($visit);
        $this->drug($visit);

        $this->signIn($this->staff('Secretary'));
        $this->get(route('frontdesk.rx.spectacle', $visit))->assertOk()->assertSee('Spectacle Prescription')->assertSee('window.print()', false);
        $this->get(route('frontdesk.rx.drug', $visit))->assertOk()->assertSee('Medicines to buy at a pharmacy')->assertSee('thermal', false);
        $this->get(route('refraction.print', $visit))->assertForbidden();

        $this->signIn($this->staff('Cashier'));
        $this->get(route('frontdesk.rx.spectacle', $visit))->assertForbidden();
        $this->get(route('frontdesk.rx.drug', $visit))->assertForbidden();
    }

    public function test_a_visit_of_another_clinic_is_not_found(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();
        $this->refraction($visit);
        $this->ownerOn('clinic-standard');

        $this->get(route('frontdesk.rx.spectacle', $visit->id))->assertNotFound();
        $this->assertSame(0, \DB::table('rx_slip_prints')->count());
    }

    public function test_each_print_is_recorded_and_the_same_prescription_again_is_a_copy(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();
        $this->get(route('frontdesk.rx.spectacle', $visit))->assertNotFound();
        $this->get(route('frontdesk.rx.drug', $visit))->assertNotFound();
        $refraction = $this->refraction($visit);
        $prints = app(\App\Services\Clinical\RxSlipPrints::class);
        $print = fn () => $prints->record($visit, RxSlipPrint::SPECTACLE, collect([$refraction->fresh()]));

        $this->assertFalse($print(), 'the first is the original');
        $this->assertFalse($print(), 'a refresh is still the same print');
        $this->assertSame(1, RxSlipPrint::count());

        $this->travel(10)->minutes();
        $this->assertTrue($print());
        $this->assertTrue($print(), 'and a refresh of the copy is still a copy');
        $this->assertSame(2, RxSlipPrint::count());
        $this->assertSame(2, AuditTrail::where('event', 'rx.printed')->where('patient_id', $visit->patient_id)->count());

        $this->travel(10)->minutes();
        $refraction->update(['subjective_od_sphere' => 1.5]);
        $this->assertFalse($print(), 'a corrected prescription is an original');

        $html = fn (bool $copy) => view('pdf.refraction-slip', ['consultation' => $visit, 'refraction' => $refraction, 'patient' => $visit->patient, 'isCopy' => $copy,
            'settings' => Setting::getSettings(), 'paper' => 'a5'])->render();
        $this->assertStringContainsString('COPY', $html(true));
        $this->assertStringNotContainsString('COPY', $html(false));
    }

    public function test_the_buttons_follow_what_the_doctor_saved(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();
        $this->signIn($this->staff('Secretary'));
        $spectacle = route('frontdesk.rx.spectacle', $visit);
        $drug = route('frontdesk.rx.drug', $visit);
        $cleared = fn () => Livewire::test(CashierPatientClearanceComponent::class)->call('switchTab', 'cleared');

        $cleared()->assertSee('Print Rx')->assertDontSee($spectacle)->assertDontSee($drug);
        Livewire::test(PatientsComponent::class)->call('openRxPrints', $visit->patient_id)->assertSee('No prescription to print yet');

        $this->refraction($visit);
        $cleared()->assertSee($spectacle)->assertDontSee($drug);
        $this->drug($visit);
        $cleared()->assertSee($spectacle)->assertSee($drug);

        Livewire::test(PatientsComponent::class)->call('openRxPrints', $visit->patient_id)
            ->assertSee($spectacle)->assertSee($drug)->assertDontSee('SecretComplaint')
            ->call('closeRxPrints')->assertDontSee($spectacle);
    }

    public function test_the_doctor_sees_whether_the_patient_is_insured(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();
        $patient = $visit->patient;
        $this->signIn($this->staff('Doctor'));
        $badge = fn () => view('components.insurance-badge', ['patient' => $patient->fresh(), 'attributes' => new \Illuminate\View\ComponentAttributeBag])->render();

        $this->assertStringContainsString('Cash', $badge());
        $insurer = Insurer::create(['name' => 'Acacia Health', 'scheme_type' => 'Private', 'active' => true]);
        $patient->update(['insurer_id' => $insurer->id, 'insurance_member_id' => 'MEM-778']);
        foreach ([PatientAwaitingComponent::class, DoctorDashboardComponent::class] as $screen) {
            Livewire::test($screen)->assertSee('Insured · Acacia Health')->assertDontSee('MEM-778');
        }
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit->clearance])->assertSee('Insured · Acacia Health');

        $insurer->update(['active' => false]);
        $this->assertStringContainsString('Insurance inactive', $badge());
        $insurer->delete();
        $this->assertStringContainsString('Insurance inactive', $badge());
    }

    public function test_a_plan_without_insurance_shows_no_badge(): void
    {
        $plan = collect(\App\Support\Pricing\ClinicalSuitePlans::plans())->search(fn ($plan) => ! in_array('insurance', \App\Support\Pricing\ClinicalSuitePlans::features($plan), true));
        $this->ownerOn($plan);
        $visit = $this->visit();

        $html = view('components.insurance-badge', ['patient' => $visit->patient, 'attributes' => new \Illuminate\View\ComponentAttributeBag])->render();
        $this->assertSame('', trim($html));
    }
}
