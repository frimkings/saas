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

    public function test_after_24_hours_nobody_edits_the_consultation_not_even_its_doctor(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();

        // Within 24 hours its own doctor may still edit.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->assertSet('consultationFieldsLocked', false);

        $this->travel(25)->hours();
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])
            ->assertSet('consultationFieldsLocked', true)
            ->call('switchTab', 'consultation')->assertSee('nobody can edit it now, the doctor who recorded it included')->assertSee('Add Clinical Addendum');
    }

    private function drug(string $name): \App\Models\Product
    {
        return \App\Models\Product::create(['user_id' => auth()->id(), 'name' => $name,
            'category_id' => \App\Models\Category::firstOrCreate(['name' => 'Drugs'], ['type' => 'drug', 'user_id' => auth()->id()])->id,
            'batch_number' => 'B-'.uniqid(), 'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYear()->toDateString(),
            'quantity' => 20, 'cost_price' => 10, 'selling_price' => 30]);
    }

    public function test_any_doctor_adds_to_a_prescription_at_any_time_but_only_the_adder_removes_a_line(): void
    {
        $this->ownerOn('clinic-pro');
        $first = $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();
        $visit = Consultations::sole();
        $drops = $this->drug('Timolol drops');
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->call('selectProduct', $drops->id)->set('productsList.0.frequency', 'Twice Daily')->set('productsList.0.duration_value', 7)
            ->call('savePrescription')->assertHasNoErrors();
        $this->assertSame(1, \App\Models\Cart::where('consultation_id', $visit->id)->count());

        // Two days later another doctor adds a drug: allowed, even though the consultation itself is locked.
        $this->travel(2)->days();
        $second = $this->signIn($this->staff('Doctor'));
        $tears = $this->drug('Artificial tears');
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->assertSee("Another doctor's", false)
            ->call('selectProduct', $tears->id)->set('productsList.1.frequency', 'Four Times Daily')->set('productsList.1.duration_value', 14)
            ->call('savePrescription')->assertHasNoErrors();
        $this->assertSame(2, \App\Models\Cart::where('consultation_id', $visit->id)->count());

        // They cannot remove the first doctor's line, by the button or by clearing and saving.
        $page->call('removeProduct', 0)->call('clearPrescription')->call('savePrescription');
        $this->assertTrue(\App\Models\Cart::where('consultation_id', $visit->id)->where('product_id', $drops->id)->exists());
        $this->assertFalse(\App\Models\Cart::where('consultation_id', $visit->id)->where('product_id', $tears->id)->exists(), 'their own line is removed');

        // The first doctor still removes their own line.
        $this->signIn($first);
        $mine = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription');
        $index = collect($mine->get('productsList'))->search(fn ($item) => (int) $item['product_id'] === $drops->id);
        $vitamins = $this->drug('Vitamin A');
        $mine->call('removeProduct', $index)->call('selectProduct', $vitamins->id)
            ->set('productsList.0.frequency', 'Once Daily')->set('productsList.0.duration_value', 30)->call('savePrescription')->assertHasNoErrors();
        $this->assertSame([$vitamins->id], \App\Models\Cart::where('consultation_id', $visit->id)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_lines_the_desk_added_are_open_to_the_doctor_and_the_desk_cannot_add_drugs(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();
        $visit = Consultations::sole();
        $drops = $this->drug('Optilex');
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->call('selectProduct', $drops->id)->set('productsList.0.frequency', 'Three Times Daily')->set('productsList.0.duration_value', 14)
            ->call('savePrescription')->assertHasNoErrors();

        // At the till the desk loads the prescription: another copy of the drug is refused.
        $this->signIn($this->staff('Secretary'));
        $till = Livewire::test(\App\Livewire\POSComponent::class)->call('selectPatient', $this->patient->id)->call('addToCart', $drops->id);
        $till->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'comes from the doctor'));
        $this->assertSame(1, \App\Models\Cart::where('consultation_id', $visit->id)->count());

        // A line the desk did put on the visit (an older till, or a frame) is the doctor's to remove.
        $deskLine = \App\Models\Cart::create(['patient_id' => $this->patient->id, 'dispensed_by' => auth()->id(), 'consultation_id' => $visit->id,
            'product_id' => $drops->id, 'quantity' => 3, 'price' => 30, 'total' => 90, 'status' => 'pending']);
        $this->assertFalse(collect(Livewire::test(\App\Livewire\POSComponent::class)->call('selectPatient', $this->patient->id)->get('cart'))
            ->firstWhere('cart_id', $deskLine->id)['from_prescription'], 'the desk can take its own line off at the till');

        $this->signIn($doctor);
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->assertDontSee("Another doctor's", false);
        $index = collect($page->get('productsList'))->search(fn ($item) => (int) ($item['cart_id'] ?? 0) === $deskLine->id);
        $page->call('removeProduct', $index)->call('savePrescription')->assertHasNoErrors();
        $this->assertSame(1, \App\Models\Cart::where('consultation_id', $visit->id)->count());
        $this->assertNull(\App\Models\Cart::find($deskLine->id));
    }

    public function test_a_used_request_opens_its_visit_for_editing_but_does_not_start_another(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors();

        // Reopened: the saved visit is open for editing, not blocked.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->assertSet('isEditMode', true)->assertSet('newVisitBlock', null);

        // "New visit" on the same request is not allowed: Consultation reopens the saved visit instead.
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('startNewConsultation')
            ->call('switchTab', 'consultation')->assertSet('isEditMode', true)->assertDontSee('Today\'s visit is already recorded')
            ->assertSet('canStartNewVisit', false)->assertDontSee("Today's service request");
        $page->call('createConsultation');
        $this->assertSame(1, Consultations::count());
    }

    public function test_going_back_to_consultation_after_saving_reopens_that_visit(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $page = $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors()
            ->assertSet('activeTab', 'refraction')->assertSet('isEditMode', false);
        $visit = Consultations::sole();

        // Refraction (some refraction typed, not saved) -> Clinical Documents -> back to Consultation.
        $page->set('state.subjective_od_sphere', '-1.25')
            ->call('switchTab', 'bills')->call('switchTab', 'consultation')
            ->assertSet('isEditMode', true)->assertSet('consultationID', $visit->id)
            ->assertSet('state.chiefComplaint', 'Red eye')->assertSet('state.subjective_od_sphere', '-1.25')
            ->assertDontSeeHtml('data-new-visit-block')->assertSee('Visit · Today')->assertSee('Editing');
    }

    public function test_switch_visit_changes_the_visit_and_keeps_the_tab(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $this->travel(-20)->days();
        $old = $this->request(today()->toDateString());
        $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $old]))->assertHasNoErrors();
        $this->travelBack();
        $earlier = Consultations::sole();
        $today = $this->request(today()->toDateString());

        // Today's request is unused: the header offers a new visit and lists the earlier one.
        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today])->call('switchTab', 'refraction')
            ->assertSee('New consultation')->assertSee("Today's service request", false)->assertSee($earlier->created_at->format('j M Y'));

        $page->call('switchVisit', $earlier->id)->assertSet('activeTab', 'refraction')->assertSet('consultationID', $earlier->id)
            ->assertSet('isEditMode', true)->assertSee('Read only · addenda only');

        // Back to a new visit for today's request.
        $page->call('startNewConsultation')->assertSet('activeTab', 'consultation')->assertSet('consultationID', null)->assertSee('Save Consultation');
    }

    public function test_copy_last_visit_fills_empty_findings_but_never_va_or_iop(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        $glaucoma = Diagnosis::firstOrCreate(['name' => 'Glaucoma suspect']);
        $this->travel(-30)->days();
        $old = $this->request(today()->toDateString());
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $old])->call('switchTab', 'consultation')
            ->set('state.chiefComplaint', 'Review')->set('state.lidsOD', 'Blepharitis')->set('state.corneaOS', 'Arcus')
            ->set('state.cdrOD', '0.6')->set('state.IOPOD', '24')->set('state.vaOD6m', '6/9')
            ->call('addDiagnosis', $glaucoma->id, $glaucoma->name)->call('createConsultation')->assertHasNoErrors();
        $this->travelBack();
        $today = $this->request(today()->toDateString());

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today])->call('switchTab', 'consultation')
            ->assertSeeHtml('data-tour="cx-copy-last"')->assertSeeHtml('data-last-diagnoses')->assertSee('Glaucoma suspect')
            // "Add these" must be valid JavaScript: the names once escaped, never &amp;quot; (13 Dec 2026 bug).
            ->assertSeeHtml('.forEach(d => add(d.id, d.name))')->assertDontSeeHtml('add('.$glaucoma->id.', &amp;quot;')
            ->set('state.corneaOS', 'Clear')
            ->call('copyPreviousExamination')
            ->assertSet('state.lidsOD', 'Blepharitis')->assertSet('state.cdrOD', '0.6')
            ->assertSet('state.corneaOS', 'Clear');
        // Measured again at every visit.
        $this->assertEmpty($page->get('state.IOPOD'));
        $this->assertEmpty($page->get('state.vaOD6m'));

        // A first visit has nothing to copy: no button.
        $this->patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Kofi Mensah', 'contact' => '0244111333', 'gender' => 'Male']);
        $first = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $this->patient->id, 'clearance_date' => today()->toDateString(), 'payment_status' => 'Paid', 'doctor_status' => false]);
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $first])->call('switchTab', 'consultation')
            ->assertDontSeeHtml('data-tour="cx-copy-last"')->assertDontSeeHtml('data-last-diagnoses');
    }

    public function test_editing_an_older_visit_copies_from_the_visit_before_it(): void
    {
        $this->ownerOn('clinic-pro');
        $this->signIn($this->staff('Doctor'));
        foreach ([60 => 'Pinguecula', 30 => 'Pterygium'] as $days => $finding) {
            $this->travel(-$days)->days();
            $c = $this->request(today()->toDateString());
            $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $c])->set('state.conjunctivaOD', $finding))->assertHasNoErrors();
            $this->travelBack();
        }
        [$oldest, $middle] = Consultations::orderBy('created_at')->get()->all();

        $page = Livewire::test(PatientRecordsComponent::class, ['clearance' => $this->request(today()->toDateString())])
            ->call('editConsultation', $middle->id);
        $this->assertSame($oldest->id, $page->instance()->previousVisit->id);
    }

    public function test_the_visit_flows_consultation_refraction_management_with_the_plan_and_a_note(): void
    {
        $this->ownerOn('clinic-pro');
        $doctor = $this->signIn($this->staff('Doctor'));
        $today = $this->request(today()->toDateString());
        $page = $this->fillAndSave(Livewire::test(PatientRecordsComponent::class, ['clearance' => $today]))->assertHasNoErrors()
            ->assertSet('activeTab', 'refraction');
        $visit = Consultations::sole();

        // The plan lives on Management now, not on the Consultation tab.
        $page->call('switchTab', 'consultation')->assertDontSee('Next Routine Eye Exam')->assertDontSee('Diagnosis & Plan')
            ->assertSee('Previous Visits')->assertSeeHtml('<span>1</span> Complaints');
        $page->call('switchTab', 'prescription')->assertSee('Management')->assertSee('Next Routine Eye Exam')
            ->assertSeeHtml('data-tour="mg-note"')->assertSeeHtml('data-tour="mg-finish"');

        $page->set('managementNote', '  Advised lubricants, review in 3 months  ')->call('saveManagementNote')->assertHasNoErrors();
        $this->assertSame('Advised lubricants, review in 3 months', $visit->fresh()->management_note);
        $this->assertDatabaseHas('audit_trails', ['event' => 'consultation.management_note', 'patient_id' => $visit->patient_id]);

        // Reopened, the note is there; it prints on the visit card.
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->assertSet('managementNote', 'Advised lubricants, review in 3 months');
        $card = view('pdf.clinical.visit-card', ['consultation' => $visit->fresh()->load(['refraction', 'diagnoses', 'cartItems.product', 'addenda.user', 'user'])])->render();
        $this->assertStringContainsString('Advised lubricants, review in 3 months', $card);

        // After 24 hours it is locked, like the consultation.
        $this->travel(25)->hours();
        Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->assertSee('the original note cannot be overwritten')
            ->set('managementNote', 'Changed later')->call('saveManagementNote');
        $this->assertSame('Advised lubricants, review in 3 months', $visit->fresh()->management_note);

        // Then later advice is a signed, dated addendum: kept apart from the clinical addenda, printed under Management.
        $locked = Livewire::test(PatientRecordsComponent::class, ['clearance' => $today->fresh()])->call('switchTab', 'prescription')
            ->assertSee('Add addendum')
            ->call('addManagementAddendum')->assertHasErrors('managementAddendum')
            ->set('managementAddendum', 'Patient phoned: drops changed to twice a day')->call('addManagementAddendum')->assertHasNoErrors()
            ->assertSee('Patient phoned: drops changed to twice a day')->assertSet('managementAddendum', '');
        // A second one the same day by the same person reads as one entry with both lines.
        $locked->set('managementAddendum', 'Review moved to 6 weeks')->call('addManagementAddendum')->assertHasNoErrors();
        $groups = $locked->instance()->groupedManagementAddenda;
        $this->assertCount(1, $groups);
        $this->assertSame(['Patient phoned: drops changed to twice a day', 'Review moved to 6 weeks'], $groups[0]['addenda']->pluck('note')->all());
        $this->assertDatabaseHas('consultation_notes', ['consultation_id' => $visit->id, 'note_type' => 'management_addendum', 'user_id' => $doctor->id]);
        $visit = $visit->fresh()->load(['refraction', 'diagnoses', 'cartItems.product', 'addenda.user', 'user']);
        $this->assertCount(0, $visit->addendaOf(\App\Models\ConsultationNote::CLINICAL));
        $card = view('pdf.clinical.visit-card', ['consultation' => $visit])->render();
        $this->assertStringContainsString('Patient phoned: drops changed to twice a day', $card);
        $this->assertStringNotContainsString('Clinical notes', $card);
    }
}
