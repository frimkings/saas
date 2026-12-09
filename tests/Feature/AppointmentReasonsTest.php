<?php

namespace Tests\Feature;

use App\Livewire\Doctor\PatientRecordsComponent;
use App\Livewire\Secretary\AppointmentsComponent;
use App\Models\{AppointmentReason, CashierPatientClearance, Patient};
use App\Support\Appointments\AppointmentReasons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** Appointment reasons per clinic (10 Dec 2026): defaults on first use, add and rename from the picker. */
class AppointmentReasonsTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function doctorPage()
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Ama Mensah', 'contact' => '0244111555', 'gender' => 'Female']);
        $visit = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id,
            'clearance_date' => today()->toDateString(), 'payment_status' => 'Paid', 'doctor_status' => false]);

        return Livewire::test(PatientRecordsComponent::class, ['clearance' => $visit])->call('switchTab', 'prescription');
    }

    public function test_defaults_on_first_use_with_other_last(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $page = $this->doctorPage()->assertSeeHtml('data-reason-picker');
        $reasons = $page->get('appointmentReasons');
        $this->assertSame('Comprehensive Eye Exam', $reasons[0]);
        $this->assertSame('Other', end($reasons));
        $this->assertSame(count(AppointmentReasons::DEFAULTS), AppointmentReason::count());
    }

    public function test_doctor_adds_a_reason_and_it_is_chosen_and_shared(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $page = $this->doctorPage();

        $page->call('addAppointmentReason', 'Ptosis review', 'appointmentTitle')->assertReturned(true)
            ->assertSet('appointmentTitle', 'Ptosis review');
        $this->assertContains('Ptosis review', $page->get('appointmentReasons'));
        $this->assertSame('Other', last($page->get('appointmentReasons')));
        $this->assertDatabaseHas('audit_trails', ['event' => 'appointments.reason_added']);

        // Same name in another letter case: picks the existing one, no duplicate.
        $page->call('addAppointmentReason', 'ptosis REVIEW', 'appointmentTitle')->assertReturned(true)->assertSet('appointmentTitle', 'Ptosis review');
        $this->assertSame(1, AppointmentReason::where('name', 'Ptosis review')->count());

        // Too short or "Other": refused.
        $page->call('addAppointmentReason', 'ab', 'appointmentTitle')->assertReturned(false);
        $page->call('addAppointmentReason', 'other', 'appointmentTitle')->assertReturned(false);

        // Only the reason fields may be filled.
        $page->call('addAppointmentReason', 'Something new', 'consultationID')->assertStatus(422);

        // The front desk sees it too.
        $this->signIn($this->staff('Secretary'));
        Livewire::test(AppointmentsComponent::class)->assertSet('appointmentReasons', fn ($r) => in_array('Ptosis review', $r, true) && $r[0] === 'Walk-in Visit');
    }

    public function test_rename_fixes_the_list_and_the_current_choice_not_booked_appointments(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $page = $this->doctorPage()->set('appointmentTitle', 'To submit Report');

        $page->call('renameAppointmentReason', 'To submit Report', 'Report submission', 'appointmentTitle')->assertReturned(true)
            ->assertSet('appointmentTitle', 'Report submission');
        $this->assertContains('Report submission', $page->get('appointmentReasons'));
        $this->assertNotContains('To submit Report', $page->get('appointmentReasons'));

        // Clash with another reason, or renaming the fixed "Other": refused.
        $page->call('renameAppointmentReason', 'Report submission', 'glaucoma review', 'appointmentTitle')->assertReturned(false);
        $page->call('renameAppointmentReason', 'Other', 'Anything else', 'appointmentTitle')->assertReturned(false);
    }
}
