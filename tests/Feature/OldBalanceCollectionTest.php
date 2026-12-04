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

    public function test_old_balances_are_not_sales_of_their_date_on_the_finance_pages(): void
    {
        $old = $this->oldBalance(500);
        $range = [$old->created_at->toDateString(), $old->created_at->toDateString()];

        $reports = Livewire::test(ReportsComponent::class)->set('fromDate', $range[0])->set('toDate', $range[1]);
        $this->assertSame(0, $reports->instance()->summary['count']);
        $this->assertSame(0.0, (float) $reports->instance()->summary['total_sales']);

        $daily = Livewire::test(\App\Livewire\Admin\DailyCashSummaryComponent::class)->set('fromDate', $range[0])->set('toDate', $range[1]);
        $this->assertSame(0.0, (float) $daily->viewData('grossSales'));
        $this->assertSame(0, $daily->viewData('salesCount'));

        $records = Livewire::test(\App\Livewire\Cashier\SalesRecordsComponent::class)->set('fromDate', $range[0])->set('toDate', $range[1]);
        $this->assertSame(0.0, (float) $records->viewData('totalSales'));
        $records->assertSee('Old balance')->assertSee('From previous software')->assertDontSee('By: Dr Owner');
    }

    public function test_money_collected_on_an_old_balance_shows_on_the_day_it_was_taken(): void
    {
        $sale = $this->oldBalance(540);
        $this->pay($sale, 540);
        $today = now()->toDateString();

        $daily = Livewire::test(\App\Livewire\Admin\DailyCashSummaryComponent::class)->set('fromDate', $today)->set('toDate', $today);
        $this->assertSame(540.0, $daily->viewData('amountPaid'));
        $this->assertSame(540.0, $daily->viewData('oldBalancesCollected'));

        $records = Livewire::test(\App\Livewire\Cashier\SalesRecordsComponent::class)->set('fromDate', $today)->set('toDate', $today);
        $this->assertSame(540.0, $records->viewData('oldBalancesCollected'));

        $entries = app(\App\Services\Finance\CashBook::class)->entries('cash', today(), today());
        $this->assertTrue($entries->contains(fn ($row) => $row['label'] === 'Old balance payment — Kofi Mensah' && $row['by'] === 'Esi Cashier' && $row['in'] == 540));

        Livewire::test(\App\Livewire\Admin\DayCloseComponent::class)->assertSee('Old balance')->assertSee('Includes 1 on old balances');

        $statement = Livewire::test(\App\Livewire\Admin\IncomeStatementComponent::class)->set('fromDate', $today)->set('toDate', $today);
        $this->assertSame(540.0, $statement->viewData('oldBalancesCollected'));
        $this->assertSame(0.0, (float) $statement->viewData('statement')['revenue'], 'not revenue of this period');
    }

    public function test_the_patient_ledger_names_the_old_balance_and_its_payment(): void
    {
        $sale = $this->oldBalance(280, '1712081');
        $this->pay($sale, 100);

        Livewire::test(\App\Livewire\Admin\PatientLedgerComponent::class)->call('selectPatient', $this->patient->id)
            ->assertSee('Balance from previous software — invoice #1712081')
            ->assertSee('Old balance payment (Cash)');
    }

    public function test_insurer_invoices_from_the_previous_software_are_owed_on_receivables_and_reports(): void
    {
        $insurer = \App\Models\Insurer::create(['name' => 'Acacia Health', 'scheme_type' => 'Private', 'active' => 1]);
        \App\Models\InsuranceClaim::create([
            'patient_id' => $this->patient->id, 'insurer_id' => $insurer->id, 'sale_id' => null, 'claim_amount' => 1200, 'amount_received' => 200,
            'status' => 'submitted', 'submission_date' => now()->subDays(100)->toDateString(), 'created_by' => $this->owner->id,
            'notes' => 'iTestEMR insurance invoice #88123 (24 Aug 2026, not paid in iTestEMR). Brought in from the previous software: collect it from the insurer.',
        ]);

        $this->assertSame(1000.0, \App\Support\OldBalances::insurerOwed());

        $receivables = Livewire::test(\App\Livewire\Admin\InsurerReceivablesComponent::class);
        $row = $receivables->viewData('aging')->firstWhere('insurer_id', $insurer->id);
        $this->assertSame(1000.0, (float) $row->total);
        $this->assertSame(1000.0, (float) $row->d90_plus);
        $receivables->call('switchView', 'previous')->assertSee('#88123')->assertSee('Kofi Mensah');

        $reports = Livewire::test(ReportsComponent::class);
        $this->assertSame(1000.0, $reports->instance()->insuranceSummary['owedNow']);
        $this->assertSame(1000.0, $reports->instance()->insuranceSummary['owedOld']);
    }
}
