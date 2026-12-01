<?php

namespace Tests\Feature;

use App\Livewire\Admin\BranchManagementComponent;
use App\Livewire\Optical\OpticalLabWorkbenchComponent;
use App\Livewire\Secretary\SpectaclesComponent;
use App\Models\{AppNotification, Branch, CashierPatientClearance, ClinicSubscription, Consultations, LensOrder, Patient, Refractions};
use App\Services\Optical\BranchLabService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** 30 Nov 2026: a branch without a lab (Kumasi) sends spectacle orders to the clinic's lab branch (Accra). */
class BranchLabTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private Branch $lab;

    /** Owner of a clinic with optical, at Main (no lab), with a second branch "Accra" that has one. */
    private function clinicWithLabBranch(bool $optical = true): void
    {
        $owner = $this->ownerOn('clinic-pro');
        if ($optical) {
            $subscription = ClinicSubscription::where('clinic_id', $this->clinic->id)->firstOrFail();
            $subscription->update(['feature_snapshot' => array_values(array_unique([...(array) $subscription->feature_snapshot, 'optical']))]);
        }
        $this->lab = $this->clinic->branches()->create(['code' => 'ACC', 'name' => 'Accra', 'is_default' => false, 'is_active' => true]);
        $this->lab->users()->attach($owner->id, ['status' => 'active', 'is_default' => false]);
        DB::table('branch_user_role')->insert(['branch_id' => $this->lab->id, 'user_id' => $owner->id,
            'role_id' => Role::findByName('Super Admin')->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->at($this->branch);
    }

    private function at(Branch $branch): void
    {
        app(TenantContext::class)->set(auth()->user(), $this->clinic, $branch, [$this->branch->id, $this->lab->id]);
    }

    /** A Pending order at Main for a refraction. */
    private function pendingOrder(string $orderId = 'ORD-BL1'): LensOrder
    {
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Ama Kumasi', 'contact' => '0247771111', 'gender' => 'Female']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Glasses']);
        $refraction = Refractions::create(['user_id' => auth()->id(), 'consultation_id' => $consultation->id, 'refractionOD' => '-1.25/-0.50x180', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'pd' => 62, 'lensType' => 'Single vision', 'dispensing_required' => true, 'dispensing_authorized_at' => now(),
            'subjective_od_sphere' => 0.25, 'subjective_od_cylinder' => 0, 'subjective_os_sphere' => 0.25, 'subjective_os_cylinder' => 0]);

        return LensOrder::create(['user_id' => auth()->id(), 'refraction_id' => $refraction->id, 'order_id' => $orderId, 'status' => 'Pending',
            'frame_model_number' => 'RB-2140', 'frame_price' => 300, 'lens_price' => 100, 'pickUpDate' => now()->addWeek()->toDateString()]);
    }

    public function test_the_owner_marks_the_lab_branch_only_with_optical_and_not_while_it_holds_jobs(): void
    {
        $this->clinicWithLabBranch();
        Livewire::test(BranchManagementComponent::class)->assertSee('Optical lab')->call('toggleLab', $this->lab->id);
        $this->assertTrue($this->lab->fresh()->is_lab);

        $order = $this->pendingOrder();
        app(BranchLabService::class)->send($order, $this->lab->id, auth()->user());
        Livewire::test(BranchManagementComponent::class)->call('toggleLab', $this->lab->id);
        $this->assertTrue($this->lab->fresh()->is_lab, 'a lab holding jobs stays on');
    }

    public function test_without_optical_there_is_no_lab_switch(): void
    {
        $this->clinicWithLabBranch(optical: false);
        Livewire::test(BranchManagementComponent::class)->assertDontSee('Optical lab')->call('toggleLab', $this->lab->id)->assertForbidden();
    }

    public function test_kumasi_sends_an_order_to_the_accra_lab_and_gets_it_back(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $optician = $this->staff('Secretary'); // at Main; a Secretary there is told when the glasses come back
        Role::findOrCreate('Optician', 'web');
        $order = $this->pendingOrder();

        // Main: the order offers the Accra lab and goes there.
        $page = Livewire::test(SpectaclesComponent::class)->call('selectRefraction', $order->refraction_id)
            ->assertSee('Make it at the Accra lab')->assertSee('Send to Accra lab')
            ->call('sendToBranchLab', $order->id, $this->lab->id)->assertHasNoErrors();
        $order->refresh();
        $this->assertSame(['In Lab', $this->lab->id, 'sent', $this->branch->id], [$order->status, (int) $order->lab_branch_id, $order->branch_lab_status, (int) $order->branch_id]);
        $this->assertStringContainsString('Sent to the Accra lab', $order->notes);
        $page->assertSee('Sent to the Accra lab · waiting');

        // Not Ready while it is still at the lab.
        $page->call('updateStatus', $order->id, 'Ready');
        $this->assertSame('In Lab', $order->fresh()->status);

        // Accra: the job is on the workbench under From other branches, with the prescription.
        $this->at($this->lab);
        $bench = Livewire::test(OpticalLabWorkbenchComponent::class)->assertSee('From other branches')->assertSee('ORD-BL1')
            ->assertSee('from Main')->assertSee('-1.25/-0.50x180')->assertSee('Ama Kumasi')
            ->call('startBranchJob', $order->id);
        $this->assertSame('bench', LensOrder::withoutGlobalScope('branch')->find($order->id)->branch_lab_status);
        $bench->call('sendBackBranchJob', $order->id)->assertSee('Nothing to make for other branches right now.');
        $back = LensOrder::withoutGlobalScope('branch')->find($order->id);
        $this->assertSame(['returned', 'In Lab'], [$back->branch_lab_status, $back->status]);
        $this->assertNotNull($back->branch_lab_returned_at);
        // Main's front desk is told, on Main.
        $told = AppNotification::withoutGlobalScopes()->where('user_id', $optician->id)->where('type', 'branch_lab_returned')->first();
        $this->assertNotNull($told);
        $this->assertSame($this->branch->id, (int) $told->branch_id);

        // Main: arrived, marked Ready as usual.
        $this->at($this->branch);
        Livewire::test(SpectaclesComponent::class)->call('selectRefraction', $order->refraction_id)->assertSee('Back from the Accra lab')
            ->call('updateStatus', $order->id, 'Ready');
        $this->assertSame(['Ready', 'returned'], [$order->fresh()->status, $order->fresh()->branch_lab_status]);
    }

    public function test_the_lab_is_told_and_an_order_can_be_called_back_until_started(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        Role::findOrCreate('Optician', 'web');
        $optician = \App\Models\User::factory()->create();
        $optician->assignRole('Optician');
        $this->clinic->users()->attach($optician->id, ['status' => 'active', 'is_default' => true, 'clinic_role' => 'Optician']);
        $this->lab->users()->attach($optician->id, ['status' => 'active', 'is_default' => true]);
        DB::table('branch_user_role')->insert(['branch_id' => $this->lab->id, 'user_id' => $optician->id, 'role_id' => Role::findByName('Optician')->id, 'created_at' => now(), 'updated_at' => now()]);

        $order = $this->pendingOrder();
        $service = app(BranchLabService::class);
        $service->send($order, $this->lab->id, auth()->user(), 'Anti-glare please');
        $this->assertSame($this->lab->id, (int) AppNotification::withoutGlobalScopes()->where('user_id', $optician->id)->where('type', 'branch_lab_job')->value('branch_id'));

        Livewire::test(SpectaclesComponent::class)->call('selectRefraction', $order->refraction_id)->assertSee('Call it back')
            ->call('recallFromBranchLab', $order->id);
        $order->refresh();
        $this->assertSame(['Pending', null, null], [$order->status, $order->lab_branch_id, $order->branch_lab_status]);

        // Once Accra starts it, it can't be called back.
        $service->send($order, $this->lab->id, auth()->user());
        $this->at($this->lab);
        Livewire::test(OpticalLabWorkbenchComponent::class)->assertSee('Anti-glare please')->call('startBranchJob', $order->id);
        $this->at($this->branch);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->recall($order->fresh(), auth()->user());
    }

    public function test_only_a_branch_marked_as_lab_and_only_a_pending_order(): void
    {
        $this->clinicWithLabBranch();
        $order = $this->pendingOrder();
        $service = app(BranchLabService::class);
        Livewire::test(SpectaclesComponent::class)->call('selectRefraction', $order->refraction_id)->assertDontSee('Make it at the');

        try {
            $service->send($order, $this->lab->id, auth()->user());
            $this->fail('Accra is not a lab yet.');
        } catch (\Illuminate\Validation\ValidationException) {}

        $this->lab->update(['is_lab' => true]);
        $order->update(['status' => 'Ready']);
        try {
            $service->send($order, $this->lab->id, auth()->user());
            $this->fail('A Ready order does not go to the lab.');
        } catch (\Illuminate\Validation\ValidationException) {}

        // A cancelled job leaves the lab's list.
        $order->update(['status' => 'Pending']);
        $service->send($order, $this->lab->id, auth()->user());
        $order->update(['status' => 'Cancelled']);
        $this->at($this->lab);
        Livewire::test(OpticalLabWorkbenchComponent::class)->assertDontSee('ORD-BL1');
    }

    /** +0.25 single vision lenses on the Accra lab's shelf. */
    private function accraLensStock(int $shelf): \App\Models\OpticalProduct
    {
        $this->at($this->lab);
        $lens = app(\App\Services\OpticalLensReceivingService::class)->receive(
            ['range' => 'Accra SV', 'design' => 'Single Vision', 'index' => '1.56', 'coating' => 'AR', 'diameter' => 65, 'sphere' => '0.25', 'power' => '0.00'],
            $shelf, ['unit_cost' => 10, 'unit_price' => 30]);
        $this->at($this->branch);

        return $lens;
    }

    private function accraShelf(\App\Models\OpticalProduct $lens): int
    {
        return (int) \App\Models\OpticalProductStock::withoutGlobalScope('branch')->where('branch_id', $this->lab->id)->where('optical_product_id', $lens->id)->value('quantity');
    }

    private function lensLines(LensOrder $order)
    {
        return \App\Models\OpticalOrderLensLine::withoutGlobalScope('branch')->where('lens_order_id', $order->id)->orderBy('eye')->get();
    }

    public function test_kumasi_checks_accra_lenses_holds_a_pair_and_accra_uses_them(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $lens = $this->accraLensStock(3);
        $order = $this->pendingOrder();

        // Main sees the Accra shelf (Main has no lens stock of its own) and the pair is picked for it.
        $page = Livewire::test(SpectaclesComponent::class)->call('selectRefraction', $order->refraction_id)->assertSee('Check Accra lenses')
            ->call('checkBranchLabLenses', $order->id, $this->lab->id)->assertHasNoErrors()
            ->assertSee('Accra SV')->assertSee('In stock (3)');
        $this->assertNotSame('', $page->get('branchLabLensKey'));
        $page->call('sendToBranchLab', $order->id, $this->lab->id)->assertHasNoErrors();

        $lines = $this->lensLines($order);
        $this->assertSame(['held', 'held'], $lines->pluck('status')->all());
        $this->assertSame([$this->lab->id], $lines->pluck('branch_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertStringContainsString('Lenses: Accra SV', $order->fresh()->notes);
        $this->assertSame(3, $this->accraShelf($lens), 'held, not taken yet');

        // Another check now sees one free lens at Accra.
        $second = $this->pendingOrder('ORD-BL2');
        $this->assertSame(1, app(BranchLabService::class)->checkLenses($second, $this->lab->id)[0]['od']['free']);

        // Accra starts the job: the pair leaves Accra's shelf.
        $this->at($this->lab);
        Livewire::test(OpticalLabWorkbenchComponent::class)->assertSee('held in stock')->call('startBranchJob', $order->id);
        $this->assertSame(1, $this->accraShelf($lens));
        $this->assertSame(['consumed', 'consumed'], $this->lensLines($order)->pluck('status')->all());
    }

    public function test_the_create_dialog_sends_to_the_lab_branch_in_one_step(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $this->accraLensStock(2);
        $order = $this->pendingOrder();
        $refractionId = $order->refraction_id;
        $order->forceDelete(); // the refraction waits for its order again

        // A paid glasses bill for it.
        $category = \App\Models\Category::firstOrCreate(['name' => 'Frames'], ['type' => 'frame', 'user_id' => auth()->id()]);
        $lensCategory = \App\Models\Category::firstOrCreate(['name' => 'Lenses'], ['type' => 'lens', 'user_id' => auth()->id()]);
        $refraction = Refractions::with('consultation')->findOrFail($refractionId);
        $sale = \App\Models\Sales::create(['user_id' => auth()->id(), 'patient_id' => $refraction->consultation->patient_id, 'consultation_id' => $refraction->consultation_id,
            'transaction_id' => 'TXN-BL-1', 'business_line' => 'clinic', 'total_amount' => 500, 'amount_paid' => 500, 'payment_status' => 'paid', 'bill_status' => 'open']);
        foreach ([['Kumasi Frame', $category], ['SV Lens', $lensCategory]] as [$name, $cat]) {
            $product = \App\Models\Product::create(['user_id' => auth()->id(), 'name' => $name, 'category_id' => $cat->id, 'batch_number' => 'B-'.random_int(1000, 9999),
                'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYears(3)->toDateString(), 'quantity' => 5, 'cost_price' => 20, 'selling_price' => 250]);
            \App\Models\SaleItem::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 0, 'selling_price' => 250, 'subtotal' => 0]);
        }

        // Accra is already chosen, the outside-lab fields are gone, and the lens check works before the order exists.
        $page = Livewire::test(SpectaclesComponent::class)->call('openOrderModal', $refractionId)
            ->assertSet('makeAt', (string) $this->lab->id)->assertSee('Who makes the glasses?')->assertSee('Create and send to Accra lab')
            ->assertDontSee('Lab reference')
            ->call('checkLensesForNewOrder')->assertSee('In stock (2)');
        $this->assertNotSame('', $page->get('branchLabLensKey'));
        $page->call('createOrder')->assertHasNoErrors()->assertSet('showOrderModal', false);

        $created = LensOrder::where('refraction_id', $refractionId)->sole();
        $this->assertSame(['In Lab', $this->lab->id, 'sent'], [$created->status, (int) $created->lab_branch_id, $created->branch_lab_status]);
        $this->assertSame(['held', 'held'], $this->lensLines($created)->pluck('status')->all());

        // "Here, or an outside lab" brings the Lab fields back and makes a plain Pending order.
        $created->update(['status' => 'Cancelled']);
        app(BranchLabService::class)->releaseLenses($created);
        Livewire::test(SpectaclesComponent::class)->call('openOrderModal', $refractionId)
            ->set('makeAt', '')->assertSee('Lab reference')->assertSee('Create Order')->call('createOrder')->assertHasNoErrors();
        $plain = LensOrder::where('refraction_id', $refractionId)->where('status', '!=', 'Cancelled')->sole();
        $this->assertSame(['Pending', null], [$plain->status, $plain->lab_branch_id]);
    }

    public function test_held_lenses_go_back_when_the_order_is_called_back_or_cancelled(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $lens = $this->accraLensStock(2);
        $order = $this->pendingOrder();
        $service = app(BranchLabService::class);
        $pick = $service->checkLenses($order, $this->lab->id)[0];

        $service->send($order, $this->lab->id, auth()->user(), '', $pick['key'], $pick['split']);
        $service->recall($order->fresh(), auth()->user());
        $this->assertSame(0, $this->lensLines($order)->where('status', 'held')->count());
        $this->assertSame(2, $service->checkLenses($order->fresh(), $this->lab->id)[0]['od']['free']);

        $service->send($order->fresh(), $this->lab->id, auth()->user(), '', $pick['key'], $pick['split']);
        Livewire::test(SpectaclesComponent::class)->call('openCancelConfirm', $order->id)->set('cancelReason', 'Patient changed mind')->call('confirmCancelOrder');
        $this->assertSame('Cancelled', $order->fresh()->status);
        $this->assertSame(0, $this->lensLines($order)->where('status', 'held')->count());
        $this->assertSame(2, $this->accraShelf($lens));
    }

    public function test_the_lab_tracks_jobs_by_branch_and_the_owner_sees_them_on_all_branches(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $third = $this->clinic->branches()->create(['code' => 'TKD', 'name' => 'Takoradi', 'is_default' => false, 'is_active' => true]);
        $third->users()->attach(auth()->id(), ['status' => 'active', 'is_default' => false]);
        DB::table('branch_user_role')->insert(['branch_id' => $third->id, 'user_id' => auth()->id(), 'role_id' => Role::findByName('Super Admin')->id, 'created_at' => now(), 'updated_at' => now()]);
        $all = [$this->branch->id, $this->lab->id, $third->id];
        $service = app(BranchLabService::class);

        app(TenantContext::class)->set(auth()->user(), $this->clinic, $this->branch, $all);
        $service->send($this->pendingOrder('ORD-MAIN1'), $this->lab->id, auth()->user());
        $done = $this->pendingOrder('ORD-MAIN2');
        $service->send($done, $this->lab->id, auth()->user());
        app(TenantContext::class)->set(auth()->user(), $this->clinic, $third, $all);
        $service->send($this->pendingOrder('ORD-TKD1'), $this->lab->id, auth()->user());

        app(TenantContext::class)->set(auth()->user(), $this->clinic, $this->lab, $all);
        $service->sendBack(LensOrder::withoutGlobalScope('branch')->find($done->id), auth()->user());

        Livewire::test(OpticalLabWorkbenchComponent::class)
            ->assertSee('Takoradi')->assertSee('1 waiting · 0 on the bench · 1 sent back')
            ->assertSee('ORD-MAIN1')->assertSee('ORD-TKD1')->assertDontSee('ORD-MAIN2')
            ->set('branchJobFrom', (string) $third->id)->assertSee('ORD-TKD1')->assertDontSee('ORD-MAIN1')
            ->set('branchJobFrom', '')->call('setBranchJobView', 'done')->assertSee('ORD-MAIN2')->assertDontSee('ORD-TKD1');

        app(TenantContext::class)->set(auth()->user(), $this->clinic, $this->branch, $all);
        Livewire::test(\App\Livewire\Admin\BranchesOverviewComponent::class)
            ->assertSee('made at another branch')->assertSee('Takoradi');
    }
    public function test_a_branch_without_a_lab_has_no_lab_workbench_once_another_branch_is_the_lab(): void
    {
        $this->clinicWithLabBranch();
        // No lab branch marked yet: every branch keeps its workbench.
        $this->assertTrue(\App\Support\OpticalNavigation::allowed('optical.lab-workbench'));
        Livewire::test(OpticalLabWorkbenchComponent::class)->assertDontSee('has no optical lab');

        $this->lab->update(['is_lab' => true]);
        $this->assertFalse(\App\Support\OpticalNavigation::allowed('optical.lab-workbench'));
        Livewire::test(OpticalLabWorkbenchComponent::class)
            ->assertSee('has no optical lab')->assertSee('glasses are made at the Accra lab');

        $this->at($this->lab);
        $this->assertTrue(\App\Support\OpticalNavigation::allowed('optical.lab-workbench'));
        Livewire::test(OpticalLabWorkbenchComponent::class)->assertDontSee('has no optical lab');
    }
    public function test_the_optical_orders_page_shows_the_lab_branch_and_marks_it_ready_once_back(): void
    {
        $this->clinicWithLabBranch();
        $this->lab->update(['is_lab' => true]);
        $order = $this->pendingOrder('ORD-OPT1');
        $service = app(BranchLabService::class);
        $service->send($order, $this->lab->id, auth()->user());

        $page = Livewire::test(\App\Livewire\Optical\OpticalOrdersComponent::class)
            ->assertSee('Sent to the Accra lab · waiting')->assertDontSee('Mark ready');
        $this->assertNull(\App\Support\Optical\OrderPresenter::nextStep($order->fresh()));
        try {
            app(\App\Services\OpticalOrderWorkflowService::class)->transition($order->id, 'Ready');
            $this->fail('Ready while still at the lab');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Still at the Accra lab', collect($e->errors())->flatten()->first());
        }

        $this->at($this->lab);
        $service->sendBack(LensOrder::withoutGlobalScope('branch')->find($order->id), auth()->user());
        $this->at($this->branch);

        Livewire::test(\App\Livewire\Optical\OpticalOrdersComponent::class)
            ->assertSee('Back from the Accra lab')->assertSee('Mark ready')
            ->call('updateStatus', $order->id, 'Ready');
        $order->refresh();
        $this->assertSame('Ready', $order->status);
        $this->assertSame('returned', $order->branch_lab_status);
        $this->assertNotNull($order->ready_at);
    }
    public function test_a_clinic_branch_without_the_lab_has_no_optical_workspace(): void
    {
        $this->clinicWithLabBranch();
        $optical = fn () => array_key_exists('optical', \App\Support\NavigationWorkspace::available(auth()->user()));
        $this->assertTrue($optical(), 'no lab marked: unchanged');

        $this->lab->update(['is_lab' => true]);
        $this->assertFalse($optical());
        $request = \Illuminate\Http\Request::create('/optical/orders');
        $request->setUserResolver(fn () => auth()->user());
        $request->setRouteResolver(fn () => (new \Illuminate\Routing\Route('GET', 'optical/orders', []))->name('optical.orders'));
        $response = (new \App\Http\Middleware\EnsureOpticalAccess)->handle($request, fn () => response('optical page'));
        $this->assertTrue($response->isRedirect());
        $this->assertStringContainsString('has no optical shop', session('warning'));

        $this->at($this->lab);
        $this->assertTrue($optical());
        $this->assertSame('optical page', (new \App\Http\Middleware\EnsureOpticalAccess)->handle($request, fn () => response('optical page'))->getContent());
    }
}
