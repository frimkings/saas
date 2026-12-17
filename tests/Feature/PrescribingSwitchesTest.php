<?php

namespace Tests\Feature;

use App\Livewire\Admin\PrescribingSettingsComponent;
use App\Livewire\Doctor\PatientRecordsComponent;
use App\Livewire\POSComponent;
use App\Models\{Cart, CashierPatientClearance, Category, Consultations, Patient, Product, Refractions, Setting, User};
use App\Support\Clinical\PrescribingRules;
use App\Support\Guides\TourCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * Settings → Prescribing (9 Dec 2026): owners may hide prices from doctors, and let the front desk
 * choose and price the lens after the doctor names only the lens type (e.g. "Bifocal").
 */
class PrescribingSwitchesTest extends TestCase
{
    use GivesClinicsAccess, \Tests\Concerns\ClinicOnPlan, DatabaseTransactions;

    private function switches(bool $doctorsSeePrices, bool $deskPricesLenses): void
    {
        Setting::getSettings()->update(['doctors_see_prices' => $doctorsSeePrices, 'desk_prices_lenses' => $deskPricesLenses]);
    }

    public function test_the_switches_keep_todays_behaviour_by_default(): void
    {
        $this->startOfflineTrial();
        $this->actingAs(User::factory()->create());

        $this->assertTrue(PrescribingRules::doctorsSeePrices());
        $this->assertFalse(PrescribingRules::deskPricesLenses());
    }

    public function test_owner_saves_the_prescribing_switches(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $owner = User::factory()->create();
        $owner->assignRole('Super Admin');
        $this->actingAs($owner);

        Livewire::test(PrescribingSettingsComponent::class)
            ->assertSee('Doctors see prices')
            ->set('doctors_see_prices', false)->set('desk_prices_lenses', true)
            ->call('save')->assertDispatched('notify');

        $this->assertFalse(PrescribingRules::doctorsSeePrices());
        $this->assertTrue(PrescribingRules::deskPricesLenses());
    }

    public function test_a_doctor_cannot_change_the_switches(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        $doctor = User::factory()->create();
        $doctor->assignRole('Doctor');
        $this->actingAs($doctor);

        Livewire::test(PrescribingSettingsComponent::class)->assertForbidden();
    }

    public function test_doctor_picks_no_priced_lens_while_the_desk_prices_lenses(): void
    {
        $this->startOfflineTrial();
        $doctor = User::factory()->create();
        $this->actingAs($doctor);
        $lenses = Category::factory()->create(['user_id' => $doctor->id, 'name' => 'Lenses']);
        $bifocal = Product::factory()->create(['user_id' => $doctor->id, 'category_id' => $lenses->id, 'name' => 'BIFOCAL KRYPTOK', 'selling_price' => 400, 'quantity' => 5]);
        $this->switches(true, true);

        $component = new PatientRecordsComponent;
        $component->selectLensProduct($bifocal->id);

        $this->assertSame([], $component->productsList);
        $this->assertNull($component->refractionLensProductId);
    }

