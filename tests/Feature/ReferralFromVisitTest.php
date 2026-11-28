<?php

namespace Tests\Feature;

use App\Livewire\Doctor\ReferralComponent;
use App\Models\{Cart, CashierPatientClearance, Category, Consultations, Diagnosis, OutsidePrescription, Patient, Product, Referral, ReferralDestination, Refractions, Vital};
use App\Support\Clinical\ReferralPrefill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** A referral is written from the visit: the record fills the letter, the doctor adds where to, how urgent and why. */
class ReferralFromVisitTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function visit(): Consultations
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Mensah', 'contact' => '0244000222', 'gender' => 'Male', 'dob' => '1960-03-01']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_date' => today(), 'payment_status' => 'Paid']);
        $visit = Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_id' => $clearance->id,
            'chiefComplaint' => 'Gradual blurring of vision', 'others' => 'Diabetic for 10 years',
            'vaOD6m' => '6/18', 'vaODph' => '6/9', 'vaOS6m' => '6/9',
            'lidsOD' => 'Normal', 'lidsOS' => 'Normal', 'corneaOD' => 'Clear', 'corneaOS' => 'Clear', 'lensOD' => 'Nuclear cataract 2+', 'lensOS' => 'Clear',
            'fundusOD' => 'Dot haemorrhages', 'fundusOS' => 'Healthy', 'cdrOD' => '0.6', 'cdrOS' => '0.4', 'IOPOD' => '24', 'IOPOS' => '16', 'notes' => 'Review in 2 weeks']);
        Refractions::create(['consultation_id' => $visit->id, 'user_id' => auth()->id(), 'refractionOD' => '', 'refractionOS' => '', 'refractionOD_distance_va' => '', 'refractionOS_distance_va' => '',
            'subjective_od_sphere' => -2.0, 'subjective_od_cylinder' => -0.5, 'subjective_od_axis' => 180, 'subjective_od_add' => 1.5, 'subjective_od_bcva' => '6/9', 'subjective_os_sphere' => -1.25]);
        $visit->diagnoses()->attach(Diagnosis::create(['name' => 'Cataract'])->id);
        $visit->diagnoses()->attach(Diagnosis::create(['name' => 'Diabetic retinopathy'])->id);
        Vital::create(['patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'recorded_by' => auth()->id(), 'bp_systolic' => 150, 'bp_diastolic' => 95,
            'blood_sugar' => 11.2, 'blood_sugar_type' => 'random', 'blood_sugar_unit' => 'mmol/L', 'recorded_at' => now()]);
        $drops = Product::create(['user_id' => auth()->id(), 'name' => 'Timolol 0.5% drops', 'category_id' => Category::firstOrCreate(['name' => 'Drugs'], ['type' => 'drug', 'user_id' => auth()->id()])->id,
            'batch_number' => 'TIM-1', 'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 5, 'cost_price' => 20, 'selling_price' => 40]);
        Cart::create(['patient_id' => $patient->id, 'dispensed_by' => auth()->id(), 'consultation_id' => $visit->id, 'product_id' => $drops->id, 'quantity' => 1, 'price' => 40, 'total' => 40,
            'eye' => 'OD (Right Eye)', 'frequency' => 'Twice Daily', 'duration_value' => 1, 'duration_unit' => 'months', 'status' => 'pending', 'is_dispensed' => false]);
        OutsidePrescription::create(['patient_id' => $patient->id, 'consultation_id' => $visit->id, 'name' => 'Vitamin A capsules', 'frequency' => 'Once Daily', 'duration_value' => 30, 'duration_unit' => 'days']);

        return $visit;
    }

    public function test_the_visit_fills_every_clinical_field_and_says_what_was_not_recorded(): void
    {
        $this->ownerOn('clinic-pro');
        $data = ReferralPrefill::from($this->visit());

        $this->assertSame('Gradual blurring of vision', $data['complaint']);
        $this->assertStringContainsString('Diabetic for 10 years', $data['history']);
        $this->assertStringContainsString('BP 150/95 mmHg', $data['history']);
        $this->assertStringContainsString('Blood sugar 11.2 mmol/L (random)', $data['history']);
        $this->assertSame('6/18 unaided, 6/9 pinhole; best corrected 6/9', $data['va_od']);
        $this->assertSame('6/9 unaided', $data['va_os']);
        $this->assertSame('OD -2.00 / -0.50 x 180 add +1.50; OS -1.25', $data['refraction']);
        $this->assertSame('OD 24 / OS 16 mmHg', $data['iop']);
        $this->assertStringContainsString('Lens: OD Nuclear cataract 2+; OS Clear', $data['anterior_segment']);
        $this->assertStringContainsString('Normal: Lids, Cornea.', $data['anterior_segment']);
        $this->assertStringContainsString('Fundus: OD Dot haemorrhages; OS Healthy', $data['posterior_segment']);
        $this->assertStringContainsString('C/D ratio: OD 0.6; OS 0.4', $data['posterior_segment']);
        $this->assertSame(['Cataract', 'Diabetic retinopathy'], $data['diagnoses']);
        $this->assertStringContainsString('Timolol 0.5% drops', $data['management']);
        $this->assertStringContainsString('Vitamin A capsules', $data['management']);
        $this->assertStringContainsString('(to buy at a pharmacy)', $data['management']);
        $this->assertStringContainsString('Review in 2 weeks', $data['management']);

        $bare = Consultations::create(['user_id' => auth()->id(), 'patient_id' => Patient::first()->id, 'clearance_id' => CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => Patient::first()->id,
            'clearance_date' => today()->subWeek(), 'payment_status' => 'Paid'])->id, 'chiefComplaint' => 'Itchy eyes']);
        $empty = ReferralPrefill::from($bare);
        $this->assertSame([ReferralPrefill::NOT_RECORDED, ReferralPrefill::NOT_RECORDED, ReferralPrefill::NOT_RECORDED],
            [$empty['iop'], $empty['refraction'], $empty['posterior_segment']]);
    }

    public function test_refer_from_the_consultation_opens_a_filled_letter_that_keeps_its_own_copy(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();

        // The consultation's Refer button leads here.
        Livewire::test(\App\Livewire\Doctor\PatientRecordsComponent::class, ['clearance' => $visit->clearance])
            ->assertSee(route('doctor.referrals', ['consultation' => $visit->id]), false);

        $page = Livewire::withQueryParams(['consultation' => $visit->id])->test(ReferralComponent::class)
            ->assertSet('showModal', true)->assertSet('consultationId', $visit->id)->assertSet('patientName', 'Kofi Mensah')
            ->assertSet('iop', 'OD 24 / OS 16 mmHg')->assertSet('selectedDiagnoses', ['Cataract', 'Diabetic retinopathy'])
            ->assertSee('Written from the visit')->assertSee('Fill from this visit');

        // The doctor adds only where to, how urgent and why.
        $page->call('save')->assertHasErrors('referralTo');
        $page->set('referralTo', 'KATH Eye Centre')->set('urgency', 'urgent')->set('reasonForReferral', 'Cataract surgery and diabetic eye review')
            ->set('iop', 'OD 24 / OS 16 mmHg (Goldmann)')->call('save')->assertHasNoErrors();

        $letter = Referral::sole();
        $this->assertSame([$visit->id, 'urgent', 'KATH Eye Centre'], [(int) $letter->consultation_id, $letter->urgency, $letter->referral_to]);
        $this->assertStringContainsString('Diabetic for 10 years', $letter->history);
        $this->assertSame('OD 24 / OS 16 mmHg (Goldmann)', $letter->iop, 'the doctor\'s edit is kept');

        // A later change to the visit does not change the letter already written.
        $visit->update(['IOPOD' => '30']);
        $this->assertSame('OD 24 / OS 16 mmHg (Goldmann)', $letter->fresh()->iop);

        // The destination is remembered for next time, and the letter prints its urgency and history.
        $this->assertSame(['KATH Eye Centre'], ReferralDestination::suggestions());
        $this->get(route('doctor.referral.pdf', $letter))->assertOk()->assertSee('Urgent (within a week)')->assertSee('Diabetic for 10 years');
    }

    public function test_choosing_a_patient_fills_from_their_latest_visit_unless_findings_were_typed(): void
    {
        $this->ownerOn('clinic-pro');
        $visit = $this->visit();

        Livewire::test(ReferralComponent::class)->call('openCreate', 'referral')->call('selectPatient', $visit->patient_id)
            ->assertSet('consultationId', $visit->id)->assertSet('complaint', 'Gradual blurring of vision');

        Livewire::test(ReferralComponent::class)->call('openCreate', 'referral')->set('complaint', 'Typed by the doctor')
            ->call('selectPatient', $visit->patient_id)->assertSet('complaint', 'Typed by the doctor')
            ->call('fillFromVisit')->assertSet('complaint', 'Gradual blurring of vision');
    }
}
