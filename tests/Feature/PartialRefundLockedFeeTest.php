<?php

namespace Tests\Feature;

use App\Livewire\Admin\PatientLedgerComponent;
use App\Livewire\Admin\RefundApprovalsComponent;
use App\Livewire\Cashier\SalesRecordsComponent;
use App\Models\{CashierPatientClearance, Category, Consultations, LensOrder, Patient, PaymentTransaction, Product, Refractions, RefundLog, SaleAdjustment, SaleItem, Sales, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * 11 Dec 2026: a sale whose consultation fee is locked (the doctor saved a consultation) could not
 * be refunded at all when its other line was a lens held on a part payment. The fee stays locked;
 * the other lines are refunded, and a part-paid bill comes down instead of paying back money not paid.
 */
class PartialRefundLockedFeeTest extends TestCase
{
    use DatabaseTransactions;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Cashier', 'Manager'] as $role) Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $this->cashier = User::factory()->create();
        $this->cashier->assignRole('Cashier');
        $this->actingAs($this->cashier);
    }

    /**
     * A visit bill: Refraction Procedure GHS 100 (cleared, consultation saved) and a progressive lens
     * GHS 1,800, paid in full or, with $paid below the total, part paid with the lens held.
     */
    private function visitBill(float $paid, array $extraHeld = []): array
    {
        $patient = Patient::factory()->create(['user_id' => $this->cashier->id]);
        $services = Category::factory()->create(['user_id' => $this->cashier->id, 'name' => 'Services '.uniqid()]);
        $lenses = Category::factory()->create(['user_id' => $this->cashier->id, 'name' => 'Lenses '.uniqid()]);
        $service = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $services->id, 'name' => 'Refraction Procedure', 'selling_price' => 100, 'cost_price' => 1]);
        $lens = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $lenses->id, 'name' => 'Progressive Photo AR', 'selling_price' => 1800, 'quantity' => 4]);

        $partial = $paid < 1900 + array_sum(array_column($extraHeld, 'price'));
        $total = 1900 + array_sum(array_column($extraHeld, 'price'));
        $sale = Sales::create(['business_line' => 'clinic', 'user_id' => $this->cashier->id, 'patient_id' => $patient->id,
            'transaction_id' => 'TXN-PART-'.uniqid(), 'total_amount' => $total, 'amount_paid' => $paid,
            'payment_status' => $partial ? 'partial' : 'paid', 'bill_status' => $partial ? 'open' : 'finalized',
            'expires_at' => $partial ? now()->addDays(30) : null]);
        $feeItem = SaleItem::create(['sale_id' => $sale->id, 'product_id' => $service->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 1,
            'selling_price' => 100, 'subtotal' => 100, 'notes' => CashierPatientClearance::SERVICE_LINE]);
        // As the till records it: a part payment holds the line (subtotal 0) and takes its stock.
        $lensItem = SaleItem::create(['sale_id' => $sale->id, 'product_id' => $lens->id,
            'prescribed_quantity' => $partial ? 1 : 0, 'dispensed_quantity' => $partial ? 0 : 1,
            'selling_price' => 1800, 'subtotal' => $partial ? 0 : 1800, 'notes' => $partial ? 'On Hold - Part Payment' : 'Direct POS Sale']);
        $lens->decrement('quantity');
        $others = [];
        foreach ($extraHeld as $extra) {
            $product = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $lenses->id, 'name' => $extra['name'], 'selling_price' => $extra['price'], 'quantity' => 2]);
            $others[] = SaleItem::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 0,
                'selling_price' => $extra['price'], 'subtotal' => 0, 'notes' => 'On Hold - Part Payment']);
        }
        PaymentTransaction::create(['sale_id' => $sale->id, 'amount' => $paid, 'payment_method' => 'cash', 'collected_by' => $this->cashier->id]);

        $clearance = CashierPatientClearance::create(['user_id' => $this->cashier->id, 'patient_id' => $patient->id,
            'service_id' => $service->id, 'sale_id' => $sale->id, 'payment_status' => 'Paid', 'doctor_status' => true, 'clearance_date' => today()]);
        $consultation = Consultations::create(['patient_id' => $patient->id, 'user_id' => $this->cashier->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blurred vision']);
        $sale->update(['consultation_id' => $consultation->id]);

        return [$sale->fresh(), $feeItem, $lensItem, $lens, $consultation, $others];
    }

    private function requestAndProcess(Sales $sale, array $itemIds): RefundLog
    {
        Livewire::test(SalesRecordsComponent::class)
            ->call('initiateRefund', $sale->id)->assertDispatched('show-initiateRefundModal')
            ->set('initiateRefundItemIds', array_map('strval', $itemIds))
            ->set('initiateRefundReasonCode', 'customer_return')->set('initiateRefundReason', 'Patient no longer wants the lenses.')
            ->call('submitRefundRequest')->assertHasNoErrors();

        $refund = RefundLog::where('sale_id', $sale->id)->latest('id')->firstOrFail();
        $manager = User::factory()->create();
        $manager->assignRole('Manager');
        $this->actingAs($manager);
        Livewire::test(RefundApprovalsComponent::class)->call('confirmApprove', $refund->id);
        Livewire::test(RefundApprovalsComponent::class)->call('process', $refund->id)->assertDispatched('refund-receipt-ready');
        $this->actingAs($this->cashier);

        return $refund->fresh();
    }

    public function test_the_lens_is_refunded_and_the_locked_fee_stays(): void
    {
        [$sale, $feeItem, $lensItem, $lens] = $this->visitBill(1900);

        Livewire::test(SalesRecordsComponent::class)
            ->call('initiateRefund', $sale->id)->assertDispatched('show-initiateRefundModal')
            ->assertSet('refundFeeExcluded', true)
            ->assertSet('initiateRefundItemIds', [(string) $lensItem->id])
            ->assertSee('locked, consultation saved')
            ->assertSee('Progressive Photo AR');

        $refund = $this->requestAndProcess($sale, [$lensItem->id]);

        $this->assertSame(RefundLog::STATUS_PROCESSED, $refund->status);
        $this->assertSame('1800.00', $refund->refunded_amount);
        $this->assertSame(1, $lensItem->fresh()->refunded_quantity);
        $this->assertSame(0, $feeItem->fresh()->refunded_quantity, 'The earned fee is not refunded.');
        $this->assertSame(4, (int) $lens->fresh()->quantity, 'The lens goes back on the shelf.');
        $this->assertFalse($sale->fresh()->is_refunded);
        $this->assertSame('1900.00', $sale->fresh()->total_amount, 'A paid bill keeps its total; the refund records the money back.');
        $this->assertSame([], $sale->fresh()->refundableItems()->pluck('id')->all(), 'Only the locked fee is left, and it cannot be refunded.');
    }

    public function test_a_part_paid_bill_returns_only_what_was_paid_above_the_fee(): void
    {
        // The reported sale: GHS 1,000 paid on GHS 1,900, the lens held until paid.
        [$sale, $feeItem, $lensItem, $lens, $consultation] = $this->visitBill(1000);

        $component = Livewire::test(SalesRecordsComponent::class)
            ->call('initiateRefund', $sale->id)->assertDispatched('show-initiateRefundModal')
            ->assertSet('initiateRefundItemIds', [(string) $lensItem->id]);
        $money = $component->instance()->refundPreview()['money'];
        $this->assertEquals(['value' => 1800.0, 'cash' => 900.0, 'owing' => 900.0, 'balance_after' => 0.0, 'reduces_bill' => true],
            array_intersect_key($money, array_flip(['value', 'cash', 'owing', 'balance_after', 'reduces_bill'])));
        $component->assertSee('still owed');

        $refund = $this->requestAndProcess($sale, [$lensItem->id]);

        $this->assertSame('900.00', $refund->refunded_amount, 'Never more than was paid: GHS 1,000 less the GHS 100 fee kept.');
        $sale = $sale->fresh();
        $this->assertSame('100.00', $sale->total_amount);
        $this->assertSame('1000.00', $sale->amount_paid, 'Payments stay as taken; the refund records the money back.');
        $this->assertSame('paid', $sale->payment_status);
        $this->assertEquals(0.0, $sale->remaining_balance);
        $this->assertSame('finalized', $sale->bill_status);
        $this->assertFalse($sale->is_refunded);
        $this->assertEqualsWithDelta(100 - (float) $feeItem->fresh()->unit_cost, (float) $sale->profit, 0.001, 'The fee kept now counts (sale price less cost).');
        $this->assertSame(0, $feeItem->fresh()->refunded_quantity);
        $lensItem = $lensItem->fresh();
        $this->assertSame([1, 1, '1800.00'], [$lensItem->dispensed_quantity, $lensItem->refunded_quantity, $lensItem->subtotal]);
        $this->assertFalse($lensItem->is_on_hold);
        $this->assertSame(4, (int) $lens->fresh()->quantity, 'The stock the held lens took goes back.');
        $this->assertDatabaseHas('sale_adjustments', ['sale_id' => $sale->id, 'type' => 'returned_items', 'amount' => 1800]);
        $this->assertDatabaseHas('audit_trails', ['event' => 'refund.bill_reduced', 'auditable_id' => $sale->id]);

        // The patient's ledger still balances: charged 1,900, paid 1,000, returned 1,800, given back 900.
        $ledger = Livewire::test(PatientLedgerComponent::class, ['patientId' => $sale->patient_id])->instance();
        $entries = (fn () => $this->allEntries())->call($ledger)->where('sale_id', $sale->id);
        $this->assertEqualsWithDelta(0.0, $entries->sum('debit') - $entries->sum('credit'), 0.001);
    }

    public function test_a_part_paid_bill_that_still_owes_after_the_refund_returns_nothing(): void
    {
        // GHS 300 paid on GHS 2,400 (fee 100, lens 1,800, frame 500 held).
        [$sale, , $lensItem, $lens, , [$frameItem]] = $this->visitBill(300, [['name' => 'Frame', 'price' => 500]]);

        $refund = $this->requestAndProcess($sale, [$lensItem->id]);

        $this->assertSame('0.00', $refund->refunded_amount, 'What was paid does not yet cover the fee and frame kept.');
        $sale = $sale->fresh();
        $this->assertSame('600.00', $sale->total_amount);
        $this->assertSame('partial', $sale->payment_status);
        $this->assertEquals(300.0, $sale->remaining_balance);
        $this->assertTrue($frameItem->fresh()->is_on_hold, 'The frame is still held until the balance is paid.');
        $this->assertSame(4, (int) $lens->fresh()->quantity);
    }

    public function test_glasses_ordered_from_the_refunded_lens_are_cancelled(): void
    {
        [$sale, , $lensItem, $lens, $consultation] = $this->visitBill(1900);
        $refraction = Refractions::create(['user_id' => $this->cashier->id, 'consultation_id' => $consultation->id,
            'refractionOD' => '-2.00', 'refractionOS' => '-1.75', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6', 'dispensing_required' => true]);
        $order = LensOrder::create(['user_id' => $this->cashier->id, 'refraction_id' => $refraction->id, 'order_id' => 'ORD-'.uniqid(),
            'lens_product_id' => $lens->id, 'lens_stock_from_sale' => true, 'frame_model_number' => 'Own frame', 'own_frame' => true, 'frame_price' => 0, 'lens_price' => 1800, 'lab_cost' => 0,
            'status' => 'In Lab', 'pickUpDate' => now()->addDays(7)->toDateString()]);

        $this->requestAndProcess($sale, [$lensItem->id]);

        $order = $order->fresh();
        $this->assertSame('Cancelled', $order->status);
        $this->assertNotNull($order->cancelled_at);
        $this->assertStringContainsString('refunded', (string) $order->notes);
        $this->assertSame(4, (int) $lens->fresh()->quantity, 'Its lens came back once, with the refund.');
    }

    public function test_collected_glasses_stop_the_refund(): void
    {
        [$sale, , $lensItem, $lens, $consultation] = $this->visitBill(1900);
        $refraction = Refractions::create(['user_id' => $this->cashier->id, 'consultation_id' => $consultation->id,
            'refractionOD' => '-2.00', 'refractionOS' => '-1.75', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6', 'dispensing_required' => true]);
        LensOrder::create(['user_id' => $this->cashier->id, 'refraction_id' => $refraction->id, 'order_id' => 'ORD-'.uniqid(),
            'lens_product_id' => $lens->id, 'lens_stock_from_sale' => true, 'frame_model_number' => 'Own frame', 'own_frame' => true, 'frame_price' => 0, 'lens_price' => 1800, 'lab_cost' => 0,
            'status' => 'Collected', 'pickUpDate' => now()->toDateString()]);

        Livewire::test(SalesRecordsComponent::class)
            ->call('initiateRefund', $sale->id)
            ->set('initiateRefundReasonCode', 'customer_return')->set('initiateRefundReason', 'Patient no longer wants the lenses.')
            ->call('submitRefundRequest');
        $refund = RefundLog::where('sale_id', $sale->id)->firstOrFail();
        $manager = User::factory()->create();
        $manager->assignRole('Manager');
        $this->actingAs($manager);
        Livewire::test(RefundApprovalsComponent::class)->call('confirmApprove', $refund->id);
        Livewire::test(RefundApprovalsComponent::class)->call('process', $refund->id)
            ->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'already collected'));

        $this->assertSame(RefundLog::STATUS_APPROVED, $refund->fresh()->status);
        $this->assertSame(0, $lensItem->fresh()->refunded_quantity);
        $this->assertSame(3, (int) $lens->fresh()->quantity);
    }
}
