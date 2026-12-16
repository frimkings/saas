<?php

namespace Tests\Feature;

use App\Http\Controllers\DiscountApprovalNoticeController;
use App\Livewire\POSComponent;
use App\Models\{Branch, Category, Clinic, ClinicSubscription, DiscountApprovalRequest, Patient, Product, Sales, SubscriptionPlan, User};
use App\Support\Feature;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Gaps found in the Advanced Eye Care review (2026-12-15): an old walk-in approval blocked new
 * requests, approvals did not record prices raised at the till, and "180%" counted as 100%.
 */
class DiscountApprovalGapsTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;
    private Branch $branch;
    private User $desk;
    private User $manager;
    private Product $frame;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true]);
        $this->clinic = Clinic::create(['name' => 'Gap Clinic', 'slug' => 'gap-clinic', 'deployment_mode' => 'hosted']);
        $this->branch = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $features = ['clinical', Feature::POS_PRICE_INCREASE, Feature::DISCOUNTS, Feature::APPROVALS];
        $plan = SubscriptionPlan::create(['name' => 'Plan '.uniqid(), 'code' => 'plan-'.uniqid(), 'included_branches' => 1, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => $features, 'base_price' => 10, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $this->clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth(), 'feature_snapshot' => $features]);
        \App\Services\LicenseService::clearCache();

        $this->desk = $this->member('Secretary');
        $this->manager = $this->member('Manager');
        $this->actAs($this->desk);
        \App\Models\Setting::getSettings();

        $frames = Category::create(['user_id' => $this->desk->id, 'name' => 'Frames', 'type' => 'frame', 'price_increase' => true]);
        $this->frame = Product::factory()->create(['user_id' => $this->desk->id, 'category_id' => $frames->id, 'name' => 'HF', 'quantity' => 10, 'cost_price' => 80, 'selling_price' => 200]);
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

    private function walkInTill()
    {
        return Livewire::test(POSComponent::class)
            ->call('selectDirectPurchaseMode')->set('directCustomerName', 'Walk-in Kofi')
            ->call('addToCart', $this->frame->id);
    }

    private function managerApproves(int $requestId): void
    {
        $this->actAs($this->manager);
        $response = (new DiscountApprovalNoticeController())->approve(Request::create('/', 'POST'), DiscountApprovalRequest::findOrFail($requestId));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->actAs($this->desk);
    }

    public function test_a_percentage_over_100_is_refused_not_turned_into_the_whole_bill(): void
    {
        $this->walkInTill()
            ->set('discountType', 'percentage')->set('discountValue', 180)
            ->assertSet('discountAmount', 0)->assertSet('finalAmount', 200.0)
            ->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'cannot be more than 100%'))
            ->call('requestDiscountApproval');

        $this->assertSame(0, DiscountApprovalRequest::count());

        // 100% itself is still a valid (approved) discount.
        $this->walkInTill()->set('discountType', 'percentage')->set('discountValue', 100)->assertSet('discountAmount', 200.0);
    }

    public function test_an_old_walk_in_approval_no_longer_blocks_a_new_request_and_stays_on_record(): void
    {
        $old = DiscountApprovalRequest::create([
            'cashier_id' => $this->desk->id, 'patient_id' => null, 'discount_type' => 'fixed', 'discount_value' => 80,
            'discount_amount' => 80, 'gross_amount' => 200, 'final_amount' => 120, 'status' => DiscountApprovalRequest::STATUS_APPROVED,
            'approved_by' => $this->manager->id, 'approved_at' => now()->subDays(13),
            'cart_snapshot' => [['product_id' => $this->frame->id, 'name' => 'HF', 'quantity' => 1, 'price' => 200, 'subtotal' => 200, 'cart_id' => null]],
        ]);
        $old->forceFill(['created_at' => now()->subDays(13)])->save();

        $till = $this->walkInTill()->set('discountType', 'fixed')->set('discountValue', 30)->call('requestDiscountApproval');

        $new = DiscountApprovalRequest::where('status', DiscountApprovalRequest::STATUS_PENDING)->sole();
        $this->assertNotSame($old->id, $new->id);
        $till->assertSet('pendingDiscountApprovalId', $new->id)->assertSet('discountApproved', false);
        $this->assertSame(DiscountApprovalRequest::STATUS_APPROVED, $old->fresh()->status, 'The unused approval is kept, not deleted.');

        // And it is not offered in the till's approved list any more.
        $till->call('applyApprovedDiscount', $old->id)->assertSet('discountApproved', false);
    }

    public function test_the_approval_records_the_raised_price_and_a_new_raise_needs_a_new_approval(): void
    {
        $till = $this->walkInTill()
            ->call('raisePrice', (string) $this->frame->id, 50, 'Supplier price')
            ->set('discountType', 'fixed')->set('discountValue', 20)
            ->call('requestDiscountApproval');

        $first = DiscountApprovalRequest::findOrFail($till->get('pendingDiscountApprovalId'));
        $line = $first->cart_snapshot[0];
        $this->assertSame([200.0, 50.0, 250.0, 'Supplier price'], [(float) $line['price'], (float) $line['price_increase'], (float) $line['charged_price'], $line['price_increase_reason']]);
        $this->assertSame(50.0, $first->priceIncreaseTotal());
        $this->assertEquals(250.0, (float) $first->gross_amount);

        // The approver sees the raise: on the pop-up and on the approvals page.
        $this->actAs($this->manager);
        $this->assertSame('50.00', (new DiscountApprovalNoticeController())->pendingNotice()['price_increase'] ?? null);
        Livewire::test(\App\Livewire\Admin\DiscountApprovalsComponent::class)
            ->assertSee('price raised')->assertSee('200.00 → 250.00')->assertSee('50.00 raised at the till');
        $this->actAs($this->desk);
        $this->managerApproves($first->id);
        $till->call('checkDiscountApprovalStatus')->assertSet('discountApproved', true);

        // Raised again after approval: the old approval does not carry over to the new price.
        $till->call('raisePrice', (string) $this->frame->id, 80)->assertSet('discountApproved', false)
            ->set('discountValue', 20)->call('requestDiscountApproval');
        $this->assertSame(DiscountApprovalRequest::STATUS_REJECTED, $first->fresh()->status);
        $this->assertStringContainsString('Replaced by a new request', $first->fresh()->notes);
        $second = DiscountApprovalRequest::findOrFail($till->get('pendingDiscountApprovalId'));
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(80.0, $second->priceIncreaseTotal());

        $this->managerApproves($second->id);
        $till->call('checkDiscountApprovalStatus')->assertSet('discountApproved', true)
            ->set('newPaymentMethod', 'cash')->set('newPaymentAmount', 260)->call('addPayment');
        $key = $till->get('checkoutIdempotencyKey');
        $till->call('checkout')->assertHasNoErrors();

        $sale = Sales::where('idempotency_key', $key)->firstOrFail();
        // 200 + 80 raised = 280, less the approved 20.
        $this->assertSame([260.0, 20.0, 260.0], [(float) $sale->total_amount, (float) $sale->discount_amount, (float) $sale->amount_paid]);
        $this->assertEquals(80.0, (float) $sale->items()->sole()->price_increase);
        $this->assertSame(DiscountApprovalRequest::STATUS_USED, $second->fresh()->status);
    }

    public function test_checkout_refuses_an_approval_when_the_raise_on_the_till_differs(): void
    {
        $till = $this->walkInTill()
            ->call('raisePrice', (string) $this->frame->id, 50)
            ->set('discountType', 'fixed')->set('discountValue', 20)
            ->call('requestDiscountApproval');
        $this->managerApproves($till->get('pendingDiscountApprovalId'));
        $till->call('checkDiscountApprovalStatus')->assertSet('discountApproved', true);

        // The cart is browser state: a changed raise that skipped raisePrice() is caught at checkout.
        $till->set('cart.'.$this->frame->id.'.price_increase', 150)
            ->set('newPaymentMethod', 'cash')->set('newPaymentAmount', 330)->call('addPayment')
            ->call('checkout')
            ->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'no longer valid'));

        $this->assertSame(0, Sales::count());
    }

    /** The Bright Mensah case (2026-12-15): a registered patient billed at the till, no doctor's lines. */
    public function test_a_registered_patients_till_bill_reaches_the_manager_and_sells_at_the_approved_price(): void
    {
        $lenses = Category::create(['user_id' => $this->desk->id, 'name' => 'Lenses', 'type' => 'lens', 'price_increase' => true]);
        $lens = Product::factory()->create(['user_id' => $this->desk->id, 'category_id' => $lenses->id, 'name' => 'Single Distance Blueblock Photochromic', 'quantity' => 10, 'cost_price' => 200, 'selling_price' => 780]);
        $this->frame->update(['selling_price' => 680]);
        // As at Advanced Eye Care: the owner lets the front desk add lenses (Settings → Prescribing).
        \App\Models\Setting::getSettings()->update(['desk_adds_rx_items' => true]);
        \App\Models\Setting::forgetCached();
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => $this->desk->id, 'name' => 'Bright Mensah', 'contact' => '0244868990', 'gender' => 'Male']);

        $till = Livewire::test(POSComponent::class)->call('selectPatient', $patient->id)
            ->call('addToCart', $this->frame->id)->call('updateQuantity', (string) $this->frame->id, 2)
            ->call('addToCart', $lens->id)
            ->call('raisePrice', (string) $lens->id, 300)
            ->set('discountType', 'fixed')->set('discountValue', 680)
            ->assertSet('totalAmount', 2440.0)->assertSet('finalAmount', 1760.0)
            ->call('requestDiscountApproval');
        $requestId = $till->get('pendingDiscountApprovalId');
        $this->assertNotNull($requestId);

        // The Manager's pop-up and approvals page see it (they used to delete it as "already sold").
        $this->actAs($this->manager);
        $this->assertSame($requestId, (new DiscountApprovalNoticeController())->pendingNotice()['id'] ?? null);
        Livewire::test(\App\Livewire\Admin\DiscountApprovalsComponent::class)
            ->assertSee('Bright Mensah')->assertSee('300.00 raised at the till')
            ->call('approveRequest', $requestId);
        $this->assertSame(DiscountApprovalRequest::STATUS_APPROVED, DiscountApprovalRequest::findOrFail($requestId)->status);

        $this->actAs($this->desk);
        // The payment box follows the discounted bill (it was filled with 2,440 before the discount).
        $till->call('checkDiscountApprovalStatus')->assertSet('discountApproved', true)->assertSet('amountDue', 1760.0)
            ->assertSet('newPaymentAmount', 1760.0)
            ->set('newPaymentMethod', 'cash')->call('addPayment')->assertSet('change', 0);
        $key = $till->get('checkoutIdempotencyKey');
        $till->call('checkout')->assertHasNoErrors();

        $sale = Sales::where('idempotency_key', $key)->firstOrFail();
        $this->assertSame([1760.0, 680.0, 1760.0, (int) $this->manager->id],
            [(float) $sale->total_amount, (float) $sale->discount_amount, (float) $sale->amount_paid, (int) $sale->discount_approved_by]);
        $this->assertSame(DiscountApprovalRequest::STATUS_USED, DiscountApprovalRequest::findOrFail($requestId)->status);
    }

    public function test_the_payment_box_follows_the_discount_unless_the_cashier_typed_a_figure(): void
    {
        $this->actAs($this->manager);
        $till = $this->walkInTill()->set('newPaymentAmount', 200)
            ->set('discountType', 'fixed')->set('discountValue', 30)
            ->assertSet('newPaymentAmount', 170.0);

        $till->set('newPaymentAmount', 500)->set('discountValue', 40)->assertSet('newPaymentAmount', 500);
    }

    public function test_applying_an_approved_walk_in_discount_puts_back_the_raised_price(): void
    {
        $till = $this->walkInTill()
            ->call('raisePrice', (string) $this->frame->id, 50)
            ->set('discountType', 'fixed')->set('discountValue', 20)
            ->call('requestDiscountApproval');
        $requestId = $till->get('pendingDiscountApprovalId');
        $this->managerApproves($requestId);

        // A fresh till (the cashier came back later): the approved discount brings its raise with it.
        Livewire::test(POSComponent::class)
            ->call('selectDirectPurchaseMode')->set('directCustomerName', 'Walk-in Kofi')
            ->call('applyApprovedDiscount', $requestId)
            ->assertSet('discountApproved', true)
            ->assertSet('totalAmount', 250.0)->assertSet('discountAmount', 20.0)->assertSet('finalAmount', 230.0);
    }
}
