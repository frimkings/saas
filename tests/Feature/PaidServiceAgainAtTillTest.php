<?php

namespace Tests\Feature;

use App\Livewire\POSComponent;
use App\Models\{AuditTrail, Cart, CashierPatientClearance, Category, Consultations, Patient, PaymentTransaction, Product, SaleItem, Sales, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * 11 Dec 2026: a patient paid Basic Consultation at registration and was charged it again at the till
 * with their drops. The till now asks (it does not block) when a service on the bill was already paid
 * at registration, whether the desk or the doctor put it there.
 */
class PaidServiceAgainAtTillTest extends TestCase
{
    use GivesClinicsAccess, DatabaseTransactions;

    private User $cashier;
    private Patient $patient;
    private Consultations $consultation;
    private Product $consultationFee;
    private Product $drops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startOfflineTrial();
        Role::findOrCreate('Cashier', 'web');
        $this->cashier = User::factory()->create();
        $this->cashier->assignRole('Cashier');
        $this->actingAs($this->cashier);

        $services = Category::factory()->create(['user_id' => $this->cashier->id, 'name' => 'Services '.uniqid()]);
        $this->consultationFee = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $services->id,
            'name' => 'Basic Consultation', 'selling_price' => 100, 'cost_price' => 0, 'quantity' => 1000]);
        $drugs = Category::factory()->create(['user_id' => $this->cashier->id, 'name' => 'Drops '.uniqid()]);
        $this->drops = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $drugs->id, 'name' => 'Carboxy Methyl Drops', 'selling_price' => 65, 'cost_price' => 20, 'quantity' => 10]);

        // Registration: Basic Consultation paid, as CashierPatientClearanceComponent records it.
        $this->patient = Patient::factory()->create(['user_id' => $this->cashier->id]);
        $sale = Sales::create(['business_line' => 'clinic', 'user_id' => $this->cashier->id, 'patient_id' => $this->patient->id,
            'transaction_id' => 'REG-'.uniqid(), 'total_amount' => 100, 'amount_paid' => 100, 'payment_status' => 'paid',
            'bill_status' => 'open', 'expires_at' => now()->endOfDay()]);
        SaleItem::create(['sale_id' => $sale->id, 'product_id' => $this->consultationFee->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 1,
            'selling_price' => 100, 'subtotal' => 100, 'notes' => CashierPatientClearance::SERVICE_LINE]);
        PaymentTransaction::create(['sale_id' => $sale->id, 'amount' => 100, 'payment_method' => 'cash', 'collected_by' => $this->cashier->id]);
        $clearance = CashierPatientClearance::create(['patient_id' => $this->patient->id, 'user_id' => $this->cashier->id, 'service_id' => $this->consultationFee->id,
            'sale_id' => $sale->id, 'payment_status' => 'Paid', 'clearance_date' => today()]);
        $this->consultation = Consultations::create(['patient_id' => $this->patient->id, 'user_id' => $this->cashier->id,
            'clearance_id' => $clearance->id, 'chiefComplaint' => 'Dry eyes']);
    }

    private function doctorLine(Product $product, float $price): Cart
    {
        Role::findOrCreate('Doctor', 'web');
        $doctor = User::factory()->create();
        $doctor->assignRole('Doctor');

        return Cart::create(['patient_id' => $this->patient->id, 'dispensed_by' => $doctor->id, 'consultation_id' => $this->consultation->id,
            'product_id' => $product->id, 'quantity' => 1, 'price' => $price, 'total' => $price, 'status' => 'pending', 'purchased' => false]);
    }

    private function till()
    {
        return Livewire::test(POSComponent::class)->call('loadCartFromList', $this->patient->id, $this->consultation->id);
    }

    public function test_the_desk_adding_a_paid_service_is_asked_before_the_bill_is_taken(): void
    {
        $this->doctorLine($this->drops, 65);
        $component = $this->till()->call('addToCart', $this->consultationFee->id)
            ->assertDispatched('notify', fn ($name, $p) => str_contains($p['message'] ?? '', 'already paid at registration'))
            ->assertSee('Already paid at registration today');
        $this->assertSame([(string) $this->consultationFee->id], array_map('strval', array_keys($component->instance()->repeatServices())));

        // Not taken until the desk answers.
        $component->set('payments', [['method' => 'cash', 'amount' => 165]])->call('checkout')
            ->assertDispatched('notify', fn ($name, $p) => str_contains($p['message'] ?? '', 'Charge again'));
        $this->assertSame(1, Sales::where('patient_id', $this->patient->id)->count());

        // Remove: only the drops are sold, on the visit bill.
        $component->call('leaveOffPaidService', (string) $this->consultationFee->id)
            ->set('payments', [['method' => 'cash', 'amount' => 65]])->call('checkout')->assertHasNoErrors();
        $this->assertSame(1, SaleItem::whereHas('sale', fn ($q) => $q->where('patient_id', $this->patient->id))->where('product_id', $this->consultationFee->id)->count(),
            'Basic Consultation is billed once.');
        $this->assertSame(1, SaleItem::whereHas('sale', fn ($q) => $q->where('patient_id', $this->patient->id))->where('product_id', $this->drops->id)->count());
    }

    public function test_charge_again_is_allowed_and_recorded(): void
    {
        $component = $this->till()->call('addToCart', $this->consultationFee->id)
            ->call('confirmChargeAgain', (string) $this->consultationFee->id)
            ->assertDontSee('Already paid at registration today');
        $this->assertSame([], $component->instance()->repeatServices());
        $this->assertTrue(AuditTrail::where('event', 'pos.paid_service_charged_again')->exists());

        $component->set('payments', [['method' => 'cash', 'amount' => 100]])->call('checkout')->assertHasNoErrors();
        $this->assertSame(2, SaleItem::whereHas('sale', fn ($q) => $q->where('patient_id', $this->patient->id))->where('product_id', $this->consultationFee->id)->count());
    }

    public function test_the_doctors_line_for_a_paid_service_can_be_left_off(): void
    {
        $doctorsFee = $this->doctorLine($this->consultationFee, 100);
        $this->doctorLine($this->drops, 65);

        $component = $this->till()
            ->assertSee('and the doctor added it again')->assertSee('Leave off (already paid)');
        $cartKey = 'cart_'.$doctorsFee->id;
        $this->assertArrayHasKey($cartKey, $component->instance()->repeatServices());

        // The desk can't remove a doctor's line, but can leave a paid one off.
        $component->call('leaveOffPaidService', $cartKey)
            ->set('payments', [['method' => 'cash', 'amount' => 65]])->call('checkout')->assertHasNoErrors();

        $doctorsFee->refresh();
        $this->assertTrue((bool) $doctorsFee->purchased, 'The doctor\'s line no longer waits at the till.');
        $this->assertSame('completed', $doctorsFee->status);
        $this->assertNull($doctorsFee->deleted_at, 'The prescription line is kept.');
        $this->assertTrue(AuditTrail::where('event', 'pos.paid_service_left_off')->exists());
        $this->assertSame(1, SaleItem::whereHas('sale', fn ($q) => $q->where('patient_id', $this->patient->id))->where('product_id', $this->consultationFee->id)->count());
    }

    public function test_a_service_not_paid_at_registration_is_not_questioned(): void
    {
        $other = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $this->consultationFee->category_id, 'name' => 'Fundus Photo', 'selling_price' => 150, 'quantity' => 100]);
        $component = $this->till()->call('addToCart', $other->id)->assertDontSee('Already paid at registration today');
        $this->assertSame([], $component->instance()->repeatServices());
    }
}
