<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashierPatientClearance;
use App\Models\Category;
use App\Models\Clinic;
use App\Models\Consultations;
use App\Models\LensOrder;
use App\Models\OpticalPartnerClinic;
use App\Models\Patient;
use App\Models\Product;
use App\Models\Refractions;
use App\Models\SaleItem;
use App\Models\Sales;
use App\Models\User;
use App\Services\Inventory\BranchInventoryService;
use App\Services\Optical\InHouseSpectacleOrderService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/** 10 Dec 2026: in-house glasses are ordered when the till takes payment, and start in the lab when the clinic makes them. */
class InHouseSpectacleOrderTest extends TestCase
{
    use RefreshDatabase, GivesClinicsAccess;

    private User $user;
    private Clinic $clinic;
    private Branch $branch;
    private Product $frame;
    private Product $lens;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.enabled' => true]);
        $this->user = User::factory()->create();
        $this->clinic = $this->activeClinic(['name' => 'In House', 'slug' => 'in-house', 'status' => 'active']);
        $this->branch = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->clinic->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $this->branch->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        app(TenantContext::class)->set($this->user, $this->clinic, $this->branch, [$this->branch->id]);
        $this->actingAs($this->user);

        $frames = Category::create(['user_id' => $this->user->id, 'name' => 'Frames']);
        $lenses = Category::create(['user_id' => $this->user->id, 'name' => 'Lenses']);
        $this->frame = Product::create(['user_id' => $this->user->id, 'name' => 'Diamond Frame A', 'category_id' => $frames->id, 'quantity' => 5, 'cost_price' => 200, 'selling_price' => 800]);
        $this->lens = Product::create(['user_id' => $this->user->id, 'name' => 'Blue Block Lenses', 'category_id' => $lenses->id, 'quantity' => 5, 'cost_price' => 100, 'selling_price' => 500]);
    }

    /** A dispensing refraction whose POS sale sold the given products (stock already deducted, as POS checkout does). */
    private function refractionSoldAtPos(array $soldProducts): Refractions
    {
        $patient = Patient::createWithGeneratedPxNumber([
            'user_id' => $this->user->id, 'name' => 'Zedekiah Azinogo', 'contact' => '0240000001', 'gender' => 'Male',
        ]);
        $clearance = CashierPatientClearance::create([
            'user_id' => $this->user->id, 'patient_id' => $patient->id,
            'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid',
        ]);
        $consultation = Consultations::create([
            'user_id' => $this->user->id, 'patient_id' => $patient->id,
            'clearance_id' => $clearance->id, 'chiefComplaint' => 'Blurred vision',
        ]);
        $refraction = Refractions::create([
            'user_id' => $this->user->id, 'consultation_id' => $consultation->id,
            'refractionOD' => '-2.00', 'refractionOS' => '-1.75',
            'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'dispensing_required' => true, 'dispensing_authorized_at' => now(),
            'dispensing_authorized_by' => $this->user->id,
        ]);

        $total = collect($soldProducts)->sum(fn ($price) => $price);
        $sale = Sales::create([
            'user_id' => $this->user->id, 'patient_id' => $patient->id, 'consultation_id' => $consultation->id,
            'transaction_id' => 'POS-'.uniqid(), 'total_amount' => $total, 'amount_paid' => $total, 'payment_status' => 'paid',
        ]);
        foreach ($soldProducts as $productId => $price) {
            SaleItem::create([
                'sale_id' => $sale->id, 'product_id' => $productId, 'prescribed_quantity' => 0,
                'dispensed_quantity' => 1, 'selling_price' => $price, 'subtotal' => $price,
            ]);
            app(BranchInventoryService::class)->decrease($productId, 1);
        }

        return $refraction;
    }

    private function afterSale(Refractions $refraction): ?LensOrder
    {
        $sale = Sales::where('consultation_id', $refraction->consultation_id)->latest('id')->firstOrFail();

        return app(InHouseSpectacleOrderService::class)->afterSale($sale);
    }

    /** The clinic's plan without the optical suite (a clinic-only plan). */
    private function withoutOpticalShop(): void
    {
        \App\Models\ClinicSubscription::where('clinic_id', $this->clinic->id)->get()
            ->each(fn ($subscription) => $subscription->forceFill(['feature_snapshot' => ['spectacle_orders', 'pos', 'consultations']])->save());
        app()->forgetInstance(\App\Services\ClinicAccessService::class);
        $this->assertSame('outside', app(InHouseSpectacleOrderService::class)->where());
    }

    public function test_a_clinic_with_its_own_optical_shop_gets_the_order_in_the_lab_at_once(): void
    {
        $refraction = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        $order = $this->afterSale($refraction);

        $this->assertNotNull($order);
        $this->assertSame('In Lab', $order->status);
        $this->assertNotNull($order->sent_to_lab_at);
        $this->assertSame([$this->frame->id, $this->lens->id], [(int) $order->frame_product_id, (int) $order->lens_product_id]);
        $this->assertEquals([750, 550], [$order->frame_price, $order->lens_price]);
        $this->assertTrue($order->frame_stock_from_sale && $order->lens_stock_from_sale);
        $this->assertSame(now()->addDays(7)->toDateString(), \Illuminate\Support\Carbon::parse($order->pickUpDate)->toDateString());
        // The till already took the stock.
        $this->assertSame([4, 4], [app(BranchInventoryService::class)->quantity($this->frame), app(BranchInventoryService::class)->quantity($this->lens)]);

        // A second payment on the visit (the balance) makes no second order.
        $this->assertNull($this->afterSale($refraction));
        $this->assertSame(1, LensOrder::where('refraction_id', $refraction->id)->count());
    }

    public function test_a_lens_without_a_frame_waits_at_to_order(): void
    {
        $refraction = $this->refractionSoldAtPos([$this->lens->id => 550]);
        $this->assertNull($this->afterSale($refraction));
        $this->assertSame('frame or lens not on the till sale', app(InHouseSpectacleOrderService::class)->blocker($refraction->fresh()));
        $this->assertFalse(LensOrder::where('refraction_id', $refraction->id)->exists());
    }

    public function test_a_clinic_only_branch_gets_a_pending_order_unless_it_works_with_optical_centres(): void
    {
        $this->withoutOpticalShop();
        $first = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        $this->assertSame('Pending', $this->afterSale($first)->status);

        // Linked to an optical centre: Reception decides (in-house or Send to Optical), so nothing is made.
        $centre = $this->activeClinic(['name' => 'Centre', 'slug' => 'centre', 'status' => 'active']);
        OpticalPartnerClinic::withoutGlobalScopes()->forceCreate(['clinic_id' => $centre->id, 'name' => 'In House', 'linked_clinic_id' => $this->clinic->id, 'link_status' => 'active', 'is_active' => true]);
        $second = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        $this->assertNull($this->afterSale($second));
        $this->assertSame('may go to a linked optical centre', app(InHouseSpectacleOrderService::class)->blocker($second->fresh()));
    }

    public function test_a_branch_that_sends_to_the_clinics_lab_branch_sends_it_there(): void
    {
        $lab = $this->clinic->branches()->create(['code' => 'LAB', 'name' => 'Accra', 'is_default' => false, 'is_active' => true, 'is_lab' => true]);
        $refraction = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        $order = $this->afterSale($refraction);

        $this->assertSame(['In Lab', $lab->id, 'sent'], [$order->status, (int) $order->lab_branch_id, $order->branch_lab_status]);
    }

    public function test_reception_create_starts_in_the_lab_in_its_own_shop(): void
    {
        $refraction = $this->refractionSoldAtPos([$this->frame->id => 750]);
        \Livewire\Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)
            ->call('openOrderModal', $refraction->id)->set('selectedLensId', $this->lens->id)->call('createOrder')->assertHasNoErrors();
        $this->assertSame('In Lab', LensOrder::where('refraction_id', $refraction->id)->value('status'));
    }

    public function test_collected_with_a_balance_takes_it_prints_the_receipt_and_hands_over_in_one_dialog(): void
    {
        $refraction = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        $sale = Sales::where('consultation_id', $refraction->consultation_id)->firstOrFail();
        $sale->forceFill(['amount_paid' => 500, 'payment_status' => 'partial'])->save();
        $order = $this->afterSale($refraction);
        $order->forceFill(['status' => 'Ready'])->save();

        // Reception (Secretary) takes payments; staff without the till get the old message.
        \Livewire\Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('updateStatus', $order->id, 'Collected')
            ->assertSet('balanceOrderId', null)->assertDispatched('notify', type: 'error');
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Secretary', 'guard_name' => 'web']);
        $this->user->assignRole('Secretary');

        $page = \Livewire\Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)
            ->call('updateStatus', $order->id, 'Collected')
            ->assertSet('balanceOrderId', $order->id)
            ->assertSee('Take the balance first')->assertSee('800.00');
        $this->assertSame('Ready', $order->fresh()->status);

        // Not now: nothing taken, still Ready.
        $page->call('closeBalance')->assertSet('balanceOrderId', null);
        $this->assertSame(0, \App\Models\PaymentTransaction::where('sale_id', $sale->id)->count());

        $page->call('updateStatus', $order->id, 'Collected')->set('balanceMethod', 'cash')->set('balanceNotes', 'Paid at pickup')
            ->call('takeBalanceAndCollect')->assertHasNoErrors()
            ->assertDispatched('print-released-receipt')->assertSet('balanceOrderId', null);

        $this->assertSame(['paid', 1300.0], [$sale->fresh()->payment_status, (float) $sale->fresh()->amount_paid]);
        $payment = \App\Models\PaymentTransaction::where('sale_id', $sale->id)->sole();
        $this->assertSame([800.0, 'cash', 'Paid at pickup'], [(float) $payment->amount, $payment->payment_method, $payment->notes]);
        $this->assertSame('Collected', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->collected_at);
    }

    public function test_bulk_collected_never_takes_money(): void
    {
        $refraction = $this->refractionSoldAtPos([$this->frame->id => 750, $this->lens->id => 550]);
        Sales::where('consultation_id', $refraction->consultation_id)->update(['amount_paid' => 500, 'payment_status' => 'partial']);
        $order = $this->afterSale($refraction);
        $order->forceFill(['status' => 'Ready'])->save();

        \Livewire\Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)
            ->call('togglePick', $refraction->id)->set('bulkStatus', 'Collected')->call('bulkUpdateStatus')
            ->assertSet('balanceOrderId', null);
        $this->assertSame('Ready', $order->fresh()->status);
        $this->assertSame(0, \App\Models\PaymentTransaction::count());
    }
}