    public function test_desk_picks_one_lens_for_the_doctors_bifocal_prescription(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        $cashier = User::factory()->create();
        $cashier->assignRole('Cashier');
        $doctor = User::factory()->create(['name' => 'Dr Lens']);
        $doctor->assignRole('Doctor');
        $this->actingAs($cashier);
        $this->switches(false, true);

        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'name' => 'Ama Bifocal']);
        $clearance = CashierPatientClearance::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Near blur']);
        Refractions::create(['user_id' => $doctor->id, 'refractionOD' => '-1.00', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6', 'consultation_id' => $consultation->id, 'dispensing_required' => true,
            'dispensing_authorized_by' => $doctor->id, 'dispensing_authorized_at' => now(), 'pd' => '64', 'lensType' => 'Bifocal']);
        $lenses = Category::create(['user_id' => $cashier->id, 'name' => 'Lenses '.uniqid(), 'type' => 'lens']);
        $single = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'SV CLEAR', 'quantity' => 10, 'selling_price' => 200]);
        $bifocal = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'BIFOCAL FLAT TOP', 'quantity' => 10, 'selling_price' => 450]);

        $till = Livewire::test(POSComponent::class)
            ->assertSee('Ama Bifocal')->assertSee('Lens to price: Bifocal')
            ->call('loadCartFromList', $patient->id, $consultation->id)
            ->assertSet('prescriptionConsultationId', $consultation->id)
            ->assertSeeHtml('data-tour="pos-desk-lens"')->assertSee('BIFOCAL FLAT TOP')->assertSee('matches Bifocal');

        // Lenses matching the doctor's type come first.
        $options = $till->viewData('deskLensOptions');
        $this->assertSame($bifocal->id, $options[0]['id']);

        // The ordinary product picker still refuses lenses for a patient.
        $till->call('addToCart', $single->id);
        $this->assertSame(0, Cart::where('patient_id', $patient->id)->count());

        $till->call('addDeskLens', $bifocal->id)->assertDontSeeHtml('data-tour="pos-desk-lens"');
        $this->assertEquals(450, $till->get('amountDue'));
        $line = Cart::where('patient_id', $patient->id)->sole();
        $this->assertSame($bifocal->id, (int) $line->product_id);
        $this->assertSame($consultation->id, (int) $line->consultation_id);

        // One lens per prescription.
        $till->call('addDeskLens', $single->id);
        $this->assertSame(1, Cart::where('patient_id', $patient->id)->count());

        // Swapping before payment: remove it and the picker comes back.
        $key = array_key_first($till->get('cart'));
        $till->call('removeFromCart', $key)->assertSeeHtml('data-tour="pos-desk-lens"');
        $this->assertSame(0, Cart::where('patient_id', $patient->id)->count());
    }

    public function test_the_lens_line_shows_the_doctors_request_and_is_changed_not_counted(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        $cashier = User::factory()->create(['name' => 'Desk Cashier']);
        $cashier->assignRole('Cashier');
        $doctor = User::factory()->create(['name' => 'Dr Bifocal']);
        $doctor->assignRole('Doctor');
        $this->actingAs($cashier);
        $this->switches(false, true);
        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'name' => 'Efua Lensline']);
        $clearance = CashierPatientClearance::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Near blur']);
        Refractions::create(['user_id' => $doctor->id, 'consultation_id' => $consultation->id, 'refractionOD' => '+1.00', 'refractionOS' => '+1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'dispensing_required' => true, 'dispensing_authorized_by' => $doctor->id, 'dispensing_authorized_at' => now(), 'pd' => '63', 'lensType' => 'Bifocal']);
        $lenses = Category::create(['user_id' => $cashier->id, 'name' => 'Lenses '.uniqid(), 'type' => 'lens']);
        $bifocal = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'BIFOCAL FLAT TOP', 'quantity' => 10, 'selling_price' => 450]);
        $progressive = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'PROGRESSIVE BLUE AR', 'quantity' => 10, 'selling_price' => 1380]);

        $till = Livewire::test(POSComponent::class)->call('loadCartFromList', $patient->id, $consultation->id)
            ->call('addDeskLens', $progressive->id)
            ->assertSee('Rx lens')->assertSee('Doctor asked for')->assertSee('P.D. 63')->assertSee('1 pair')->assertSee('Change lens')
            ->assertSee('This is a Progressive lens; the doctor asked for Bifocal');

        // One pair: the quantity can't be raised.
        $key = array_key_first($till->get('cart'));
        $till->call('updateQuantity', $key, 2);
        $this->assertSame(1, (int) $till->get('cart')[$key]['quantity']);

        // The queue names the doctor, not the cashier, and says the lens is chosen.
        Livewire::test(POSComponent::class)->assertSee('Lens chosen')->assertSee('From Dr Bifocal')->assertDontSee('From Desk Cashier');

        // Change lens: the list opens again; the new pick replaces the old line at its own price.
        $till->call('startChangeDeskLens', $key)->assertSeeHtml('data-tour="pos-desk-lens"')->assertSee('Change the lens')
            ->call('addDeskLens', $bifocal->id)
            ->assertSet('changingDeskLens', null)->assertDontSee('the doctor asked for Bifocal. Check');
        $this->assertEquals(450, $till->get('amountDue'));
        $this->assertSame($bifocal->id, (int) Cart::where('patient_id', $patient->id)->sole()->product_id);

        // Keep current lens closes the list without changing anything.
        $key = array_key_first($till->get('cart'));
        $till->call('startChangeDeskLens', $key)->call('cancelChangeDeskLens')->assertDontSeeHtml('data-tour="pos-desk-lens"');
        $this->assertEquals(450, $till->get('amountDue'));
    }

    public function test_the_desk_adds_drugs_and_lenses_only_when_the_owner_allows_it(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $cashier = User::factory()->create();
        $cashier->assignRole('Cashier');
        $doctor = User::factory()->create();
        $doctor->assignRole('Doctor');
        $owner = User::factory()->create();
        $owner->assignRole('Super Admin');
        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'name' => 'Kwame Deskadd']);
        $clearance = CashierPatientClearance::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Red eye']);
        $drugs = Category::create(['user_id' => $cashier->id, 'name' => 'Drugs '.uniqid(), 'type' => 'drug']);
        $lenses = Category::create(['user_id' => $cashier->id, 'name' => 'Lenses '.uniqid(), 'type' => 'lens']);
        $prescribed = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $drugs->id, 'name' => 'Doctor Drops', 'quantity' => 20, 'selling_price' => 40]);
        $extra = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $drugs->id, 'name' => 'Desk Lubricant', 'quantity' => 20, 'selling_price' => 25]);
        $lens = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'SV CLEAR', 'quantity' => 20, 'selling_price' => 200]);
        Cart::create(['patient_id' => $patient->id, 'dispensed_by' => $doctor->id, 'consultation_id' => $consultation->id, 'product_id' => $prescribed->id,
            'quantity' => 1, 'price' => 40, 'total' => 40, 'frequency' => 'Three Times Daily', 'eye' => 'OU', 'status' => 'pending', 'purchased' => false]);

        // Off (as before): the desk can't add a drug or lens for a patient.
        $this->actingAs($cashier);
        Livewire::test(POSComponent::class)->call('loadCartFromList', $patient->id, $consultation->id)
            ->assertDontSee('Any item can be added here')
            ->call('addToCart', $extra->id)->call('addToCart', $lens->id);
        $this->assertSame(1, Cart::where('patient_id', $patient->id)->count());

        // The owner turns it on.
        $this->actingAs($owner);
        Livewire::test(PrescribingSettingsComponent::class)->assertSee('Front desk may add drugs and lenses at the till')
            ->set('desk_adds_rx_items', true)->call('save');
        $this->assertTrue(PrescribingRules::deskAddsRxItems());

        $this->actingAs($cashier);
        $till = Livewire::test(POSComponent::class)->call('loadCartFromList', $patient->id, $consultation->id)
            ->assertSee('Any item can be added here')
            ->call('addToCart', $extra->id)->call('addToCart', $lens->id)
            ->call('addToCart', $prescribed->id);
        $this->assertEquals(265, $till->get('amountDue'), 'Doctor Drops 40 + Desk Lubricant 25 + lens 200; the doctor\'s drops are not doubled.');
        $this->assertSame(1, Cart::where('patient_id', $patient->id)->where('product_id', $prescribed->id)->count());
        $added = Cart::where('patient_id', $patient->id)->where('dispensed_by', $cashier->id)->pluck('product_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$extra->id, $lens->id])->sort()->values()->all(), $added);
        $this->assertSame((int) $consultation->id, (int) Cart::where('patient_id', $patient->id)->where('product_id', $extra->id)->value('consultation_id'));
    }

    public function test_lens_families_are_told_apart(): void
    {
        $this->assertSame('bifocal', PrescribingRules::lensFamily('Bifocal Photo AR'));
        $this->assertSame('progressive', PrescribingRules::lensFamily('Freeform Progressive Antireflective'));
        $this->assertSame('single', PrescribingRules::lensFamily('SV Blue Block'));
        $this->assertNull(PrescribingRules::lensFamily('Blue Cut AR'));
        $this->assertTrue(PrescribingRules::lensFamilyDiffers('Bifocal', 'Progressive Blue Cut/AR Photochromic'));
        $this->assertFalse(PrescribingRules::lensFamilyDiffers('Bifocal', 'Invisible Bifocal Antireflective Photochromic'));
        $this->assertFalse(PrescribingRules::lensFamilyDiffers('Bifocal', 'Blue Cut AR'), 'A lens whose name gives no type is not flagged.');
    }

    public function test_only_prescriptions_saved_after_the_switch_was_turned_on_wait_for_a_lens(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $owner = User::factory()->create();
        $owner->assignRole('Super Admin');
        $this->actingAs($owner);
        $glasses = function (string $name, $authorizedAt) use ($owner) {
            $patient = Patient::factory()->create(['user_id' => $owner->id, 'name' => $name]);
            $clearance = CashierPatientClearance::create(['user_id' => $owner->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
            $consultation = Consultations::create(['user_id' => $owner->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blur']);
            Refractions::create(['user_id' => $owner->id, 'consultation_id' => $consultation->id, 'refractionOD' => '-1.00', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
                'dispensing_required' => true, 'dispensing_authorized_at' => $authorizedAt, 'pd' => '62', 'lensType' => 'Bifocal']);
        };
        $glasses('Yaw Before Switch', now()->subDays(2));

        Livewire::test(PrescribingSettingsComponent::class)->set('desk_prices_lenses', true)->call('save');
        $since = Setting::getSettings()->fresh()->desk_prices_lenses_since;
        $this->assertNotNull($since);
        $glasses('Abena After Switch', now()->addMinute());

        Livewire::test(POSComponent::class)->assertSee('Abena After Switch')->assertDontSee('Yaw Before Switch');

        // Saving again keeps the date; turning it off clears it.
        $this->travel(5)->minutes();
        Livewire::test(PrescribingSettingsComponent::class)->call('save');
        $this->assertEquals($since->toDateTimeString(), Setting::getSettings()->fresh()->desk_prices_lenses_since->toDateTimeString());
        Livewire::test(PrescribingSettingsComponent::class)->set('desk_prices_lenses', false)->call('save');
        $this->assertNull(Setting::getSettings()->fresh()->desk_prices_lenses_since);
    }

    public function test_nothing_waits_for_a_lens_with_the_switch_off(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        $cashier = User::factory()->create();
        $cashier->assignRole('Cashier');
        $this->actingAs($cashier);
        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'name' => 'Kojo NoSwitch']);
        $clearance = CashierPatientClearance::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blur']);
        Refractions::create(['user_id' => $cashier->id, 'refractionOD' => '-1.00', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6', 'consultation_id' => $consultation->id, 'dispensing_required' => true,
            'dispensing_authorized_at' => now(), 'pd' => '62', 'lensType' => 'Bifocal']);

        Livewire::test(POSComponent::class)->assertDontSee('Kojo NoSwitch')->assertDontSee('Lens to price');
    }

    public function test_doctor_prescribes_without_prices_when_the_owner_hides_them(): void
    {
        $this->ownerOn('clinic-starter');
        $this->signIn($this->staff('Doctor'));
        $drugs = Category::firstOrCreate(['name' => 'Drugs'], ['type' => 'drug', 'user_id' => auth()->id()]);
        $drops = Product::create(['user_id' => auth()->id(), 'name' => 'Pricey Drops', 'category_id' => $drugs->id, 'batch_number' => 'DRG-1234',
            'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYears(2)->toDateString(),
            'quantity' => 50, 'cost_price' => 20, 'selling_price' => 987.65]);
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Esi Price', 'contact' => '0244998870', 'gender' => 'Female']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Red eye']);

        $open = fn () => Livewire::test(PatientRecordsComponent::class, ['clearance' => $clearance])->call('switchTab', 'prescription')
            ->call('selectProduct', $drops->id);

        $open()->assertSee('Pricey Drops')->assertSee('987.65')->assertSee('New Prescription Total');

        $this->switches(false, false);
        $open()->assertSee('Pricey Drops')->assertDontSee('987.65')->assertDontSee('New Prescription Total')->assertSee('To pay at the front desk');
    }

    public function test_tours_mention_the_switches_only_when_on(): void
    {
        $this->startOfflineTrial();
        $this->actingAs(User::factory()->create());

        $titles = fn (string $page, array $c) => array_column(TourCatalog::tour($page, $c)['steps'], 'title');
        $this->assertContains('Lens to price', $titles('clinic.pos', ['deskLens' => true]));
        $this->assertNotContains('Lens to price', $titles('clinic.pos', []));
        $this->assertContains('No prices here', $titles('clinic.patient-history', ['hidePrices' => true]));
        $this->assertContains('Glasses: name the lens type', $titles('clinic.patient-history', ['deskLens' => true]));
        $this->assertNotContains('No prices here', $titles('clinic.patient-history', []));
    }

    /** A visit whose doctor put a lens on the bill (as Lens wanted does), waiting at the till. */
    private function doctorsLensVisit(Product $lens, User $doctor, User $cashier): array
    {
        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'name' => 'Ama Lenschange']);
        $clearance = CashierPatientClearance::create(['user_id' => $cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blur']);
        $refraction = Refractions::create(['user_id' => $doctor->id, 'consultation_id' => $consultation->id, 'refractionOD' => '-1.00', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'dispensing_required' => true, 'dispensing_authorized_by' => $doctor->id, 'dispensing_authorized_at' => now(), 'pd' => '62', 'lensType' => $lens->name]);
        Cart::create(['patient_id' => $patient->id, 'dispensed_by' => $doctor->id, 'consultation_id' => $consultation->id, 'product_id' => $lens->id,
            'quantity' => 1, 'price' => $lens->selling_price, 'total' => $lens->selling_price, 'status' => 'pending', 'is_dispensed' => false, 'purchased' => false]);

        return [$patient, $consultation, $refraction];
    }

    public function test_the_desk_changes_the_doctors_lens_only_when_the_owner_allows_it_and_says_why(): void
    {
        $this->startOfflineTrial();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        $cashier = User::factory()->create(['name' => 'Desk Cashier']);
        $cashier->assignRole('Cashier');
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        $doctor = User::factory()->create(['name' => 'Dr Clear']);
        $doctor->assignRole('Doctor');
        $this->actingAs($cashier);
        $lenses = Category::create(['user_id' => $cashier->id, 'name' => 'Lenses '.uniqid(), 'type' => 'lens']);
        $clear = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'SV CLEAR AR', 'quantity' => 10, 'selling_price' => 250]);
        $photo = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $lenses->id, 'name' => 'SV PHOTO GRAY', 'quantity' => 10, 'selling_price' => 480]);
        [$patient, $consultation, $refraction] = $this->doctorsLensVisit($clear, $doctor, $cashier);

        // Off (the default): the doctor's lens is fixed at the till.
        $this->assertFalse(PrescribingRules::deskChangesDoctorLens());
        $till = Livewire::test(POSComponent::class)->call('loadCartFromList', $patient->id, $consultation->id)
            ->assertSee('SV CLEAR AR')->assertDontSeeHtml('data-tour="pos-change-doctor-lens"');
        $key = array_key_first($till->get('cart'));
        $till->call('startChangeDeskLens', $key)->assertSet('changingDeskLens', null);

        // The owner allows it (Settings → Prescribing).
        $owner = User::factory()->create();
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $owner->assignRole('Super Admin');
        $this->actingAs($owner);
        Livewire::test(PrescribingSettingsComponent::class)->assertSee('Front desk may change the lens the doctor chose')
            ->set('desk_changes_doctor_lens', true)->call('save');
        $this->assertTrue(PrescribingRules::deskChangesDoctorLens());
        $this->actingAs($cashier);

        $till = Livewire::test(POSComponent::class)->call('loadCartFromList', $patient->id, $consultation->id)
            ->assertSeeHtml('data-tour="pos-change-doctor-lens"');
        $key = array_key_first($till->get('cart'));
        $till->call('startChangeDeskLens', $key)->assertSet('changingDeskLens', $key)->assertSeeHtml('id="pos-lens-change-reason"')
            ->call('addDeskLens', $photo->id)->assertHasErrors('lensChangeReason');
        $this->assertSame($clear->id, (int) Cart::where('patient_id', $patient->id)->sole()->product_id);

        $till->set('lensChangeReason', 'patient wanted Photo Gray')->call('addDeskLens', $photo->id)->assertHasNoErrors()->assertSet('changingDeskLens', null);
        $this->assertSame($photo->id, (int) Cart::where('patient_id', $patient->id)->sole()->product_id);
        $this->assertEquals(480, $till->get('amountDue'));
        $note = $refraction->fresh()->lens_change_note;
        $this->assertStringStartsWith('Doctor chose SV CLEAR AR; changed at the till to SV PHOTO GRAY by Desk Cashier', $note);
        $this->assertStringEndsWith(': patient wanted Photo Gray', $note);
        $this->assertTrue(\App\Models\AuditTrail::where('event', 'prescription.lens_changed_at_till')->exists());

        // Changed again: still the doctor's first choice in the note.
        $key = array_key_first($till->get('cart'));
        $till->call('startChangeDeskLens', $key)->set('lensChangeReason', 'price')->call('addDeskLens', $clear->id)->assertHasNoErrors();
        $this->assertStringStartsWith('Doctor chose SV CLEAR AR; changed at the till to SV CLEAR AR', $refraction->fresh()->lens_change_note);

        // While the front desk chooses lenses, this switch does nothing.
        Setting::getSettings()->update(['desk_prices_lenses' => true]);
        $this->assertFalse(PrescribingRules::deskChangesDoctorLens());
    }

    public function test_the_doctor_picks_one_lens_from_one_list_with_its_stock(): void
    {
        $this->startOfflineTrial();
        $doctor = User::factory()->create();
        $this->actingAs($doctor);
        $lenses = Category::factory()->create(['user_id' => $doctor->id, 'name' => 'Lenses']);
        $clear = Product::factory()->create(['user_id' => $doctor->id, 'category_id' => $lenses->id, 'name' => 'SINGLE VISION CLEAR AR', 'selling_price' => 250, 'quantity' => 5]);
        $out = Product::factory()->create(['user_id' => $doctor->id, 'category_id' => $lenses->id, 'name' => 'PROGRESSIVE PHOTO', 'selling_price' => 900, 'quantity' => 0]);
        $this->switches(true, false);

        $choices = app(\App\Services\Optical\InHouseLensService::class)->choices();
        $this->assertSame(['Single Vision', 'Progressive'], $choices->keys()->all());
        $this->assertSame('in_stock', $choices['Single Vision']->firstWhere('id', $clear->id)['stock']);
        $this->assertSame('out', $choices['Progressive']->firstWhere('id', $out->id)['stock']);

        $component = new PatientRecordsComponent;
        $component->chooseLensWanted('p'.$out->id);
        $this->assertNull($component->refractionLensProductId);

        $component->chooseLensWanted('p'.$clear->id);
        $this->assertSame($clear->id, (int) $component->refractionLensProductId);
        $this->assertSame('SINGLE VISION CLEAR AR', $component->state['lensType']);
        $this->assertSame([$clear->id], collect($component->productsList)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('Here: in stock', $component->lensWantedSummary());

        // A lens type only: the lens leaves the bill.
        $component->chooseLensWanted('tBifocal');
        $this->assertNull($component->refractionLensProductId);
        $this->assertSame('Bifocal', $component->state['lensType']);
        $this->assertSame([], collect($component->productsList)->pluck('product_id')->all());
    }

    public function test_lens_prices_for_doctors_are_two_separate_owner_switches(): void
    {
        $this->ownerOn('clinic-starter');
        $owner = auth()->user();
        $this->signIn($this->staff('Doctor'));
        Setting::getSettings()->update(['doctors_see_prices' => true]);

        // Off by default: doctors see drug prices but no lens prices.
        $this->assertTrue(PrescribingRules::showPricesToMe());
        $this->assertFalse(PrescribingRules::showInHouseLensPricesToMe());
        $this->assertFalse(PrescribingRules::showOpticalLensPricesToMe());
        $this->assertFalse(PrescribingRules::doctorsSeeLensStock());

        Setting::getSettings()->update(['doctors_see_inhouse_lens_prices' => true]);
        $this->assertTrue(PrescribingRules::showInHouseLensPricesToMe());
        $this->assertFalse(PrescribingRules::showOpticalLensPricesToMe());

        // "Doctors see prices" off hides every price from doctors.
        Setting::getSettings()->update(['doctors_see_prices' => false, 'doctors_see_optical_lens_prices' => true]);
        $this->assertFalse(PrescribingRules::showInHouseLensPricesToMe());
        $this->assertFalse(PrescribingRules::showOpticalLensPricesToMe());

        // The owner always sees them and saves the switches.
        $this->signIn($owner);
        $this->assertTrue(PrescribingRules::showInHouseLensPricesToMe());
        Livewire::test(PrescribingSettingsComponent::class)->assertSee('Doctors see lens availability')->assertSee('Doctors see in-house lens prices')
            ->assertSee('Doctors see Optical Suite lens prices')
            ->set('doctors_see_lens_stock', true)->set('doctors_see_inhouse_lens_prices', false)->call('save');
        $this->assertTrue(PrescribingRules::doctorsSeeLensStock());
        $this->assertFalse((bool) Setting::getSettings()->fresh()->doctors_see_inhouse_lens_prices);
    }
}
