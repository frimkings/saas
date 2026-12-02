<?php

namespace Tests\Feature;

use App\Livewire\Cashier\CashierPatientClearanceComponent;
use App\Livewire\Doctor\PatientAwaitingComponent;
use App\Models\{CashierPatientClearance, Category, ClearanceRevokeLog, Consultations, InsuranceClaim, Insurer, InsurerCoverageRule, Patient, PaymentTransaction, Product, RefundLog, Sales};
use App\Services\ClearanceRevoker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** Several services in one clearance: one payment, one bill, one line each. */
class ClearanceServicesTest extends TestCase
{
    use ClinicOnPlan, RefreshDatabase;

    private Patient $patient;
    private Product $consult;
    private Product $field;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownerOn('clinic-pro');
        $this->patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Esi Ansah', 'contact' => '0240000009', 'dob' => '1980-02-01', 'gender' => 'Female']);
        $category = Category::create(['user_id' => auth()->id(), 'name' => 'Services', 'type' => 'service']);
        $service = fn (string $name, float $price, float $cost) => Product::factory()->create(['user_id' => auth()->id(), 'category_id' => $category->id, 'name' => $name, 'selling_price' => $price, 'cost_price' => $cost, 'quantity' => 0, 'made_to_order' => true]);
        $this->consult = $service('Consultation', 150, 20);
        $this->field = $service('Visual field', 200, 30);
    }

    private function clear(string $services, array $payments, array $insurance = [])
    {
        return Livewire::test(CashierPatientClearanceComponent::class)->call('openClearanceModal', $this->patient->id)
            ->call('createClearance', $services, json_encode($payments), json_encode((object) $insurance));
    }

    private function both(): string
    {
        // The consultation second on purpose: it is still the main service.
        return $this->field->id.','.$this->consult->id;
    }

    private function insure(): Insurer
    {
        $insurer = Insurer::create(['name' => 'Acacia Health', 'scheme_type' => 'Private', 'active' => true]);
        $this->patient->update(['insurer_id' => $insurer->id]);
        InsurerCoverageRule::create(['insurer_id' => $insurer->id, 'product_id' => $this->consult->id, 'coverage_type' => 'percent', 'coverage_value' => 80]);

        return $insurer;
    }

    public function test_two_services_are_one_bill_with_a_line_each(): void
    {
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 350]])->assertHasNoErrors()
            ->assertDispatched('show-clearance-receipt-modal', fn ($event, $params) => array_column($params['services'], 'name') === ['Consultation', 'Visual field'] && $params['amount'] === '350.00');

        $clearance = CashierPatientClearance::firstOrFail();
        $this->assertSame($this->consult->id, (int) $clearance->service_id, 'the consultation is the main service');
        $this->assertSame('Consultation, Visual field', $clearance->serviceNames());

        $sale = Sales::sole();
        $this->assertEquals([350, 350, 300], [(float) $sale->total_amount, (float) $sale->amount_paid, (float) $sale->profit]);
        $this->assertEqualsCanonicalizing([150.0, 200.0], $sale->items->map(fn ($item) => (float) $item->subtotal)->all());
        $this->assertSame(1, PaymentTransaction::count());

        Livewire::test(PatientAwaitingComponent::class)->assertSee('Consultation')->assertSee('Visual field');
        Livewire::test(CashierPatientClearanceComponent::class)->call('switchTab', 'cleared')->assertSee('Visual field');
        $this->get(route('cashier.clearance-receipt', $clearance->id))->assertOk()->assertSee('Consultation')->assertSee('Visual field');
        $this->get(route('cashier.receipt.show', $sale->id))->assertOk()->assertSee('Consultation')->assertSee('Visual field');
    }

    public function test_wrong_totals_repeats_and_products_that_are_not_services_are_refused(): void
    {
        $drug = Product::factory()->create(['user_id' => auth()->id(), 'category_id' => Category::create(['user_id' => auth()->id(), 'name' => 'Drops', 'type' => 'drug'])->id, 'quantity' => 5]);

        $this->clear($this->both(), [['method' => 'cash', 'amount' => 150]])->assertHasErrors('selectedServiceId');
        $this->clear($this->consult->id.','.$this->consult->id, [['method' => 'cash', 'amount' => 300]])->assertHasErrors('selectedServiceId');
        $this->clear($this->consult->id.','.$drug->id, [['method' => 'cash', 'amount' => 150]])->assertHasErrors('selectedServiceId');
        $this->clear($this->consult->id.',unpaid', [['method' => 'cash', 'amount' => 150]])->assertHasErrors('selectedServiceId');
        $this->assertSame([0, 0], [CashierPatientClearance::count(), Sales::count()]);
    }

    public function test_the_insurers_share_is_worked_out_for_each_service(): void
    {
        $this->insure();
        // 80% of the consultation, nothing of the visual field.
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 230]])->assertHasNoErrors();

        $sale = Sales::sole();
        $this->assertEquals([350, 120, 230], [(float) $sale->total_amount, (float) $sale->insurer_amount, (float) $sale->amount_paid]);
        $this->assertEquals(120, (float) $sale->items->firstWhere('product_id', $this->consult->id)->insurer_amount);
        $this->assertEquals(0, (float) $sale->items->firstWhere('product_id', $this->field->id)->insurer_amount);
        $this->assertEquals(120, (float) InsuranceClaim::sole()->claim_amount);
    }

    public function test_changing_one_services_share_needs_a_reason_and_stays_within_its_price(): void
    {
        $this->insure();
        $amounts = [$this->field->id => '50', $this->consult->id => null];

        $this->clear($this->both(), [['method' => 'cash', 'amount' => 180]], ['bill' => true, 'amounts' => $amounts, 'reason' => ''])->assertHasErrors('selectedServiceId');
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 0]], ['bill' => true, 'amounts' => [$this->field->id => '201'], 'reason' => 'Approved by phone'])->assertHasErrors('selectedServiceId');
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 180]], ['bill' => true, 'amounts' => $amounts, 'reason' => 'Approved by phone'])->assertHasNoErrors();
        $this->assertEquals(170, (float) Sales::sole()->insurer_amount);
    }

    public function test_a_revoke_refunds_every_service_but_nothing_else_on_the_bill(): void
    {
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 350]])->assertHasNoErrors();
        $clearance = CashierPatientClearance::firstOrFail();
        $sale = Sales::sole();
        $sale->items()->create(['product_id' => $this->field->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 1, 'selling_price' => 0, 'subtotal' => 0, 'notes' => 'Added at the till']);

        $log = ClearanceRevokeLog::create(['clearance_id' => $clearance->id, 'status' => ClearanceRevokeLog::STATUS_PENDING, 'requested_by' => auth()->id(), 'reason' => 'Patient left before being seen', 'requested_at' => now()]);
        $result = app(ClearanceRevoker::class)->approve($log);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('350.00', $result['message']);
        $this->assertEqualsCanonicalizing($sale->items()->where('notes', 'Clearance Service')->pluck('id')->all(), RefundLog::sole()->sale_item_ids);
    }

    public function test_after_the_consultation_only_the_consultation_fee_is_locked(): void
    {
        $this->clear($this->both(), [['method' => 'cash', 'amount' => 350]])->assertHasNoErrors();
        $clearance = CashierPatientClearance::firstOrFail();
        Consultations::create(['patient_id' => $this->patient->id, 'user_id' => auth()->id(), 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blur']);

        $this->assertSame([$this->field->id], Sales::sole()->refundableItems()->pluck('product_id')->map(fn ($id) => (int) $id)->all());

        Sales::sole()->items()->where('product_id', $this->field->id)->update(['refunded_quantity' => 1]);
        $this->assertSame('Consultation', $clearance->fresh()->serviceNames(), 'a refunded test is no longer listed for the doctor');
    }
}
