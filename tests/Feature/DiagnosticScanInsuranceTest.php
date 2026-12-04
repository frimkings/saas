<?php

namespace Tests\Feature;

use App\Livewire\Scans\ScanDeskComponent;
use App\Models\{Clinic, ClinicSubscription, DiagnosticScan, InsuranceClaim, Insurer, InsurerCoverageRule, Patient, ScanCommission, ScanOrder, ScanPartnerClinic, SubscriptionPlan, User};
use App\Services\Insurance\ClaimSettlement;
use App\Services\Scans\ScanCatalogue;
use App\Services\Scans\ScanOrderService;
use App\Services\Scans\ScanReports;
use App\Support\Feature;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Diagnostic scans billed to the patient's insurer: the split, the claim, commission and reports. */
class DiagnosticScanInsuranceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Clinic $clinic;
    private DiagnosticScan $oct;
    private DiagnosticScan $vft;
    private ScanPartnerClinic $partner;
    private Insurer $insurer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true]);
        $this->user = User::factory()->create();
        $this->clinic = Clinic::create(['name' => 'Scan Centre', 'slug' => 'scan-centre', 'deployment_mode' => 'hosted']);
        $branch = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->clinic->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $features = ['clinical', Feature::DIAGNOSTIC_SCANS];
        $plan = SubscriptionPlan::create(['name' => 'Scan plan', 'code' => 'scan-plan', 'included_branches' => 1, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => $features, 'base_price' => 10, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $this->clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth(), 'feature_snapshot' => $features]);
        app(TenantContext::class)->set($this->user, $this->clinic, $branch, [$branch->id]);
        $role = Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $this->user->assignRole($role);
        DB::table('branch_user_role')->insert(['branch_id' => $branch->id, 'user_id' => $this->user->id, 'role_id' => $role->id]);
        app(\App\Support\Tenancy\BranchRoleManager::class)->hydrate($this->user, $branch);
        $this->actingAs($this->user);
        \App\Models\Setting::getSettings();

        $this->oct = DiagnosticScan::create(['name' => 'OCT Macula', 'price' => 150, 'per_eye' => true, 'commission_type' => 'percent', 'commission_value' => 10]);
        $this->vft = DiagnosticScan::create(['name' => 'Visual Field', 'price' => 200, 'commission_type' => 'fixed', 'commission_value' => 20]);
        $this->partner = ScanPartnerClinic::create(['code' => 'RC-001', 'name' => 'Hilltop Eye Clinic']);
        $this->insurer = Insurer::create(['name' => 'Acacia Health', 'code' => 'ACA', 'active' => true, 'patient_pays_difference' => true, 'shortfall_action' => 'bill_patient']);
        // 80% of every scan, except visual fields.
        $catalogue = app(ScanCatalogue::class);
        InsurerCoverageRule::create(['insurer_id' => $this->insurer->id, 'category_id' => $catalogue->productFor($this->oct)->category_id, 'coverage_type' => 'percent', 'coverage_value' => 80]);
        InsurerCoverageRule::create(['insurer_id' => $this->insurer->id, 'product_id' => $catalogue->productFor($this->vft)->id, 'coverage_type' => 'excluded']);
    }

    private function insuredOrder(array $items = null): ScanOrder
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => $this->user->id, 'name' => 'Ama Insured', 'contact' => '0241112222', 'gender' => 'Female',
            'insurer_id' => $this->insurer->id, 'insurance_member_id' => 'ACA-555']);

        return app(ScanOrderService::class)->create(['patient_id' => $patient->id, 'source' => 'partner', 'scan_partner_clinic_id' => $this->partner->id,
            'items' => $items ?? [['diagnostic_scan_id' => $this->oct->id, 'eye' => 'OU'], ['diagnostic_scan_id' => $this->vft->id]]]);
    }

    private function owed(): float
    {
        return round((float) ScanCommission::for('partner', $this->partner->id)->where('status', 'accrued')->sum('amount'), 2);
    }

    public function test_the_insurer_pays_its_share_and_a_claim_goes_to_insurance_claims(): void
    {
        $order = $this->insuredOrder();

        // OCT both eyes 300: insurer 240, patient 60. Visual field 200 not covered: patient pays it.
        Livewire::test(ScanDeskComponent::class)->call('openOrder', $order->id)
            ->assertSee('Bill Acacia Health')->assertSee('member ACA-555')->assertSee('Not covered')->assertSee('does not cover Visual Field')
            ->assertSet('payments.0.amount', '260.00')->assertDontSeeHtml('wire:model.live.debounce.400ms="discountValue"')
            ->set('preAuthCode', 'PA-77')->call('checkout')->assertHasNoErrors()
            ->assertSee('Acacia Health pays 240.00')->assertSeeHtml('Claim: <b>Draft</b>')->assertSee('pre-auth PA-77');

        $sale = $order->fresh()->sale;
        $this->assertSame([500.0, 240.0, 260.0, 'paid', $this->insurer->id], [(float) $sale->total_amount, (float) $sale->insurer_amount, (float) $sale->amount_paid, $sale->payment_status, $sale->insurer_id]);
        $this->assertSame([240.0, 0.0], $sale->items()->orderBy('id')->pluck('insurer_amount')->map(fn ($v) => (float) $v)->all());

        $claim = InsuranceClaim::where('sale_id', $sale->id)->sole();
        $this->assertSame(['draft', 240.0, 'ACA-555', 'approved', 'PA-77'], [$claim->status, (float) $claim->claim_amount, $claim->member_id, $claim->pre_auth_status, $claim->pre_auth_code]);
        $this->assertStringContainsString($order->order_number, $claim->notes);
        $this->assertStringContainsString('Hilltop Eye Clinic', $claim->notes);

        // The patient's part is paid: the referrer earns on the full price (10% of 300, plus 20).
        $this->assertSame(50.0, $this->owed());

        $report = app(ScanReports::class)->for(now()->startOfMonth(), now());
        $this->assertSame([500.0, 260.0, 240.0, 0.0], [$report['totals']['billed'], $report['totals']['paid'], $report['totals']['insurer'], $report['totals']['insurer_received']]);
    }

    public function test_billed_at_the_insurers_tariff_the_commission_is_on_the_tariff(): void
    {
        $this->insurer->update(['patient_pays_difference' => false]);
        InsurerCoverageRule::create(['insurer_id' => $this->insurer->id, 'product_id' => app(ScanCatalogue::class)->productFor($this->oct)->id,
            'coverage_type' => 'percent', 'coverage_value' => 100, 'tariff_price' => 120]);
        $order = $this->insuredOrder([['diagnostic_scan_id' => $this->oct->id, 'eye' => 'OU']]);

        // Fully covered at the tariff: nothing for the patient to pay.
        $sale = app(ScanOrderService::class)->checkout($order, [], billInsurer: true);
        $this->assertSame([240.0, 240.0, 0.0, 'paid'], [(float) $sale->total_amount, (float) $sale->insurer_amount, (float) $sale->amount_paid, $sale->payment_status]);
        $this->assertSame([120.0, 240.0], [(float) $order->items()->first()->unit_price, (float) $order->fresh()->total_amount]);
        $this->assertSame(24.0, $this->owed());
    }

    public function test_a_shortfall_billed_to_the_patient_holds_the_commission_and_a_write_off_lowers_it(): void
    {
        $order = $this->insuredOrder([['diagnostic_scan_id' => $this->oct->id, 'eye' => 'OU']]);
        $sale = app(ScanOrderService::class)->checkout($order, [['method' => 'cash', 'amount' => 60]], billInsurer: true);
        $claim = InsuranceClaim::where('sale_id', $sale->id)->sole();
        $this->assertSame(30.0, $this->owed());

        // The insurer pays only 140: the 100 left is the patient's, so the bill is part-paid again.
        app(ClaimSettlement::class)->limitInsurerShare($claim, 140, 'Tariff cut');
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame(0.0, $this->owed());

        // Another clinic writes it off instead: the clinic gets 200 for the scan, so 10% is 20.
        $this->insurer->update(['shortfall_action' => 'write_off']);
        $second = $this->insuredOrder([['diagnostic_scan_id' => $this->oct->id, 'eye' => 'OU']]);
        $sale2 = app(ScanOrderService::class)->checkout($second, [['method' => 'cash', 'amount' => 60]], billInsurer: true);
        app(ClaimSettlement::class)->limitInsurerShare(InsuranceClaim::where('sale_id', $sale2->id)->sole(), 140, 'Tariff cut');
        $this->assertSame([200.0, 'paid'], [(float) $sale2->fresh()->total_amount, $sale2->fresh()->payment_status]);
        $this->assertSame(20.0, $this->owed());
    }

    public function test_a_discount_or_the_insurer_not_both_and_the_switch_turns_insurance_off(): void
    {
        $order = $this->insuredOrder([['diagnostic_scan_id' => $this->oct->id, 'eye' => 'OU']]);
        try {
            app(ScanOrderService::class)->checkout($order, [['method' => 'cash', 'amount' => 50]], 'fixed', '10', true);
            $this->fail('A discount went through on an insured bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discountValue', $e->errors());
        }

        Livewire::test(ScanDeskComponent::class)->call('openOrder', $order->id)->assertSet('payments.0.amount', '60.00')
            ->set('billInsurer', false)->assertSet('payments.0.amount', '300.00')
            ->set('discountValue', '30')->assertSet('payments.0.amount', '270.00')
            ->call('checkout')->assertHasNoErrors();
        $sale = $order->fresh()->sale;
        $this->assertSame([270.0, 0.0, null], [(float) $sale->total_amount, (float) $sale->insurer_amount, $sale->insurer_id]);
        $this->assertSame(0, InsuranceClaim::count());
    }

    public function test_a_new_patient_can_be_put_on_an_insurer_at_the_desk(): void
    {
        Livewire::test(ScanDeskComponent::class)->call('add')->call('startNewPatient')
            ->set('newName', 'Kwesi New')->set('newPhone', '0207778888')->set('newGender', 'Male')
            ->assertSee('Acacia Health')->set('newInsurerId', $this->insurer->id)->set('newMemberId', 'ACA-900')
            ->set('source', 'self')->call('addLine', $this->oct->id)->call('save')->assertHasNoErrors()
            ->assertSee('Bill Acacia Health');

        $patient = Patient::where('name', 'Kwesi New')->sole();
        $this->assertSame([$this->insurer->id, 'ACA-900'], [$patient->insurer_id, $patient->insurance_member_id]);
    }

    public function test_an_uninsured_patient_sees_no_insurance(): void
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => $this->user->id, 'name' => 'Cash Kofi', 'contact' => '0243334444', 'gender' => 'Male']);
        $order = app(ScanOrderService::class)->create(['patient_id' => $patient->id, 'source' => 'self', 'items' => [['diagnostic_scan_id' => $this->vft->id]]]);
        Livewire::test(ScanDeskComponent::class)->call('openOrder', $order->id)->assertDontSee('Bill Acacia')->assertSet('payments.0.amount', '200.00')
            ->call('checkout')->assertHasNoErrors();
        $this->assertSame(0, InsuranceClaim::count());
    }
}
