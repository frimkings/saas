<?php

namespace Tests\Feature;

use App\Livewire\Admin\CategoryComponent;
use App\Livewire\Admin\PriceIncreasesComponent;
use App\Livewire\POSComponent;
use App\Models\{Branch, Category, Clinic, ClinicSubscription, InsuranceClaim, Insurer, InsurerCoverageRule, Patient, Product, SaleItem, Sales, SubscriptionPlan, User};
use App\Services\OwnerSummaryService;
use App\Support\Feature;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Raise price at the till (add-on, 2026-12-05): the owner switches it on per category; till staff add a
 * GHS amount per item. Cash, walk-in and insured patients alike; the insurer shares the raised price.
 */
class PosPriceIncreaseTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;
    private Branch $branch;
    private User $desk;
    private Category $frames;
    private Category $services;
    private Product $frame;
    private Product $consult;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true]);
        $this->clinic = Clinic::create(['name' => 'Raise Clinic', 'slug' => 'raise-clinic', 'deployment_mode' => 'hosted']);
        $this->branch = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->subscribe(['clinical', Feature::POS_PRICE_INCREASE, Feature::AUDIT_TRAIL]);
        $this->desk = $this->member('Secretary');
        $this->actAs($this->desk);
        \App\Models\Setting::getSettings();

        $this->frames = Category::create(['user_id' => $this->desk->id, 'name' => 'Frames', 'type' => 'frame', 'price_increase' => true]);
        $this->services = Category::create(['user_id' => $this->desk->id, 'name' => 'Services', 'type' => 'service', 'price_increase' => false]);
        $this->frame = Product::factory()->create(['user_id' => $this->desk->id, 'category_id' => $this->frames->id, 'name' => 'Classic Frame', 'quantity' => 10, 'cost_price' => 80, 'selling_price' => 200]);
        $this->consult = Product::factory()->create(['user_id' => $this->desk->id, 'category_id' => $this->services->id, 'name' => 'Eye Test', 'quantity' => 100, 'cost_price' => 0, 'selling_price' => 50]);
    }

    private function subscribe(array $features): void
    {
        ClinicSubscription::query()->where('clinic_id', $this->clinic->id)->delete();
        $plan = SubscriptionPlan::create(['name' => 'Plan '.uniqid(), 'code' => 'plan-'.uniqid(), 'included_branches' => 1, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => $features, 'base_price' => 10, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $this->clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth(), 'feature_snapshot' => $features]);
        \App\Services\LicenseService::clearCache();
    }

    private function member(string $roleName): User
    {
        $user = User::factory()->create();
        $this->clinic->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $this->branch->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user->assignRole($role);
        DB::table('branch_user_role')->insert(['branch_id' => $this->branch->id, 'user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    private function actAs(User $user): void
    {
        app(TenantContext::class)->set($user, $this->clinic, $this->branch, [$this->branch->id]);
        app(\App\Support\Tenancy\BranchRoleManager::class)->hydrate($user, $this->branch);
        $this->actingAs($user);
    }

    private function patient(array $extra = []): Patient
    {
        return Patient::createWithGeneratedPxNumber(['user_id' => $this->desk->id, 'name' => 'Ama Mensah', 'contact' => '0241'.random_int(100000, 999999), 'gender' => 'Female'] + $extra);
    }

    private function pay($till, float $amount)
    {
        $till->set('newPaymentMethod', 'cash')->set('newPaymentAmount', $amount)->call('addPayment');
        $key = $till->get('checkoutIdempotencyKey');
        $till->call('checkout')->assertHasNoErrors();

        return Sales::where('idempotency_key', $key)->firstOrFail();
    }

    public function test_a_cash_patient_pays_the_raised_price_and_the_line_keeps_list_price_increase_and_who(): void
    {
        $till = Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)
            ->call('addToCart', $this->frame->id)
            ->assertSeeHtml("\$wire.raisePrice(")
            ->call('raisePrice', (string) $this->frame->id, 50, 'Supplier price went up')
            ->assertSet('totalAmount', 250.0)->assertSet('amountDue', 250.0)
            ->assertSee('List 200.00 + 50.00');

        // Two of them: the increase is per item.
        $till->call('updateQuantity', (string) $this->frame->id, 2)->assertSet('totalAmount', 500.0);

        $sale = $this->pay($till, 500);
        $this->assertSame([500.0, 500.0], [(float) $sale->total_amount, (float) $sale->amount_paid]);
        $this->assertEquals(340.0, (float) $sale->profit, 'Profit counts the price charged: (250 - 80) x 2.');

        $line = $sale->items()->sole();
        $this->assertSame([250.0, 200.0, 50.0, 'Supplier price went up', $this->desk->id],
            [(float) $line->selling_price, (float) $line->list_price, (float) $line->price_increase, $line->price_increase_reason, (int) $line->price_raised_by]);
    }

    public function test_a_walk_in_can_be_charged_more_and_the_reason_is_optional(): void
    {
        $till = Livewire::test(POSComponent::class)
            ->call('selectDirectPurchaseMode')->set('directCustomerName', 'Walk-in Kofi')
            ->call('addToCart', $this->frame->id)
            ->call('raisePrice', (string) $this->frame->id, 30)
            ->assertSet('totalAmount', 230.0);

        $line = $this->pay($till, 230)->items()->sole();
        $this->assertSame([230.0, 30.0, null], [(float) $line->selling_price, (float) $line->price_increase, $line->price_increase_reason]);
    }

    public function test_the_insurer_shares_the_raised_price(): void
    {
        $insurer = Insurer::create(['name' => 'Acacia Health', 'code' => 'ACA', 'active' => true, 'patient_pays_difference' => true, 'shortfall_action' => 'bill_patient']);
        InsurerCoverageRule::create(['insurer_id' => $insurer->id, 'category_id' => $this->frames->id, 'coverage_type' => 'percent', 'coverage_value' => 80]);
        $patient = $this->patient(['insurer_id' => $insurer->id, 'insurance_member_id' => 'ACA-1']);

        // 200 raised to 250: the insurer pays 80% of 250, the patient 50.
        $till = Livewire::test(POSComponent::class)->call('selectPatient', $patient->id)
            ->call('addToCart', $this->frame->id)->assertSet('insurerAmount', 160.0)
            ->call('raisePrice', (string) $this->frame->id, 50)
            ->assertSet('totalAmount', 250.0)->assertSet('insurerAmount', 200.0)->assertSet('amountDue', 50.0);

        $sale = $this->pay($till, 50);
        $this->assertSame([250.0, 200.0], [(float) $sale->total_amount, (float) $sale->insurer_amount]);
        $this->assertSame(200.0, (float) InsuranceClaim::where('sale_id', $sale->id)->sole()->claim_amount);
        $this->assertSame(50.0, (float) $sale->items()->sole()->price_increase);
    }

    public function test_an_insurers_tariff_caps_the_price_and_no_increase_is_recorded(): void
    {
        $insurer = Insurer::create(['name' => 'Tariff Health', 'code' => 'TAR', 'active' => true, 'patient_pays_difference' => false, 'shortfall_action' => 'bill_patient']);
        InsurerCoverageRule::create(['insurer_id' => $insurer->id, 'category_id' => $this->frames->id, 'coverage_type' => 'percent', 'coverage_value' => 100, 'tariff_price' => 180]);
        $patient = $this->patient(['insurer_id' => $insurer->id, 'insurance_member_id' => 'TAR-1']);

        $till = Livewire::test(POSComponent::class)->call('selectPatient', $patient->id)
            ->call('addToCart', $this->frame->id)
            ->call('raisePrice', (string) $this->frame->id, 50)
            ->assertSet('totalAmount', 180.0)->assertSee('Insurer tariff price applies');

        $sale = $this->pay($till, 0.01);
        $line = $sale->items()->sole();
        $this->assertSame([180.0, 180.0, 0.0, null], [(float) $line->selling_price, (float) $line->list_price, (float) $line->price_increase, $line->price_raised_by]);
    }

    public function test_categories_the_owner_left_off_cannot_be_raised_even_by_editing_the_cart(): void
    {
        $till = Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)
            ->call('addToCart', $this->consult->id)
            ->assertDontSeeHtml("\$wire.raisePrice(")
            ->call('raisePrice', (string) $this->consult->id, 20)
            ->assertSet('totalAmount', 50.0);

        // The cart is browser state: a forged increase counts for nothing.
        $till->set('cart.'.$this->consult->id.'.price_increase', 99)->call('updateQuantity', (string) $this->consult->id, 1)
            ->assertSet('totalAmount', 50.0);
        $this->assertSame(0.0, (float) $this->pay($till, 50)->items()->sole()->price_increase);
    }

    public function test_without_the_add_on_or_the_permission_nobody_raises_prices(): void
    {
        $this->subscribe(['clinical']);
        Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)
            ->call('addToCart', $this->frame->id)->assertDontSeeHtml("\$wire.raisePrice(")
            ->call('raisePrice', (string) $this->frame->id, 50)->assertSet('totalAmount', 200.0);

        $this->subscribe(['clinical', Feature::POS_PRICE_INCREASE]);
        $doctor = $this->member('Doctor');
        $this->actAs($doctor);
        $this->assertFalse(\App\Support\Access\Access::can('pos.raise_price'));
        $this->assertTrue(\App\Support\Access\RoleMap::grants(['Cashier'], 'pos.raise_price'));
        $this->assertTrue(\App\Support\Access\RoleMap::grants(['Manager'], 'pos.raise_price'));
    }

    public function test_a_raise_drops_an_applied_discount_and_payments_typed_so_far(): void
    {
        $till = Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)
            ->call('addToCart', $this->frame->id)
            ->set('newPaymentMethod', 'cash')->set('newPaymentAmount', 200)->call('addPayment')
            ->call('raisePrice', (string) $this->frame->id, 25)
            ->assertSet('payments', [])->assertSet('newPaymentAmount', 225.0)
            ->call('raisePrice', (string) $this->frame->id, 0)
            ->assertSet('totalAmount', 200.0)->assertDontSee('List 200.00');
    }

    public function test_only_the_owner_switches_a_category_on_and_it_is_audited(): void
    {
        Livewire::test(CategoryComponent::class)->call('editCategoryModal', $this->services->id)
            ->assertSee('Raise price at the till')
            ->set('state.price_increase', true)->call('updateCategory');
        $this->assertFalse($this->services->fresh()->price_increase);

        $this->actAs($this->member('Super Admin'));
        Livewire::test(CategoryComponent::class)->call('editCategoryModal', $this->services->id)
            ->set('state.price_increase', true)->call('updateCategory')->assertHasNoErrors()
            ->assertSee('Price can be raised');
        $this->assertTrue($this->services->fresh()->price_increase);
        $this->assertDatabaseHas('audit_trails', ['event' => 'category.price_increase']);

        $this->subscribe(['clinical']);
        Livewire::test(CategoryComponent::class)->call('editCategoryModal', $this->services->id)->assertDontSee('Raise price at the till');
    }

    public function test_the_report_and_the_owner_email_show_the_increases(): void
    {
        $insurer = Insurer::create(['name' => 'Acacia Health', 'code' => 'ACA', 'active' => true, 'patient_pays_difference' => true, 'shortfall_action' => 'bill_patient']);
        InsurerCoverageRule::create(['insurer_id' => $insurer->id, 'category_id' => $this->frames->id, 'coverage_type' => 'percent', 'coverage_value' => 50]);

        $this->pay(Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)
            ->call('addToCart', $this->frame->id)->call('raisePrice', (string) $this->frame->id, 40, 'Rush job'), 240);
        $this->pay(Livewire::test(POSComponent::class)->call('selectPatient', $this->patient(['insurer_id' => $insurer->id, 'insurance_member_id' => 'A-9'])->id)
            ->call('addToCart', $this->frame->id)->call('raisePrice', (string) $this->frame->id, 60), 130);
        $this->pay(Livewire::test(POSComponent::class)->call('selectPatient', $this->patient()->id)->call('addToCart', $this->consult->id), 50);

        $this->actAs($this->member('Super Admin'));
        $this->get(route('admin.price-increases'))->assertOk()->assertSee('Price increases');

        Livewire::test(PriceIncreasesComponent::class)
            ->assertSee('Rush job')->assertSee('Acacia Health')->assertSee('Cash')->assertDontSee('Eye Test')
            ->assertSee('100.00')
            ->set('payer', 'insurer:'.$insurer->id)->assertDontSee('Rush job')->assertSee('60.00')
            ->set('payer', '')->call('exportCsv')->assertFileDownloaded();

        $figures = (new \ReflectionMethod(OwnerSummaryService::class, 'figures'))
            ->invoke(app(OwnerSummaryService::class), now()->startOfDay(), now()->startOfDay(), true, false, false);
        $this->assertSame([100.0, 2], [$figures['priceIncreases'], $figures['priceIncreaseLines']]);
    }

    public function test_the_report_page_needs_the_add_on(): void
    {
        $this->actAs($this->member('Super Admin'));
        $this->subscribe(['clinical']);
        $this->get(route('admin.price-increases'))->assertStatus(403);
    }
}
