<?php

namespace Tests\Feature;

use App\Livewire\POSComponent;
use App\Models\{AuditTrail, Cart, Category, Consultations, CashierPatientClearance, Patient, Product, User};
use App\Services\OwnerSummaryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Till waiting list (2026-12-16): today's patients only, other days by search, and "Didn't buy". */
class PosTodayQueueTest extends TestCase
{
    use DatabaseTransactions;

    private User $cashier;
    private User $doctor;
    private Product $drops;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Doctor', 'guard_name' => 'web']);
        $this->cashier = User::factory()->create(['name' => 'Queue Cashier']);
        $this->cashier->assignRole('Cashier');
        $this->doctor = User::factory()->create(['name' => 'Dr Todayqueue']);
        $this->doctor->assignRole('Doctor');
        $this->actingAs($this->cashier);
        $drugs = Category::create(['user_id' => $this->cashier->id, 'name' => 'Drugs '.uniqid(), 'type' => 'drug']);
        $this->drops = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $drugs->id, 'name' => 'Today Drops', 'quantity' => 50, 'selling_price' => 40]);
    }

    /** A patient with a doctor's unpaid bill of GHS 40 sent $daysAgo days ago. */
    private function waiting(string $name, int $daysAgo = 0): array
    {
        $patient = Patient::factory()->create(['user_id' => $this->cashier->id, 'name' => $name]);
        $clearance = CashierPatientClearance::create(['user_id' => $this->cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->subDays($daysAgo)->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => $this->doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Check']);
        $cart = Cart::create(['patient_id' => $patient->id, 'dispensed_by' => $this->doctor->id, 'consultation_id' => $consultation->id, 'product_id' => $this->drops->id,
            'quantity' => 1, 'price' => 40, 'total' => 40, 'frequency' => 'Twice Daily', 'status' => 'pending', 'purchased' => false]);
        if ($daysAgo > 0) {
            DB::table('carts')->where('id', $cart->id)->update(['created_at' => now()->subDays($daysAgo)]);
        }

        return [$patient, $consultation, $cart];
    }

    public function test_the_list_shows_today_and_other_days_only_by_search(): void
    {
        [$today] = $this->waiting('Tqtoday Mensah');
        [$old, $oldVisit] = $this->waiting('Tqolder Boateng', 9);

        $till = Livewire::test(POSComponent::class)
            ->assertSee('Tqtoday Mensah')->assertDontSee('Tqolder Boateng')
            ->assertSeeHtml('data-tour="pos-queue-search"')
            ->set('queueSearch', 't') // one letter is not a search
            ->assertDontSee('Tqolder Boateng')
            ->set('queueSearch', 'tqolder')
            ->assertSee('Tqolder Boateng')->assertSee('Other days · 1')
            ->assertSee(now()->subDays(9)->format(now()->subDays(9)->isCurrentYear() ? 'j M' : 'j M Y'))
            ->assertSee('Tqtoday Mensah'); // today's list stays under the results

        // Searching by patient number works too, and the bill opens as usual.
        $till->set('queueSearch', (string) $old->pxnumber)->assertSee('Tqolder Boateng')
            ->call('loadCartFromList', $old->id, $oldVisit->id);
        $this->assertCount(1, $till->get('cart'));
        $this->assertEquals(40, $till->get('amountDue'));
    }

    public function test_didnt_buy_closes_the_bill_with_reason_and_undo_puts_it_back(): void
    {
        [$patient, $visit, $cart] = $this->waiting('Tqclose Owusu');

        $till = Livewire::test(POSComponent::class)->assertSee('Tqclose Owusu')
            ->assertSeeHtml("aria-label=\"Didn't buy: Tqclose Owusu\"")
            ->call('markNotBought', $patient->id, $visit->id, '<b>Bought elsewhere</b>')
            ->assertDontSee('Tqclose Owusu</span>', false)
            ->assertSeeHtml("Tqclose Owusu: didn't buy.");

        $cart->refresh();
        $this->assertSame(Cart::STATUS_NOT_BOUGHT, $cart->status);
        $this->assertSame('Bought elsewhere', $cart->not_bought_reason);
        $this->assertSame($this->cashier->id, (int) $cart->not_bought_by);
        $this->assertNotNull($cart->not_bought_at);
        $this->assertFalse((bool) $cart->purchased);
        // The doctor's line is kept, not deleted.
        $this->assertDatabaseHas('carts', ['id' => $cart->id]);
        $this->assertTrue(AuditTrail::where('event', 'pos.not_bought')->where('patient_id', $patient->id)->exists());

        $till->call('undoNotBought')->assertSee('Tqclose Owusu');
        $cart->refresh();
        $this->assertSame('pending', $cart->status);
        $this->assertNull($cart->not_bought_at);
        $this->assertNull($cart->not_bought_reason);
    }

    public function test_a_closed_bill_is_found_by_search_and_opening_it_brings_it_back(): void
    {
        [$patient, $visit, $cart] = $this->waiting('Tqback Serwaa', 3);
        $cart->update(['status' => Cart::STATUS_NOT_BOUGHT, 'not_bought_at' => now()->subDays(3), 'not_bought_by' => $this->cashier->id]);

        $till = Livewire::test(POSComponent::class)->assertDontSee('Tqback Serwaa')
            ->set('queueSearch', 'tqback')
            ->assertSee('Tqback Serwaa')->assertSeeHtml("Didn't buy · open to bring back")
            ->assertDontSeeHtml("aria-label=\"Didn't buy: Tqback Serwaa\"")
            ->call('loadCartFromList', $patient->id, $visit->id);

        $this->assertCount(1, $till->get('cart'));
        $cart->refresh();
        $this->assertSame('pending', $cart->status);
        $this->assertNull($cart->not_bought_by);
    }

    public function test_closing_an_older_visit_leaves_todays_bill_and_a_closed_bill_does_not_load_unasked(): void
    {
        [$patient, $oldVisit, $oldCart] = $this->waiting('Tqtwo Adjei', 5);
        $clearance = CashierPatientClearance::create(['user_id' => $this->cashier->id, 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $todayVisit = Consultations::create(['user_id' => $this->doctor->id, 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Review']);
        $todayCart = Cart::create(['patient_id' => $patient->id, 'dispensed_by' => $this->doctor->id, 'consultation_id' => $todayVisit->id, 'product_id' => $this->drops->id,
            'quantity' => 2, 'price' => 40, 'total' => 80, 'status' => 'pending', 'purchased' => false]);

        Livewire::test(POSComponent::class)->call('markNotBought', $patient->id, $oldVisit->id);

        $this->assertSame(Cart::STATUS_NOT_BOUGHT, $oldCart->fresh()->status);
        $this->assertSame('pending', $todayCart->fresh()->status);

        // Today's row closes today's bill only.
        Livewire::test(POSComponent::class)->call('markNotBought', $patient->id, $todayVisit->id);
        $this->assertSame(Cart::STATUS_NOT_BOUGHT, $todayCart->fresh()->status);
    }

    public function test_undo_only_reopens_lines_this_person_closed(): void
    {
        [$patient, $visit, $cart] = $this->waiting('Tqforge Asante');
        $other = User::factory()->create();
        $cart->update(['status' => Cart::STATUS_NOT_BOUGHT, 'not_bought_at' => now(), 'not_bought_by' => $other->id]);

        Livewire::test(POSComponent::class)->set('lastNotBought', ['ids' => [$cart->id], 'name' => 'x'])->call('undoNotBought');

        $this->assertSame(Cart::STATUS_NOT_BOUGHT, $cart->fresh()->status);
    }

    public function test_doctor_cannot_close_a_bill_at_the_till(): void
    {
        [$patient, $visit, $cart] = $this->waiting('Tqdoctor Quaye');
        $this->actingAs($this->doctor);

        Livewire::test(POSComponent::class)->call('markNotBought', $patient->id, $visit->id);

        $this->assertSame('pending', $cart->fresh()->status);
    }

    public function test_owner_summary_counts_didnt_buy(): void
    {
        [$a, $visitA, $cartA] = $this->waiting('Tqsum One');
        [$b, $visitB, $cartB] = $this->waiting('Tqsum Two');
        Livewire::test(POSComponent::class)->call('markNotBought', $a->id, $visitA->id)->call('markNotBought', $b->id, $visitB->id, 'Too expensive');

        $figures = (new \ReflectionMethod(OwnerSummaryService::class, 'figures'))
            ->invoke(app(OwnerSummaryService::class), now()->startOfDay(), now()->startOfDay(), true, false, false);

        $this->assertGreaterThanOrEqual(2, $figures['notBoughtPatients']);
        $this->assertGreaterThanOrEqual(80, $figures['notBought']);
    }
}
