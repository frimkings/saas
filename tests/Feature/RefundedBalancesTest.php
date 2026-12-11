<?php

namespace Tests\Feature;

use App\Livewire\Admin\RefundApprovalsComponent;
use App\Livewire\Cashier\SalesRecordsComponent;
use App\Models\{Category, Patient, PaymentTransaction, Product, RefundLog, SaleItem, Sales, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** 11 Dec 2026: a refunded bill no longer shows as owed on Outstanding Balances. */
class RefundedBalancesTest extends TestCase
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

    /** Drops GHS 300 + kit GHS 100, GHS 150 paid, both handed over (a bill left part paid). */
    private function partPaidSale(array $overrides = []): array
    {
        $category = Category::factory()->create(['user_id' => $this->cashier->id, 'name' => 'Items '.uniqid()]);
        $drops = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $category->id, 'selling_price' => 300, 'quantity' => 5]);
        $kit = Product::factory()->create(['user_id' => $this->cashier->id, 'category_id' => $category->id, 'selling_price' => 100, 'quantity' => 5]);
        $patient = Patient::factory()->create(['user_id' => $this->cashier->id]);
        $sale = Sales::create(array_merge(['business_line' => 'clinic', 'user_id' => $this->cashier->id, 'patient_id' => $patient->id,
            'transaction_id' => 'BAL-'.uniqid(), 'total_amount' => 400, 'amount_paid' => 150, 'payment_status' => 'partial', 'bill_status' => 'finalized'], $overrides));
        $dropsItem = SaleItem::create(['sale_id' => $sale->id, 'product_id' => $drops->id, 'prescribed_quantity' => 0, 'dispensed_quantity' => 1, 'selling_price' => 300, 'subtotal' => 300]);
        $kitItem = SaleItem::create(['sale_id' => $sale->id, 'product_id' => $kit->id, 'prescribed_quantity' => 0, 'dispensed_quantity' => 1, 'selling_price' => 100, 'subtotal' => 100]);
        PaymentTransaction::create(['sale_id' => $sale->id, 'amount' => 150, 'payment_method' => 'cash', 'collected_by' => $this->cashier->id]);

        return [$sale, $dropsItem, $kitItem];
    }

    private function refund(Sales $sale, array $itemIds): RefundLog
    {
        Livewire::test(SalesRecordsComponent::class)->call('initiateRefund', $sale->id)
            ->set('initiateRefundItemIds', array_map('strval', $itemIds))
            ->set('initiateRefundReasonCode', 'customer_return')->set('initiateRefundReason', 'Patient returned everything unopened.')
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

    public function test_a_fully_refunded_part_paid_bill_owes_nothing(): void
    {
        [$sale, $dropsItem, $kitItem] = $this->partPaidSale();

        $refund = $this->refund($sale, [$dropsItem->id, $kitItem->id]);

        $this->assertSame('150.00', $refund->refunded_amount, 'Only what was paid goes back.');
        $sale = $sale->fresh();
        $this->assertTrue($sale->is_refunded);
        $this->assertSame('paid', $sale->payment_status, 'Off Outstanding Balances.');
        $this->assertEquals(0.0, $sale->remaining_balance);
        $this->assertSame(0, Sales::whereKey($sale->id)->where('payment_status', 'partial')->count());
    }

    public function test_old_refunds_are_cleared_by_the_command(): void
    {
        // Refunded before 11 Dec: the kit came back, but the bill still showed GHS 250 owed.
        [$sale, , $kitItem] = $this->partPaidSale();
        $kitItem->update(['refunded_quantity' => 1]);
        RefundLog::create(['sale_id' => $sale->id, 'sale_item_ids' => [$kitItem->id], 'status' => RefundLog::STATUS_PROCESSED, 'request_type' => 'refund',
            'reason_code' => 'customer_return', 'initiated_by' => $this->cashier->id, 'reason' => 'Returned the kit unopened.', 'initiated_at' => now(),
            'processed_at' => now(), 'refunded_amount' => 100]);
        // And a whole bill refunded, still marked part paid.
        [$whole] = $this->partPaidSale();
        $whole->update(['is_refunded' => true]);

        $this->artisan('sales:clear-refunded-balances')->assertSuccessful();
        $this->assertEquals(250.0, $sale->fresh()->remaining_balance, 'The list alone changes nothing.');

        // As on the server: tenancy on, and a console run has no clinic or branch.
        config(['tenancy.enabled' => true]);
        app(\App\Support\Tenancy\TenantContext::class)->clear();
        $this->artisan('sales:clear-refunded-balances', ['--apply' => true])->expectsOutputToContain('2 bill(s) cleared')->assertSuccessful();
        config(['tenancy.enabled' => false]);
        $this->assertEquals(150.0, $sale->fresh()->remaining_balance, 'Only the kit\'s GHS 100 comes off: the drops are still owed.');
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame('paid', $whole->fresh()->payment_status);
        $this->assertEquals(0.0, $whole->fresh()->remaining_balance);
        $this->assertDatabaseHas('sale_adjustments', ['sale_id' => $sale->id, 'type' => 'returned_items', 'amount' => 100]);
        $this->assertDatabaseHas('audit_trails', ['event' => 'refund.balance_cleared', 'auditable_id' => $whole->id]);

        // Running it again changes nothing more.
        $this->artisan('sales:clear-refunded-balances', ['--apply' => true])->assertSuccessful();
        $this->assertEquals(150.0, $sale->fresh()->remaining_balance);
    }
}
