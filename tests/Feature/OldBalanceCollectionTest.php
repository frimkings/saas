<?php

namespace Tests\Feature;

use App\Livewire\ReportsComponent;
use App\Models\Patient;
use App\Models\PaymentTransaction;
use App\Models\Sales;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Balances brought in from iTestEMR were created in the clinic owner's name, so their receipts said
 * "Served by" the owner when a staff member collected them, and the Sales report did not show the money
 * in the month it came in (4 Dec 2026).
 */
class OldBalanceCollectionTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;
    private User $cashier;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->owner = User::factory()->create(['name' => 'Dr Owner']);
        $this->owner->assignRole('Super Admin');
        $this->cashier = User::factory()->create(['name' => 'Esi Cashier']);
        $this->actingAs($this->owner);
        $this->patient = Patient::factory()->create(['user_id' => $this->owner->id, 'name' => 'Kofi Mensah']);
    }

    private function oldBalance(float $total, string $invoice = '1711834'): Sales
    {
        $sale = Sales::create([
            'user_id' => $this->owner->id, 'patient_id' => $this->patient->id, 'transaction_id' => Sales::OLD_BALANCE_PREFIX.$invoice,
            'total_amount' => $total, 'amount_paid' => 0, 'profit' => 0, 'payment_status' => 'partial', 'is_refunded' => false,
            'business_line' => 'clinic',
        ]);
        $sale->forceFill(['created_at' => now()->subMonth()->setTime(12, 0)])->saveQuietly();

        return $sale;
    }

    private function pay(Sales $sale, float $amount): void
    {
        PaymentTransaction::create(['sale_id' => $sale->id, 'amount' => $amount, 'payment_method' => 'cash', 'collected_by' => $this->cashier->id]);
        $sale->update(['amount_paid' => (float) $sale->amount_paid + $amount, 'payment_status' => (float) $sale->amount_paid + $amount >= (float) $sale->total_amount ? 'paid' : 'partial']);
    }

    public function test_an_old_balance_is_recognised_by_its_import_reference(): void
    {
        $sale = new Sales(['transaction_id' => 'ITE-INV-1712059']);
        $this->assertTrue($sale->isOldBalance());
        $this->assertSame('1712059', $sale->old_invoice_number);
        $this->assertFalse((new Sales(['transaction_id' => 'TXN-ABC']))->isOldBalance());
    }

    public function test_the_till_receipt_names_who_took_the_money_not_the_owner(): void
    {
        $sale = $this->oldBalance(540);
        $this->pay($sale, 540);

        $html = $this->get(route('cashier.receipt.show', $sale->id))->assertOk()->getContent();

        $this->assertStringContainsString('Received by: Esi Cashier', $html);
        $this->assertStringNotContainsString('Served by: Dr Owner', $html);
        $this->assertStringContainsString('Balance from previous software', $html);
        $this->assertStringContainsString('Invoice #1711834', $html);
    }

    public function test_an_ordinary_bill_keeps_served_by_and_adds_who_received_payment(): void
    {
        $sale = Sales::create(['user_id' => $this->owner->id, 'patient_id' => $this->patient->id, 'transaction_id' => 'TXN-OLDBAL1',
            'total_amount' => 100, 'amount_paid' => 0, 'profit' => 0, 'payment_status' => 'partial', 'is_refunded' => false, 'business_line' => 'clinic']);
        $this->pay($sale, 100);

        $html = $this->get(route('cashier.receipt.show', $sale->id))->assertOk()->getContent();

        $this->assertStringContainsString('Served by: Dr Owner', $html);
        $this->assertStringContainsString('Received by: Esi Cashier', $html);
        $this->assertStringNotContainsString('Balance from previous software', $html);
    }

    public function test_the_visit_receipt_names_the_collector_and_shows_the_old_invoice(): void
    {
        $sale = $this->oldBalance(280, '1712081');
        $this->pay($sale, 280);
        $visit = app(\App\Services\Visits\PatientVisits::class)->attach($sale->fresh());

        $summary = app(\App\Services\Visits\PatientVisits::class)->summary($visit);

        $this->assertSame([], $summary['servedBy']);
        $this->assertSame(['Esi Cashier'], $summary['receivedBy']);
        $this->assertSame('Invoice #1712081 · '.$sale->created_at->format('d M Y'), $summary['sections']['Balance from previous software'][0]['name']);
    }

    public function test_the_sales_report_shows_old_balances_collected_in_the_period(): void
    {
        $paid = $this->oldBalance(540);
        $this->pay($paid, 540);
        $part = $this->oldBalance(510, '1711982');
        $this->pay($part, 400);
        $this->oldBalance(200, '1700001'); // nothing paid yet

        $component = Livewire::test(ReportsComponent::class)
            ->set('fromDate', now()->toDateString())->set('toDate', now()->toDateString());

        $old = $component->instance()->oldBalances;
        $this->assertSame(940.0, $old['collected']);
        $this->assertSame(2, $old['count']);
        $this->assertSame(310.0, $old['owedNow']); // 110 left on one + 200 untouched
        $this->assertSame(0, $component->instance()->summary['count'], 'the old bills are not in this period\'s sales');
        $component->assertSee('Old balances collected')->assertSee('Esi Cashier')->assertSee('#1711982');
    }
}
