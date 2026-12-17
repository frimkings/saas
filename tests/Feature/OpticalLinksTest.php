<?php

namespace Tests\Feature;

use App\Livewire\Optical\IncomingRequestsComponent;
use App\Livewire\Optical\OpticalOrderCreateComponent;
use App\Livewire\Optical\PartnerClinicsComponent;
use App\Livewire\Secretary\OpticalCentresComponent;
use App\Livewire\Secretary\OpticalOwedComponent;
use App\Livewire\Secretary\SendToOpticalComponent;
use App\Livewire\Secretary\SentToOpticalComponent;
use App\Models\{Branch, CashierPatientClearance, Clinic, ClinicSubscription, Consultations, Expense, LensOrder, OpticalLinkInvite, OpticalLinkPayment, OpticalOrderRequest, OpticalPartnerClinic, OpticalPartnerPayment, Patient, Refractions, SubscriptionPlan, User};
use App\Services\OpticalLinks\OpticalLinkPaymentService;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Services\OpticalOrderWorkflowService;
use App\Services\OpticalPartnerAccountService;
use App\Support\Tenancy\BranchRoleManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Linked optical centres: invite, accept, send a spectacle order, accept it into a partner job, follow it. */
class OpticalLinksTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{0: Clinic, 1: Branch, 2: User}> */
    private array $clinics = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true]);
        $this->clinics['optical'] = $this->makeClinic('Bright Optics', ['optical']);
        $this->clinics['clinic'] = $this->makeClinic('Hill Eye Clinic', ['clinical', 'spectacle_orders']);
        $this->clinics['other'] = $this->makeClinic('Other Eye Clinic', ['clinical', 'spectacle_orders']);
    }

    private function makeClinic(string $name, array $features, string $role = 'Super Admin'): array
    {
        $clinic = Clinic::create(['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'status' => 'active', 'deployment_mode' => 'hosted']);
        $branch = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $plan = SubscriptionPlan::create(['name' => $name.' plan', 'code' => 'plan-'.$clinic->id, 'included_branches' => 1, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => $features, 'base_price' => 0, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth(), 'feature_snapshot' => $features]);

        return [$clinic, $branch, $this->staff($clinic, $branch, $role, $name.' owner')];
    }

    private function staff(Clinic $clinic, Branch $branch, string $roleName, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $clinic->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        DB::table('branch_user_role')->insert(['branch_id' => $branch->id, 'user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    /** Sign in as someone at that clinic (its owner unless another user is given). */
    private function as(string $key, ?User $user = null): User
    {
        [$clinic, $branch, $owner] = $this->clinics[$key];
        $user ??= $owner;
        app(TenantContext::class)->set($user, $clinic, $branch, [$branch->id]);
        app(BranchRoleManager::class)->hydrate($user, $branch);
        $this->actingAs($user);

        return $user;
    }

    private function partner(string $name = 'Hill Eye Clinic'): OpticalPartnerClinic
    {
        $this->as('optical');

        return OpticalPartnerClinic::create(['name' => $name, 'phone' => '0240000001', 'billing_terms' => 'on_account']);
    }

    private function linked(): OpticalPartnerClinic
    {
        $partner = $this->partner();
        $invite = app(OpticalLinkService::class)->createInvite($partner, auth()->user());
        $this->as('clinic');
        app(OpticalLinkService::class)->acceptInvite($invite->code, auth()->user());

        return $partner->fresh();
    }

    /** A refraction at the sending clinic, authorised for dispensing. */
    /** $paid: the frame and lenses part-paid at POS, the clinic's rule before an order is made or sent. */
    private function refraction(bool $authorised = true, bool $paid = true): Refractions
    {
        $this->as('clinic');
        $patient = Patient::createWithGeneratedPxNumber(['user_id' => auth()->id(), 'name' => 'Ama Mensah', 'contact' => '0201234567', 'gender' => 'Female', 'address' => 'Secret Street 4']);
        $clearance = CashierPatientClearance::create(['user_id' => auth()->id(), 'patient_id' => $patient->id,
            'clearance_date' => now()->toDateString(), 'payment_status' => 'Paid']);
        $consultation = Consultations::create(['user_id' => auth()->id(), 'patient_id' => $patient->id,
            'clearance_id' => $clearance->id, 'chiefComplaint' => 'Private complaint']);

        if ($paid) {
            $category = \App\Models\Category::firstOrCreate(['name' => 'Spectacle Lenses'], ['user_id' => auth()->id()]);
            $lens = \App\Models\Product::firstOrCreate(['name' => 'Progressive Lens'], ['user_id' => auth()->id(), 'category_id' => $category->id,
                'quantity' => 5, 'cost_price' => 100, 'selling_price' => 600]);
            $sale = \App\Models\Sales::create(['user_id' => auth()->id(), 'patient_id' => $patient->id, 'consultation_id' => $consultation->id,
                'transaction_id' => 'TXN-LINK-'.$consultation->id, 'business_line' => 'clinic', 'total_amount' => 600, 'amount_paid' => 300,
                'payment_status' => 'partial', 'bill_status' => 'open']);
            \App\Models\SaleItem::create(['sale_id' => $sale->id, 'product_id' => $lens->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 0,
                'selling_price' => 600, 'subtotal' => 0]);
        }

        return Refractions::create(['user_id' => auth()->id(), 'consultation_id' => $consultation->id,
            'refractionOD' => '-1.25/-0.50x180', 'refractionOS' => '-1.00', 'refractionOD_distance_va' => '6/6', 'refractionOS_distance_va' => '6/6',
            'subjective_od_sphere' => -1.25, 'subjective_od_cylinder' => -0.5, 'subjective_od_axis' => 180,
            'subjective_os_sphere' => -1.00, 'subjective_os_add' => 2.00, 'pd' => 63, 'lensType' => 'Progressive',
            'dispensing_required' => true, 'dispensing_authorized_at' => $authorised ? now() : null]);
    }

    /** Put a frame on the refraction's POS bill too. */
    private function frameOnBill(Refractions $refraction, string $name = 'Black Metal BM-1'): void
    {
        $category = \App\Models\Category::firstOrCreate(['name' => 'Frames'], ['user_id' => auth()->id()]);
        $frame = \App\Models\Product::create(['name' => $name, 'user_id' => auth()->id(), 'category_id' => $category->id,
            'quantity' => 5, 'cost_price' => 50, 'selling_price' => 250]);
        \App\Models\SaleItem::create(['sale_id' => \App\Models\Sales::where('consultation_id', $refraction->consultation_id)->value('id'),
            'product_id' => $frame->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 0, 'selling_price' => 250, 'subtotal' => 0]);
    }

    /** 8 Dec 2026: a frame paid at POS goes with the patient, chosen for them in the Send dialog and in bulk. */
    public function test_a_frame_paid_at_pos_is_chosen_when_sending(): void
    {
        $partner = $this->linked();
        $lensOnly = $this->refraction();
        $withFrame = $this->refraction();
        $this->frameOnBill($withFrame);

        // No frame paid: the usual choices, and "paid at the clinic" is not one of them.
        Livewire::test(SendToOpticalComponent::class)->call('start', $lensOnly->id)
            ->assertSet('frameChoice', 'patient_chooses')->assertSet('frameNotes', '')->assertDontSee('Frame paid at the clinic')
            ->set('partnerId', $partner->id)->set('frameChoice', 'clinic_frame')->call('send')->assertHasErrors(['frameChoice']);
        // Frame paid: chosen and locked; a changed value is put back on Send.
        Livewire::test(SendToOpticalComponent::class)->call('start', $withFrame->id)
            ->assertSet('frameChoice', 'clinic_frame')->assertSet('frameNotes', 'Frame paid at the clinic: Black Metal BM-1')
            ->assertSee('paid POS bill')->assertSeeHtml('disabled')
            ->set('frameChoice', 'patient_chooses')
            ->call('send')->assertHasNoErrors();
        $request = OpticalOrderRequest::where('refraction_id', $withFrame->id)->firstOrFail();
        $this->assertSame('clinic_frame', $request->frame_choice);
        $this->assertSame('Frame paid at the clinic: Black Metal BM-1', $request->frame_notes);

        // In bulk, the frame paid at POS wins over the choice made for everyone.
        $bulkFrame = $this->refraction();
        $this->frameOnBill($bulkFrame, 'Gold Rim GR-2');
        Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('setRecordType', 'refractions')
            ->call('togglePick', $lensOnly->id)->call('togglePick', $bulkFrame->id)
            ->call('openBulkSend')->set('bulkPartnerId', $partner->id)->set('bulkFrameChoice', 'own_frame')
            ->call('bulkSend')->assertHasNoErrors();
        $this->assertSame('own_frame', OpticalOrderRequest::where('refraction_id', $lensOnly->id)->value('frame_choice'));
        $this->assertSame(['clinic_frame', 'Frame paid at the clinic: Gold Rim GR-2'],
            array_values(OpticalOrderRequest::where('refraction_id', $bulkFrame->id)->first(['frame_choice', 'frame_notes'])->toArray()));
        $this->assertSame(['own_frame', 'clinic_frame'], OpticalOrderRequest::BRINGS_FRAME);
    }

    /** 8 Dec 2026: Check lenses before sending, one at a time and in bulk; a picked stock lens is held. */
    public function test_a_linked_clinic_checks_lenses_before_sending_and_holds_the_pick(): void
    {
        $partner = $this->linked();
        $partner->forceFill(['trade_lens_pct' => 10])->save();
        $this->as('optical');
        $this->pageLensStock();
        $singleVision = function () {
            $refraction = $this->refraction();
            $refraction->forceFill(['subjective_os_add' => null, 'lensType' => 'Single Vision'])->save();

            return $refraction;
        };
        [$first, $second, $third] = [$singleVision(), $singleVision(), $singleVision()];

        // One at a time: the centre's stock for this Rx, prices after the 10% trade terms; the pick is held on Send.
        $dialog = Livewire::test(SendToOpticalComponent::class)->call('start', $first->id)
            ->assertSet('partnerId', $partner->id)->set('partnerId', null)->call('checkLenses')->assertHasErrors('partnerId')
            ->set('partnerId', $partner->id)->call('checkLenses')->assertSet('lensChecked', true)->assertSee('Check again');
        $options = collect($dialog->get('lensOptions'))->keyBy(fn ($o) => str_starts_with($o['label'], 'Clear') ? 'clear' : 'blue');
        $this->assertSame(['In stock', 'In stock', 99.0], [$options['clear']['od'], $options['clear']['os'], (float) $options['clear']['price']]);
        $this->assertSame(['In stock', 'Order in'], [$options['blue']['od'], $options['blue']['os']]);
        $dialog->set('lensKey', $options['clear']['key'])->assertSee('Held on Send')->call('send')->assertHasNoErrors();
        $held = OpticalOrderRequest::where('refraction_id', $first->id)->sole();
        $this->assertSame(['stock', 'stock', 99.0], [$held->lens_choice['eyes']['od']['source'], $held->lens_choice['eyes']['os']['source'], (float) $held->lens_choice['price']]);
        // The centre's order form opens with that held lens already selected: no Check stock needed.
        $this->as('optical');
        Livewire::withQueryParams(['request_id' => $held->id])->test(OpticalOrderCreateComponent::class)->assertSet('stock_lens_key', $options['clear']['key']);
        app()->forgetInstance(\App\Services\OpticalLensAvailabilityService::IGNORE_REQUEST_HOLD); // per request in real use
        $this->as('clinic');

        // A new centre or a new check clears a pick that is no longer offered.
        Livewire::test(SendToOpticalComponent::class)->call('start', $second->id)->set('partnerId', $partner->id)->call('checkLenses')
            ->assertSet('lensOptions', fn ($o) => collect($o)->pluck('key')->all() === [$options['blue']['key']])
            ->set('lensKey', $options['blue']['key'])->set('partnerId', null)->assertSet('lensKey', '')->assertSet('lensChecked', false);

        // In bulk: each patient gets the best lens of their type on its own; one held, the next goes without and is listed.
        $bulk = Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('setRecordType', 'refractions')
            ->call('togglePick', $second->id)->call('togglePick', $third->id)
            ->call('openBulkSend')->set('bulkPartnerId', null)->call('bulkCheckLenses')->assertHasErrors('bulkPartnerId')
            ->set('bulkPartnerId', $partner->id)->call('bulkCheckLenses')
            ->assertSet('bulkLensPicks', [$second->id => $options['blue']['key'], $third->id => $options['blue']['key']])
            ->assertSee('Check again')->assertSee('2 lenses to hold')
            ->call('bulkSend')->assertHasNoErrors();
        $this->assertSame('stock', OpticalOrderRequest::where('refraction_id', $second->id)->sole()->lens_choice['eyes']['od']['source']);
        $this->assertNull(OpticalOrderRequest::where('refraction_id', $third->id)->sole()->lens_choice);
        $this->assertStringContainsString('no longer in stock', collect($bulk->get('bulkSkipped'))->firstWhere('name', 'Ama Mensah')['reason']);

        // The auto-pick keeps to the design: no progressive in stock means the centre chooses.
        $this->assertNull(\App\Services\OpticalLinks\OpticalOrderPageService::autoPick($dialog->get('lensOptions'), 'Progressive'));
    }

    /**
     * 10 Dec 2026: the clinic sends one of the centre's lens lines (matched from the doctor's wording) with its stock
     * checked; the centre's form follows it on one screen; heights are taken when the patient brings the frame.
     */
    public function test_the_clinic_sends_a_lens_line_and_the_centre_accepts_it_on_one_screen(): void
    {
        $lines = ['Single Vision|BlueCut' => 'SV BlueCut', 'Progressive|Photo Gray BlueCut' => 'P PG Blue', 'Progressive|Photo Gray' => 'P PG'];
        $this->assertSame('Progressive|Photo Gray BlueCut', \App\Support\Optical\LensLines::match($lines, 'Progressive Blue Block Photo'));
        $this->assertSame('Single Vision|BlueCut', \App\Support\Optical\LensLines::match($lines, 'SV blue cut'));
        $this->assertNull(\App\Support\Optical\LensLines::match($lines, 'Photo', ['od' => ['add' => 2]]), 'an ADD and no design word: no guess');

        $partner = $this->linked();
        $this->as('optical');
        $this->pageLensStock();
        // A progressive line the centre stocks, but not in these powers.
        app(\App\Services\OpticalLensReceivingService::class)->receive(['range' => 'Vario', 'design' => 'Progressive', 'index' => '1.56', 'coating' => 'Photo AR',
            'diameter' => 70, 'sphere' => '+3.00', 'power' => '2.00', 'eye' => 'R'], 1, ['unit_cost' => 50, 'unit_price' => 200]);

        // The doctor wrote "Progressive photo": the dialog chooses the centre's Progressive – Photo AR and says it is ordered in.
        $refraction = $this->refraction();
        $refraction->forceFill(['lensType' => 'Progressive photo'])->save();
        $this->frameOnBill($refraction);
        $dialog = Livewire::test(SendToOpticalComponent::class)->call('start', $refraction->id)
            ->assertSet('lensLine', 'Progressive|Photo AR')->assertSet('lensChecked', true)->assertSet('lensKey', '')
            ->assertSee('is not in stock at this centre for this prescription')->assertSee('The doctor wrote: Progressive photo');
        $this->assertArrayHasKey('Single Vision|AR', $dialog->get('lensLines'));
        $dialog->call('send')->assertHasNoErrors();
        $request = OpticalOrderRequest::where('refraction_id', $refraction->id)->sole();
        $this->assertSame(['Progressive|Photo AR', 'order_in'], [$request->lens_line, $request->lens_line_stock]);
        $this->assertStringContainsString('Progressive', $request->lens_line_label);

        // The centre: one screen, a special order of that line, priced here; the full form keeps everything.
        $this->as('optical');
        $this->get(route('optical.requests'))->assertOk();
        Livewire::test(IncomingRequestsComponent::class)->call('open', $request->id)->assertSee('Order in')->assertSee('Doctor wrote: Progressive photo');
        $form = Livewire::withQueryParams(['request_id' => $request->id])->test(OpticalOrderCreateComponent::class)
            ->assertSet('quickReview', true)->assertSet('wantedLens', 'Progressive|Photo AR')->assertSet('lens_fulfilment_source', 'external')
            ->assertSet('frame_source', 'customer')->assertSee('Accept & send quote')->assertSee('Fitting heights are measured when the patient brings the frame')
            ->call('acceptQuick')->assertHasErrors('lens_price');
        $form->call('fullForm')->assertSet('quickReview', false)->assertSet('currentStep', 1)->assertSet('lens_fulfilment_source', 'external');
        $form->set('quickReview', true)->set('lens_price', 450)->call('acceptQuick')->assertHasNoErrors()->assertRedirect(route('optical.requests'));
        $request->refresh();
        $order = LensOrder::findOrFail($request->lens_order_id);
        $this->assertSame(['Quotation', 450.0, 'Progressive'], [$order->status, (float) $order->total, data_get($order->docketDetails(), 'lens_details.type')]);
        $this->assertTrue($order->needsFittingHeights());

        // Heights on arrival: the job can't start until they are entered.
        $this->as('clinic');
        app(OpticalLinkService::class)->approveQuote($request->fresh(), auth()->user());
        $this->as('optical');
        app(OpticalLinkService::class)->startJob($request->fresh());
        $order->refresh();
        $workflow = app(OpticalOrderWorkflowService::class);
        try {
            $workflow->transition($order->id, 'In Production');
            $this->fail('Glazing started without fitting heights.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('fitting heights', $e->getMessage());
        }
        Livewire::test(\App\Livewire\Optical\OpticalOrdersComponent::class)->call('openOrder', $order->id)->assertSee('Measure fitting heights on arrival')
            ->set('fittingHeights', ['od' => '18', 'os' => ''])->call('saveFittingHeights', $order->id)->assertHasErrors('left')
            ->set('fittingHeights', ['od' => '18', 'os' => '18.5'])->call('saveFittingHeights', $order->id)->assertHasNoErrors()->assertDontSee('Measure fitting heights on arrival');
        $order->refresh();
        $this->assertSame(['18', '18.5', '18.5'], [data_get($order->rx(), 'od.hgt'), data_get($order->rx(), 'os.hgt'), data_get($order->docketDetails(), 'fitting.hgt_left')]);
        $this->assertFalse($order->needsFittingHeights());

        // With the line in stock it is held on Send and the form opens with it chosen; "centre chooses" sends no line.
        $this->as('clinic');
        $single = $this->refraction();
        $single->forceFill(['subjective_os_add' => null, 'lensType' => 'single vision'])->save();
        Livewire::test(SendToOpticalComponent::class)->call('start', $single->id)->assertSet('lensLine', 'Single Vision|AR')
            ->assertSee('is in stock at this centre')->assertSet('lensKey', fn ($key) => $key !== '')->call('send')->assertHasNoErrors();
        $held = OpticalOrderRequest::where('refraction_id', $single->id)->sole();
        $this->assertSame(['Single Vision|AR', 'in_stock', 'stock'], [$held->lens_line, $held->lens_line_stock, $held->lens_choice['eyes']['od']['source']]);
        $other = $this->refraction();
        $other->forceFill(['subjective_os_add' => null, 'lensType' => 'single vision'])->save();
        Livewire::test(SendToOpticalComponent::class)->call('start', $other->id)->set('lensLine', '')->set('lensKey', '')->call('send')->assertHasNoErrors();
        $this->assertNull(OpticalOrderRequest::where('refraction_id', $other->id)->sole()->lens_line);
        // A patient choosing the frame at the centre still gets the 7 steps.
        $this->as('optical');
        app()->forgetInstance(\App\Services\OpticalLensAvailabilityService::IGNORE_REQUEST_HOLD);
        $choosing = $this->send($this->refraction(), $partner->id);
        $choosing->forceFill(['frame_choice' => 'patient_chooses'])->save();
        $this->as('optical');
        Livewire::withQueryParams(['request_id' => $choosing->id])->test(OpticalOrderCreateComponent::class)->assertSet('quickReview', false);
    }

    /** 8 Dec 2026: Incoming Orders tick boxes on New, Cancel asked and Quotes, each with its bulk actions. */
    public function test_incoming_orders_are_ticked_and_handled_in_bulk(): void
    {
        $partner = $this->linked();
        [$a, $b, $c, $d] = collect(range(1, 4))->map(fn () => $this->send($this->refraction(), $partner->id))->all();
        $this->as('optical');
        $ids = fn (...$requests) => array_map(fn ($r) => (string) $r->id, $requests);

        // New: one reason turns down every ticked order; one question asks them all.
        $incoming = Livewire::test(IncomingRequestsComponent::class)->assertSeeHtml('aria-label="Tick the order for Ama Mensah"')
            ->set('selected', $ids($d))->assertSee('Accept &amp; price (1)', false)
            ->call('startBulk', 'reject')->call('bulkAnswer')->assertHasErrors('bulkText')
            ->set('bulkText', 'Lens not made in this power')->call('bulkAnswer')->assertHasNoErrors()
            ->set('selected', $ids($c))->call('startBulk', 'query')->set('bulkText', 'Confirm the PD?')->call('bulkAnswer');
        $this->assertSame(['rejected', 'Lens not made in this power'], [$d->fresh()->status, $d->fresh()->reject_reason]);
        $this->assertSame(['query', 'Confirm the PD?'], [$c->fresh()->status, $c->fresh()->query_message]);

        // Accept & price: the order form opens for the first still new (C waits on the clinic), the rest queued.
        $incoming->set('selected', $ids($a, $b, $c))->call('bulkAccept')->assertRedirect(IncomingRequestsComponent::acceptUrl($a, [$b->id]));
        $this->priceInForm($a, 300); // the plain form, no queue: back to Incoming Orders
        $form = Livewire::withQueryParams(['request_id' => $b->id, 'queue' => (string) $c->id])->test(OpticalOrderCreateComponent::class)
            ->assertSee('Ticked order 1 of 2')->assertSee('Skip to the next');
        $form->call('skipQueued')->assertRedirect(route('optical.requests')); // C is waiting on the clinic: nothing left
        $this->assertSame('sent', $b->fresh()->status);
        $c->fresh()->forceFill(['status' => 'sent'])->save();
        Livewire::withQueryParams(['request_id' => $b->id, 'queue' => (string) $c->id])->test(OpticalOrderCreateComponent::class)
            ->set('frame_source', 'custom')->set('frame_model_number', 'Black metal')->set('frame_price', 200)
            ->set('lens_fulfilment_source', 'customer')->set('lens_price', 0)
            ->call('createOrder')->assertRedirect(IncomingRequestsComponent::acceptUrl($c->fresh(), []).'&done=1');
        $this->assertSame('quoted', $b->fresh()->status);

        // Quotes: withdraw the ticked ones.
        Livewire::test(IncomingRequestsComponent::class)->call('setTab', 'quotes')->set('selected', $ids($a, $b))
            ->assertSee('Withdraw quotes (2)')->call('bulkWithdrawQuotes')->assertHasNoErrors();
        $this->assertSame(['Cancelled', 'Cancelled'], [LensOrder::find($a->fresh()->lens_order_id)->status, LensOrder::find($b->fresh()->lens_order_id)->status]);

        // Cancel asked: cancel the ticked jobs.
        $job = $this->acceptedJob($partner);
        $this->as('clinic');
        app(OpticalLinkService::class)->askCancel($job, 'Patient left', auth()->user());
        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('setTab', 'cancel')->set('selected', $ids($job))
            ->assertSee('Cancel the jobs (1)')->call('bulkAcceptCancel')->assertHasNoErrors();
        $this->assertSame('cancelled', $job->fresh()->status);
    }

    private function send(Refractions $refraction, int $partnerId): OpticalOrderRequest
    {
        $this->as('clinic');

        return app(OpticalLinkService::class)->send($refraction->fresh(['consultation.patient', 'lensOrder']), $partnerId,
            ['frame_choice' => 'own_frame', 'frame_notes' => 'Black metal', 'lens_notes' => 'Photochromic', 'urgency' => 'urgent'], auth()->user());
    }

    public function test_an_optical_centre_invites_and_the_clinic_owner_links_with_the_code(): void
    {
        $partner = $this->partner();
        Livewire::test(PartnerClinicsComponent::class)->call('createInvite', $partner->id)->assertHasNoErrors();
        $invite = OpticalLinkInvite::firstOrFail();
        $this->assertSame(8, strlen($invite->code));
        $this->assertTrue($invite->expires_at->between(now()->addDays(6), now()->addDays(8)));

        $this->as('clinic');
        Livewire::withQueryParams(['code' => strtolower($invite->code)])->test(OpticalCentresComponent::class)
            ->assertSet('previewInviteId', $invite->id)->assertSee('Bright Optics')->assertSee('on account')
            ->call('accept')->assertHasNoErrors();

        $partner = OpticalPartnerClinic::withoutGlobalScopes()->find($partner->id);
        $this->assertSame($this->clinics['clinic'][0]->id, (int) $partner->linked_clinic_id);
        $this->assertSame('active', $partner->link_status);
        $this->assertNotNull($invite->fresh()->accepted_at);
        // The code can't be used again, by this clinic or another.
        $this->as('other');
        $this->expectException(ValidationException::class);
        app(OpticalLinkService::class)->findInvite($invite->code);
    }

    public function test_bad_codes_and_non_managers_cannot_link(): void
    {
        $partner = $this->partner();
        $expired = app(OpticalLinkService::class)->createInvite($partner, auth()->user());
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->set('code', $expired->code)->call('check')->assertHasErrors('code')->assertSet('previewInviteId', null);

        // Its own invite: the optical centre can't link to itself.
        $this->as('optical');
        $own = app(OpticalLinkService::class)->createInvite($partner, auth()->user());
        try {
            app(OpticalLinkService::class)->findInvite($own->code);
            $this->fail('An optical centre linked to itself.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('your own clinic', $e->getMessage());
        }

        // A receptionist can't accept for the clinic.
        [$clinic, $branch] = $this->clinics['clinic'];
        $this->as('clinic', $this->staff($clinic, $branch, 'Secretary', 'Front desk'));
        $this->get(route('secretary.optical-centres', ['code' => $own->code]))->assertForbidden();
        $this->assertFalse(app(OpticalLinkService::class)->canManageLinks(auth()->user()));
    }

    /** 20 Nov 2026: tick several on Spectacles → To order and send them to one centre; unpaid ones are skipped and named. */
    public function test_ticked_refractions_go_to_one_optical_centre_together(): void
    {
        $partner = $this->linked();
        $paid = $this->refraction();
        $alsoPaid = $this->refraction();
        $unpaid = $this->refraction(true, false);

        $page = Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('setRecordType', 'refractions')
            ->call('togglePick', $paid->id)->call('togglePick', $alsoPaid->id)->call('togglePick', $unpaid->id)
            ->assertSee('Send to optical centre')
            ->call('openBulkSend')->assertSet('bulkSendOpen', true)->assertSet('bulkPartnerId', $partner->id)
            ->set('bulkUrgency', 'urgent')->set('bulkNotes', 'Same lab please')
            ->call('bulkSend')->assertHasNoErrors()->assertSet('picked', [])->assertSet('bulkSendOpen', false);

        $requests = OpticalOrderRequest::whereIn('refraction_id', [$paid->id, $alsoPaid->id])->get();
        $this->assertCount(2, $requests);
        $this->assertSame(['urgent'], $requests->pluck('urgency')->unique()->values()->all());
        $this->assertFalse(OpticalOrderRequest::where('refraction_id', $unpaid->id)->exists());
        $this->assertSame([['name' => 'Ama Mensah', 'reason' => 'no payment at POS yet']], $page->get('bulkSkipped'));

        // Sent ones are not ordered here too, even in bulk.
        $page->call('togglePick', $paid->id)->call('bulkCreateOrders')->assertSet('bulkSkipped', [['name' => 'Ama Mensah', 'reason' => 'sent to an optical centre']]);
        $this->assertSame(0, LensOrder::where('refraction_id', $paid->id)->count());
    }

    /** 20 Nov 2026: the clinic asks the centre to cancel a started job; cancelled, the patient is back in To order. */
    public function test_the_clinic_asks_to_cancel_a_started_job_and_the_centre_answers(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner);
        $this->assertSame('accepted', $job->status);

        // Clinic: a reason is needed, then the ask waits for the centre.
        $this->as('clinic');
        $sent = Livewire::test(SentToOpticalComponent::class)->call('setTab', 'accepted')->assertSee('Ask to cancel')
            ->call('startCancelAsk', $job->id)->call('askCancel')->assertHasErrors(['cancelReason'])
            ->set('cancelReason', 'Patient moved abroad')->call('askCancel')->assertHasNoErrors();
        $job->refresh();
        $this->assertTrue($job->cancelPending());
        $this->assertFalse($job->canAskCancel());
        $sent->assertSee('You asked to cancel')->assertDontSee('Ask to cancel</');

        // Centre: it is under Cancel asked; it can keep the job with a reason...
        $this->as('optical');
        $incoming = Livewire::test(IncomingRequestsComponent::class)->call('setTab', 'cancel')->assertSee($job->patient_name)
            ->call('open', $job->id)->assertSee('Patient moved abroad')
            ->call('startAction', 'keep')->call('refuseCancel')->assertHasErrors(['keepReason'])
            ->set('keepReason', 'Lenses already cut')->call('refuseCancel')->assertHasNoErrors();
        $job->refresh();
        $this->assertSame('accepted', $job->status);
        $this->assertSame('Lenses already cut', $job->cancel_refused_reason);
        $this->assertTrue($job->canAskCancel());

        // ...and when the clinic asks again, cancel it: nothing billed, the patient is back in To order and can be sent again.
        $this->as('clinic');
        app(OpticalLinkService::class)->askCancel($job, 'Asking again: patient left', auth()->user());
        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $job->id)->call('acceptCancel')->assertHasNoErrors();
        $job->refresh();
        $this->assertSame('cancelled', $job->status);
        $this->assertNotNull($job->order_cancelled_at);
        $this->assertSame('Cancelled', LensOrder::withoutGlobalScopes()->findOrFail($job->lens_order_id)->status);
        $this->assertSame(0.0, $job->balance());

        $this->as('clinic');
        $this->assertNull(app(OpticalLinkService::class)->openRequestFor($job->refraction_id));
        $this->assertTrue(Refractions::awaitingSpectacleOrder()->whereKey($job->refraction_id)->exists());
        Livewire::test(SentToOpticalComponent::class)->call('setTab', 'closed')->assertSee('Cancelled by');
        $again = $this->send(Refractions::findOrFail($job->refraction_id), $partner->id);
        $this->assertSame('sent', $again->status);
    }

    /** 21 Nov 2026: work already done is still paid for: the job stops, counts as finished and stays on the clinic's account. */
    public function test_the_centre_stops_a_job_the_clinic_asked_to_cancel_and_still_charges_it(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner, 300);
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('setTab', 'accepted')->call('startCancelAsk', $job->id)
            ->assertSee('may stop the job and still charge you');
        app(OpticalLinkService::class)->askCancel($job, 'Patient travelled', auth()->user());

        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $job->id)->assertSee('Stop &amp; charge', false)
            ->call('stopAndCharge')->assertHasNoErrors();
        $job->refresh();
        $order = LensOrder::withoutGlobalScopes()->findOrFail($job->lens_order_id);
        $this->assertSame(['accepted', 'Collected'], [$job->status, $order->status]);
        $this->assertNotNull($job->cancel_charged_at);
        $this->assertFalse($job->cancelPending());
        $this->assertNull($order->warranty_expires_at);
        $this->assertStringContainsString('Patient travelled', $order->cancellation_reason);
        // On both sides' books: the centre's partner account and what the clinic owes.
        $this->assertSame(300.0, app(\App\Services\OpticalPartnerAccountService::class)->balance($partner->fresh()));
        $this->assertSame(300.0, \App\Services\OpticalLinks\OpticalLinkTermsService::owed($partner->fresh()));

        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('setTab', 'accepted')->assertSee('stopped the job at your request');
        // Charged as finished: the prescription stays with this job, it is not free to send again.
        $this->assertNotNull(app(OpticalLinkService::class)->openRequestFor($job->refraction_id));
    }

    /** 21 Nov 2026: the clinic owner lets a linked optical centre find a patient by exact phone or number; each lookup is logged. */
    public function test_a_linked_centre_looks_up_a_patient_only_once_the_owner_allows_it(): void
    {
        $partner = $this->linked();
        $refraction = $this->refraction();
        $clinicId = $this->clinics['clinic'][0]->id;

        // Off by default: the order form doesn't offer it and the service refuses.
        $this->as('optical');
        Livewire::test(OpticalOrderCreateComponent::class)->assertDontSee('Patient of a linked clinic');
        try {
            app(OpticalLinkService::class)->lookupPatients($partner->id, '0201234567', auth()->user());
            $this->fail('A lookup before the owner allows it must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has not let you', $e->validator->errors()->first('lookupQuery'));
        }

        // Only the owner turns it on.
        [$clinic, $branch] = $this->clinics['clinic'];
        $this->as('clinic', $this->staff($clinic, $branch, 'Manager', 'Clinic manager'));
        try {
            app(OpticalLinkService::class)->setPatientLookup($partner->id, true, auth()->user());
            $this->fail('Only the owner may allow lookups.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->as('clinic');
        Livewire::test(\App\Livewire\Secretary\OpticalCentresComponent::class)->assertSee('Patient lookup')->call('setPatientLookup', $partner->id, true)->assertHasNoErrors();
        $this->assertNotNull($partner->fresh()->patient_lookup_at);

        // The centre finds her by the phone written another way; partial numbers or names find nothing.
        $this->as('optical');
        $form = Livewire::test(OpticalOrderCreateComponent::class)->assertSee('Patient of a linked clinic')
            ->set('lookupPartnerId', $partner->id)->set('lookupQuery', '+233 20 123 4567')->call('findLinkedPatient')->assertHasNoErrors();
        $found = $form->get('lookupResults');
        $this->assertCount(1, $found);
        $this->assertSame(['Ama Mensah', $refraction->id, null], [$found[0]['patient'], $found[0]['refraction_id'], $found[0]['blocked']]);
        $this->assertSame(-1.25, (float) $found[0]['rx']['od']['sph']);
        $this->assertSame([], app(OpticalLinkService::class)->lookupPatients($partner->id, 'Ama Mensah', auth()->user()));
        $this->assertSame([], app(OpticalLinkService::class)->lookupPatients($partner->id, '01234567', auth()->user()));

        // Every lookup is in the clinic's own audit trail.
        $this->assertSame(3, \App\Models\AuditTrail::withoutGlobalScopes()->where('clinic_id', $clinicId)->where('event', 'optical.patient_lookup')->count());

        // Use this Rx: it becomes the clinic's order to the centre, and the form opens on it.
        $form->call('useLinkedPrescription', $refraction->id)->assertHasNoErrors();
        $request = OpticalOrderRequest::where('refraction_id', $refraction->id)->sole();
        $form->assertRedirect(route('optical.orders.create', ['request_id' => $request->id]));
        $this->assertSame([$clinicId, 'sent', 'lookup', 'Ama Mensah'], [(int) $request->sender_clinic_id, $request->status, $request->source, $request->patient_name]);
        $this->assertTrue(\App\Models\AuditTrail::withoutGlobalScopes()->where('clinic_id', $clinicId)->where('event', 'optical.lookup_order')->exists());

        // Now sent: a second time is refused, and the clinic sees it under Sent to Optical.
        $again = app(OpticalLinkService::class)->lookupPatients($partner->id, '0201234567', auth()->user());
        $this->assertSame('This prescription has already been sent to an optical centre.', $again[0]['blocked']);
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->assertSee('Ama Mensah');

        // The owner turns it off again.
        Livewire::test(\App\Livewire\Secretary\OpticalCentresComponent::class)->call('setPatientLookup', $partner->id, false);
        $this->as('optical');
        $this->assertTrue(app(OpticalLinkService::class)->lookupPartners()->isEmpty());
    }

    /** 20 Nov 2026: one menu link (Optical Centres) for Sent, Owed and the centres page, which share a tab bar. */
    public function test_one_menu_link_opens_the_three_optical_tabs(): void
    {
        $this->linked();
        $this->as('clinic');

        $tabs = \App\Support\ClinicNavigation::opticalTabs();
        $this->assertSame(['secretary.optical-sent', 'secretary.optical-owed', 'secretary.optical-centres'], array_column($tabs, 'route'));

        foreach (['secretary.optical-sent', 'secretary.optical-owed', 'secretary.optical-centres'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('data-tour="optical-tabs"', $html);
            preg_match('/data-tour="optical-tabs">(.*?)<\/nav>/s', $html, $bar);
            $this->assertSame(1, substr_count($bar[1] ?? '', 'aria-current="page"'), $route);
            $this->assertMatchesRegularExpression('/'.preg_quote(route($route), '/').'"\s+aria-current="page"/', $bar[1] ?? '');
            // The menu has one Optical Centres link, not three.
            $this->assertStringNotContainsString('Owed to Optical</', $html);
        }
    }

    public function test_a_linked_clinic_sends_only_name_phone_and_prescription(): void
    {
        $partner = $this->linked();
        $refraction = $this->refraction();

        // The centre is picked from a dropdown you can type into, showing the linked centre already chosen.
        Livewire::test(SendToOpticalComponent::class)->call('start', $refraction->id)->assertSet('partnerId', $partner->id)
            ->assertSeeHtml('role="combobox"')->assertSeeHtml("entangle('partnerId')")
            ->set('frameChoice', 'note')->set('frameNotes', 'Tortoiseshell')->set('notes', 'Patient travels Friday')
            ->call('send')->assertHasNoErrors()->assertDispatched('optical-request-sent');

        $request = OpticalOrderRequest::firstOrFail();
        $this->assertSame('sent', $request->status);
        $this->assertSame($this->clinics['optical'][0]->id, (int) $request->optical_clinic_id);
        $this->assertSame('Ama Mensah', $request->patient_name);
        $this->assertSame('0201234567', $request->patient_phone);
        $this->assertSame(-1.25, (float) data_get($request->rx, 'od.sph'));
        $this->assertSame(2.0, (float) data_get($request->rx, 'os.add'));
        $this->assertSame('Progressive', $request->lens_type);
        $stored = json_encode($request->getAttributes());
        $this->assertStringNotContainsString('Secret Street', $stored);
        $this->assertStringNotContainsString('Private complaint', $stored);

        // Not twice while it is open, and the Spectacles page shows it as sent.
        $this->expectException(ValidationException::class);
        $this->send($refraction, $partner->id);
    }

    public function test_sending_needs_a_payment_at_pos_and_a_sent_refraction_is_not_ordered_here_too(): void
    {
        $partner = $this->linked();

        // Nothing paid at POS: the dialog does not open, and Send refuses too.
        $unpaid = $this->refraction(true, false);
        Livewire::test(SendToOpticalComponent::class)->call('start', $unpaid->id)->assertSet('open', false)
            ->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'payment at POS'));
        $refunded = $this->refraction();
        $dialog = Livewire::test(SendToOpticalComponent::class)->call('start', $refunded->id)->assertSet('open', true);
        \App\Models\Sales::where('consultation_id', $refunded->consultation_id)->update(['is_refunded' => true]);
        $dialog->call('send')->assertHasErrors(['partnerId']);
        $this->assertSame(0, OpticalOrderRequest::count());

        // Paid and sent: the clinic cannot also make the order itself, even with the order dialog already open.
        $paid = $this->refraction();
        $spectacles = Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('openOrderModal', $paid->id)->assertSet('showOrderModal', true);
        Livewire::test(SendToOpticalComponent::class)->call('start', $paid->id)->assertSet('open', true)->call('send')->assertHasNoErrors();
        $spectacles->call('createOrder')->assertSet('showOrderModal', false)
            ->assertDispatched('notify', fn ($name, $params) => str_contains($params['message'] ?? '', 'was sent to'));
        Livewire::test(\App\Livewire\Secretary\SpectaclesComponent::class)->call('openOrderModal', $paid->id)->assertSet('showOrderModal', false);
        $this->assertSame(0, LensOrder::where('refraction_id', $paid->id)->count());
    }

    public function test_sending_needs_an_authorised_refraction_an_active_link_and_an_optical_plan(): void
    {
        $partner = $this->linked();
        try {
            $this->send($this->refraction(false), $partner->id);
            $this->fail('Sent a refraction not authorised for dispensing.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Paused by the optical centre: no sending, and only the optical centre can resume.
        $this->as('optical');
        app(OpticalLinkService::class)->setLinkStatus($partner, 'paused', auth()->user());
        $refraction = $this->refraction();
        $this->assertTrue(app(OpticalLinkService::class)->sendTargets()->isEmpty());
        try {
            $this->send($refraction, $partner->id);
            $this->fail('Sent over a paused link.');
        } catch (ValidationException) {
        }
        try {
            app(OpticalLinkService::class)->setLinkStatus($partner, 'active', auth()->user());
            $this->fail('The clinic resumed a link the optical centre paused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('link', $e->errors());
        }
        $this->as('optical');
        app(OpticalLinkService::class)->setLinkStatus($partner, 'active', auth()->user());

        // The optical centre's subscription no longer has the optical module.
        ClinicSubscription::where('clinic_id', $this->clinics['optical'][0]->id)->update(['feature_snapshot' => json_encode(['clinical'])]);
        app(\App\Services\SubscriptionService::class)->forgetCurrent();
        $this->as('clinic');
        $this->assertTrue(app(OpticalLinkService::class)->sendTargets()->isEmpty());
    }

    public function test_each_side_only_sees_its_own_requests(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);

        $this->as('other');
        $this->assertSame(0, OpticalOrderRequest::forSender($this->clinics['other'][0]->id)->count());
        Livewire::test(SentToOpticalComponent::class)->assertDontSee('Ama Mensah');
        try {
            Livewire::test(SentToOpticalComponent::class)->call('cancel', $request->id);
            $this->fail('Another clinic cancelled the request.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        try {
            app(OpticalLinkService::class)->incomingRequest($request->id);
            $this->fail('Another clinic opened the request as an optical centre.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }

        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->assertSee('Ama Mensah')->assertSee('Hill Eye Clinic');
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->assertSee('Ama Mensah')->assertSee('Bright Optics');
    }

    public function test_question_answer_then_accept_into_a_partner_order_that_the_clinic_follows(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);

        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $request->id)->call('startAction', 'query')
            ->set('question', 'Confirm the right axis?')->call('sendQuestion')->assertHasNoErrors();
        $this->assertSame('query', $request->fresh()->status);

        $this->as('clinic');
        $this->assertSame(1, OpticalLinkService::senderQueryCount());
        Livewire::test(SentToOpticalComponent::class)->call('startAnswer', $request->id)->set('answer', 'Yes, 180.')->call('sendAnswer')->assertHasNoErrors();
        $this->assertSame('sent', $request->fresh()->status);

        $this->as('optical');
        $this->assertSame(1, OpticalLinkService::newIncomingCount());
        Livewire::test(IncomingRequestsComponent::class)->call('open', $request->id)->call('accept')
            ->assertRedirect(route('optical.orders.create', ['request_id' => $request->id]));
        Livewire::withQueryParams(['request_id' => $request->id])->test(OpticalOrderCreateComponent::class)
            ->assertSet('linkRequestId', $request->id)->assertSet('order_source', 'partner')->assertSet('partner_id', $partner->id)
            ->assertSet('customer_name', 'Ama Mensah')->assertSet('reference', $request->sender_reference)
            ->assertSet('rx_od_sph', -1.25)->assertSet('rx_od_axis', 180)->assertSet('rx_os_add', 2.0)
            ->assertSet('frame_source', 'customer')->assertSee('Online order from');

        // What the form does on save: the order and the accepted request together.
        $order = LensOrder::create(['order_id' => 'OPT-LINK-1', 'status' => 'Pending', 'order_source' => 'partner', 'partner_clinic_id' => $partner->id,
            'customer_name' => 'Ama Mensah', 'frame_price' => 0, 'lens_price' => 0, 'pickUpDate' => now()->addWeek(), 'user_id' => auth()->id()]);
        app(OpticalLinkService::class)->markAccepted($request->id, $order);
        $this->assertSame('accepted', $request->fresh()->status);
        $this->assertSame('OPT-LINK-1', $request->fresh()->order_number);

        $order->update(['status' => 'In Production']);
        $this->assertSame('In Production', $request->fresh()->order_status);
        $this->assertSame('In Production', $request->fresh()->progressLabel());

        // Accepted refractions leave the clinic's "needs order" queue; the clinic can no longer cancel.
        $this->as('clinic');
        try {
            app(OpticalLinkService::class)->cancel($request->fresh(), auth()->user());
            $this->fail('Cancelled an accepted request.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_a_request_cancelled_by_the_clinic_cannot_be_accepted_and_unlinking_keeps_history(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);
        Livewire::test(SentToOpticalComponent::class)->call('cancel', $request->id);
        $this->assertSame('cancelled', $request->fresh()->status);

        $this->as('optical');
        $order = LensOrder::create(['order_id' => 'OPT-LATE', 'status' => 'Pending', 'order_source' => 'partner', 'partner_clinic_id' => $partner->id,
            'frame_price' => 0, 'lens_price' => 0, 'pickUpDate' => now()->addWeek(), 'user_id' => auth()->id()]);
        try {
            app(OpticalLinkService::class)->markAccepted($request->id, $order);
            $this->fail('Accepted a cancelled request.');
        } catch (ValidationException) {
        }

        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->call('setLink', $partner->id, 'ended');
        $this->assertTrue(app(OpticalLinkService::class)->sendTargets()->isEmpty());
        $this->assertSame(1, OpticalOrderRequest::forSender($this->clinics['clinic'][0]->id)->count());
        $this->as('optical');
        $this->assertSame(1, OpticalOrderRequest::forOptical($this->clinics['optical'][0]->id)->count());

        // A new invite links the same clinic again.
        $invite = app(OpticalLinkService::class)->createInvite($partner->fresh(), auth()->user());
        $this->as('clinic');
        app(OpticalLinkService::class)->acceptInvite($invite->code, auth()->user());
        $this->assertSame('active', OpticalPartnerClinic::withoutGlobalScopes()->find($partner->id)->link_status);
    }

    /* ---------------------------------------------------------------- phase 2: quotes, money, remakes */

    /** The optical centre prices the request in the order form: a custom frame at the given price, the wearer's own lenses. */
    private function priceInForm(OpticalOrderRequest $request, float $price)
    {
        $this->as('optical');

        return Livewire::withQueryParams(['request_id' => $request->id])->test(OpticalOrderCreateComponent::class)
            ->set('frame_source', 'custom')->set('frame_model_number', 'Black metal')->set('frame_price', $price)
            ->set('lens_fulfilment_source', 'customer')->set('lens_price', 0)
            ->call('createOrder');
    }

    /** Send, quote, approve and start: an accepted job on the clinic's account. */
    private function acceptedJob(OpticalPartnerClinic $partner, float $price = 300): OpticalOrderRequest
    {
        $request = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($request, $price)->assertHasNoErrors();
        $this->as('clinic');
        app(OpticalLinkService::class)->approveQuote($request->fresh(), auth()->user());
        $this->as('optical');
        app(OpticalLinkService::class)->startJob($request->fresh());

        return $request->fresh();
    }

    public function test_a_priced_job_goes_to_the_clinic_as_a_quote_and_starts_only_once_approved(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);

        $this->priceInForm($request, 300)->assertHasNoErrors()->assertRedirect(route('optical.requests'));
        $request->refresh();
        $quote = LensOrder::findOrFail($request->lens_order_id);
        $this->assertSame(['quoted', 'Quotation'], [$request->status, $quote->status]);
        $this->assertSame(300.0, (float) $request->quote_total);
        $this->assertSame('Black metal', collect($request->quote_lines)->pluck('label')->contains(fn ($label) => str_contains($label, 'Black metal')) ? 'Black metal' : null);

        // Not before the clinic approves: neither from Incoming Orders nor the order panel's Convert.
        try {
            app(OpticalOrderWorkflowService::class)->activateQuotation($quote->id, 0, 'cash');
            $this->fail('Started a quote the clinic had not approved.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('approve', $e->getMessage());
        }

        $this->as('clinic');
        $this->assertSame(1, OpticalLinkService::senderQueryCount());
        Livewire::test(SentToOpticalComponent::class)->assertSee('Trade price')->assertSee('300.00')
            ->call('approveQuote', $request->id)->assertHasNoErrors();
        $this->assertSame('approved', $request->fresh()->status);

        $this->as('optical');
        $this->assertSame(1, OpticalLinkService::newIncomingCount());
        Livewire::test(IncomingRequestsComponent::class)->call('setTab', 'quotes')->assertSee('Ama Mensah')
            ->call('open', $request->id)->call('startJob')->assertHasNoErrors();
        $request->refresh();
        $job = LensOrder::findOrFail($request->lens_order_id);
        $this->assertSame(['accepted', 'Pending'], [$request->status, $job->status]);
        $this->assertSame([300.0, 0.0], [(float) $request->order_total, (float) $request->order_paid]);
        $this->assertSame(0.0, app(OpticalOrderWorkflowService::class)->minimumDeposit($job));
        $this->assertSame($job->order_id, $request->order_number);
    }

    public function test_declined_and_expired_quotes(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($request, 250);

        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('startDecline', $request->id)->call('declineQuote')->assertHasErrors('declineReason')
            ->set('declineReason', 'Too dear for the patient')->call('declineQuote')->assertHasNoErrors();
        $this->assertSame('quote_declined', $request->fresh()->status);
        $this->assertNull(app(OpticalLinkService::class)->openRequestFor($request->refraction_id));

        // The optical centre tidies its quotation away.
        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $request->id)->call('cancelQuote')->assertHasNoErrors();
        $this->assertSame('Cancelled', LensOrder::find($request->fresh()->lens_order_id)->status);
        $this->assertSame('quote_declined', $request->fresh()->status);

        // An expired quote can't be approved; it goes back for a new one, which replaces the old quotation.
        $second = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($second, 200);
        $second->refresh();
        $second->forceFill(['quote_valid_until' => now()->subDay()])->save();
        $this->as('clinic');
        try {
            app(OpticalLinkService::class)->approveQuote($second, auth()->user());
            $this->fail('Approved an expired quote.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quote', $e->errors());
        }
        Livewire::test(SentToOpticalComponent::class)->assertSee('Ask for a new quote')->call('askNewQuote', $second->id);
        $this->assertSame('sent', $second->fresh()->status);
        $old = $second->lens_order_id;
        $this->priceInForm($second->fresh(), 180)->assertHasNoErrors();
        $this->assertSame('Cancelled', LensOrder::find($old)->status);
        $this->assertSame(['quoted', 180.0], [$second->fresh()->status, (float) $second->fresh()->quote_total]);
        $this->assertNotSame($old, $second->fresh()->lens_order_id);
    }

    public function test_the_clinic_pays_into_its_expenses_and_the_optical_centre_confirms(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner, 300);
        [$clinic] = $this->clinics['clinic'];
        [$optical] = $this->clinics['optical'];

        $this->as('clinic');
        Livewire::test(OpticalOwedComponent::class)->assertSee('Still to pay')->assertSee('300.00')
            ->call('openPay', $partner->id)->assertSet('payAmount', '300.00')
            ->set('payAmount', '120')->set('payMethod', 'momo')->set('payReference', 'MOMO-77')->call('recordPayment')->assertHasNoErrors();
        $payment = OpticalLinkPayment::firstOrFail();
        $this->assertSame(['pending', 120.0, [$job->id => 120.0]], [$payment->status, (float) $payment->amount, array_map('floatval', $payment->allocations)]);
        $expense = Expense::withoutGlobalScopes()->findOrFail($payment->expense_id);
        $this->assertSame([$clinic->id, 120.0, 'momo', 'clinic'], [(int) $expense->clinic_id, (float) $expense->amount, $expense->payment_method, $expense->business_line]);
        $this->assertSame(OpticalLinkPayment::EXPENSE_CATEGORY, $expense->category?->name);

        // More than is left (300 - 120 waiting) is refused.
        try {
            app(OpticalLinkPaymentService::class)->record($partner->id, 200, 'cash', null, null, null, auth()->user());
            $this->fail('Paid more than is owed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payAmount', $e->errors());
        }

        // The optical centre confirms: its own receipt settles the job, and the clinic's view follows.
        $this->as('optical');
        $this->assertSame(1, OpticalLinkPaymentService::waitingCount());
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)->assertSee('Payments from the clinic to confirm')
            ->call('confirmLinkPayment', $payment->id)->assertHasNoErrors();
        $receipt = OpticalPartnerPayment::firstOrFail();
        $this->assertSame([$optical->id, 120.0], [(int) $receipt->clinic_id, (float) $receipt->amount]);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(180.0, app(OpticalPartnerAccountService::class)->balance($partner->fresh()));
        $this->assertSame(120.0, (float) $job->fresh()->order_paid);

        // A second payment the optical centre did not receive: disputed, then withdrawn with its expense.
        $this->as('clinic');
        $second = app(OpticalLinkPaymentService::class)->record($partner->id, 50, 'bank_transfer', null, null, null, auth()->user());
        $this->as('optical');
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)->call('startDispute', $second->id)
            ->set('disputeReason', 'Nothing in the bank yet')->call('disputeLinkPayment')->assertHasNoErrors();
        $this->as('clinic');
        Livewire::test(OpticalOwedComponent::class)->assertSee('Nothing in the bank yet')->call('withdraw', $second->id)->assertHasNoErrors();
        $this->assertSame('withdrawn', $second->fresh()->status);
        $this->assertSoftDeleted('expenses', ['id' => $second->expense_id]);

        // Cash the optical centre took at its counter: the clinic adds it to its expenses once.
        $this->as('optical');
        app(OpticalPartnerAccountService::class)->recordPayment($partner->fresh(), 30, 'cash');
        $this->as('clinic');
        $service = app(OpticalLinkPaymentService::class);
        $receipts = $service->unbookedReceipts($partner->id);
        $this->assertCount(1, $receipts);
        $this->assertSame(30.0, $receipts->first()['amount']);
        Livewire::test(OpticalOwedComponent::class)->assertSee('Paid but not in your expenses yet')
            ->call('bookReceipt', $partner->id, $receipts->first()['payment']->id)->assertHasNoErrors();
        $this->assertCount(0, $service->unbookedReceipts($partner->id));
        $this->assertSame(30.0, (float) Expense::withoutGlobalScopes()->where('clinic_id', $clinic->id)->where('reference', $receipts->first()['payment']->receipt_number)->value('amount'));
        $this->assertSame(150.0, $service->summary()->first()['to_pay']);
    }

    public function test_a_remake_is_asked_for_by_the_clinic_and_placed_free_by_the_optical_centre(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner, 300);

        // Not until the glasses are ready.
        $this->as('clinic');
        try {
            app(OpticalLinkService::class)->requestRemake($job, 'lab_error', null, auth()->user());
            $this->fail('Asked for a remake of glasses still in the lab.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->as('optical');
        $workflow = app(OpticalOrderWorkflowService::class);
        $workflow->transition($job->lens_order_id, 'Sent to Lab');
        $workflow->transition($job->lens_order_id, 'Ready for Collection');
        $this->assertTrue($job->fresh()->canAskRemake());

        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('setTab', 'accepted')->call('startRemake', $job->id)
            ->set('remakeReason', 'lab_error')->set('remakeNote', 'Left lens scratched')->call('sendRemake')->assertHasNoErrors();
        $remake = OpticalOrderRequest::where('kind', 'remake')->firstOrFail();
        $this->assertSame([$job->id, 'sent', 'lab_error'], [(int) $remake->remake_of_request_id, $remake->status, $remake->remake_reason]);

        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $remake->id)->assertSee('Remake')->call('accept')
            ->assertRedirect(route('optical.orders.create', ['remake_of' => $job->lens_order_id, 'request_id' => $remake->id]));
        Livewire::withQueryParams(['remake_of' => $job->lens_order_id, 'request_id' => $remake->id])->test(OpticalOrderCreateComponent::class)
            ->assertSet('linkRequestId', $remake->id)->assertSet('remakeOfId', $job->lens_order_id)->assertSet('remake_charge', 'free')
            ->set('lens_fulfilment_source', 'customer')->call('createOrder')->assertHasNoErrors();
        $remake->refresh();
        $order = LensOrder::findOrFail($remake->lens_order_id);
        $this->assertSame(['accepted', 'Pending', $job->lens_order_id, 0.0], [$remake->status, $order->status, (int) $order->remake_of_id, (float) $order->total]);
    }

    public function test_quotes_and_payments_stay_with_their_own_clinics(): void
    {
        $partner = $this->linked();
        $request = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($request, 100);

        $this->as('other');
        try {
            app(OpticalLinkService::class)->approveQuote($request->fresh(), auth()->user());
            $this->fail('Another clinic approved the quote.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        try {
            app(OpticalLinkPaymentService::class)->record($partner->id, 10, 'cash', null, null, null, auth()->user());
            $this->fail('Another clinic paid on this account.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertTrue(app(OpticalLinkPaymentService::class)->summary()->isEmpty());

        // A receptionist can't record payments.
        [$clinic, $branch] = $this->clinics['clinic'];
        $this->as('clinic', $this->staff($clinic, $branch, 'Secretary', 'Front desk'));
        $this->get(route('secretary.optical-owed'))->assertForbidden();
    }

    /* ---------------------------------------------------------------- agreed terms: trade %, credit, auto-approve, platform */

    public function test_the_agreed_trade_discount_comes_off_the_quote_on_its_own_line(): void
    {
        $partner = $this->linked();
        $this->as('optical');
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)
            ->set('terms', ['lens' => '10', 'frame' => '95', 'service' => '', 'credit' => ''])->call('saveTerms')->assertHasErrors('terms.frame')
            ->set('terms', ['lens' => '10', 'frame' => '20', 'service' => '', 'credit' => ''])->call('saveTerms')->assertHasNoErrors();
        $this->assertSame([10.0, 20.0, 0.0], array_values($partner->fresh()->tradePercents()));

        // The clinic sees the terms; another optical centre's staff or a clinic can't set them.
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->assertSee('lenses 10%, frames 20%');

        $request = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($request, 300)->assertHasNoErrors();
        $request->refresh();
        $quote = LensOrder::findOrFail($request->lens_order_id);
        // Frame 300 less 20% = 240; the wearer's own lenses cost nothing.
        $this->assertSame([240.0, 240.0, 60.0], [(float) $request->quote_total, (float) $quote->total, (float) $quote->discount_amount]);
        $this->assertContains('Agreed trade discount (lenses 10%, frames 20%)', collect($request->quote_lines)->pluck('label')->all());
        $this->assertSame(-60.0, (float) collect($request->quote_lines)->firstWhere('label', 'Agreed trade discount (lenses 10%, frames 20%)')['amount']);

        // Ordinary partner jobs (not from a link request) are priced as before.
        $this->as('optical');
        $form = Livewire::withQueryParams(['partner_id' => $partner->id])->test(OpticalOrderCreateComponent::class);
        $form->set('frame_source', 'custom')->set('frame_model_number', 'Red')->set('frame_price', 100);
        $plain = $form->instance()->priceBreakdown();
        $this->assertSame([0.0, 100.0], [$plain['trade'], $plain['total']]);
    }

    public function test_quotes_within_the_clinics_limit_are_approved_and_started_at_once(): void
    {
        $partner = $this->linked();
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->set("autoApprove.{$partner->id}", 'abc')->call('saveAutoApprove', $partner->id)->assertHasErrors("autoApprove.{$partner->id}")
            ->set("autoApprove.{$partner->id}", '250')->call('saveAutoApprove', $partner->id)->assertHasNoErrors();
        $this->assertSame(250.0, $partner->fresh()->auto_approve_limit);

        // Within the limit: approved and the job started, with no one pressing anything.
        $small = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($small, 200)->assertHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'approved at once'));
        $small->refresh();
        $this->assertSame(['accepted', true], [$small->status, $small->auto_approved]);
        $this->assertSame('Pending', LensOrder::find($small->lens_order_id)->status);
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->assertSee('approved automatically');

        // Over it: waits for the clinic as before.
        $big = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($big, 400)->assertHasNoErrors();
        $this->assertSame(['quoted', false], [$big->fresh()->status, $big->fresh()->auto_approved]);

        // Only owners and managers set it.
        [$clinic, $branch] = $this->clinics['clinic'];
        $this->as('clinic', $this->staff($clinic, $branch, 'Secretary', 'Desk'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setAutoApprove($partner->id, '1000', auth()->user());
    }

    public function test_with_prices_agreed_every_quote_starts_at_once_unless_the_clinic_opts_out(): void
    {
        $partner = $this->linked();
        $this->as('optical');
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)
            ->set('terms.agreed', true)->call('saveTerms')->assertHasNoErrors();
        $this->assertTrue($partner->fresh()->price_agreed);

        // The clinic set no amount: any quote, however large, starts at once.
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->assertSee('Prices agreed:')->assertSee('Opt out');
        $job = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($job, 900)->assertHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'approved at once'));
        $this->assertSame(['accepted', true], [$job->fresh()->status, $job->fresh()->auto_approved]);

        // The credit limit still holds a quote that would go over it.
        $this->as('optical');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setTerms($partner->fresh(), ['credit' => '1500'], auth()->user());
        $this->assertTrue($partner->fresh()->price_agreed, 'Saving other terms keeps prices agreed.');
        $over = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($over, 700)->assertHasNoErrors();
        $this->assertSame('quoted', $over->fresh()->status);

        // The clinic opts out: quotes wait for it again; back in, they start again.
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->call('setPriceAgreedOptOut', $partner->id, true)->assertSee('you approve each quote');
        $this->assertFalse(\App\Services\OpticalLinks\OpticalLinkTermsService::pricesAgreed($partner->fresh()));
        $waits = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($waits, 100)->assertHasNoErrors();
        $this->assertSame('quoted', $waits->fresh()->status);
        $this->as('clinic');
        Livewire::test(OpticalCentresComponent::class)->call('setPriceAgreedOptOut', $partner->id, false);
        $this->assertTrue(\App\Services\OpticalLinks\OpticalLinkTermsService::pricesAgreed($partner->fresh()));

        // The optical centre switches it off.
        $this->as('optical');
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)->set('terms.agreed', false)->call('saveTerms');
        $this->assertFalse($partner->fresh()->price_agreed);
    }

    public function test_at_the_credit_limit_the_clinic_cannot_send_new_jobs_until_it_pays(): void
    {
        $partner = $this->linked();
        $this->as('optical');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setTerms($partner, ['credit' => '300'], auth()->user());
        $job = $this->acceptedJob($partner->fresh(), 300);
        $this->assertTrue(\App\Services\OpticalLinks\OpticalLinkTermsService::overLimit($partner->fresh()));

        $refraction = $this->refraction();
        try {
            $this->send($refraction, $partner->id);
            $this->fail('Sent a job over the credit limit.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('credit limit', $e->errors()['partnerId'][0]);
        }
        Livewire::test(OpticalCentresComponent::class)->assertSee('Credit limit reached');

        // An auto-approve limit never takes the clinic past its credit: such a quote waits.
        $this->as('clinic');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setAutoApprove($partner->id, '1000', auth()->user());
        $this->as('optical');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setTerms($partner, ['credit' => '400'], auth()->user());
        $next = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($next, 150)->assertHasNoErrors();
        $this->assertSame('quoted', $next->fresh()->status);

        // Paid and confirmed: below the limit again.
        $this->as('clinic');
        $payment = app(OpticalLinkPaymentService::class)->record($partner->id, 300, 'cash', null, null, null, auth()->user());
        $this->as('optical');
        app(OpticalLinkPaymentService::class)->confirm($payment, auth()->user());
        $this->assertSame(0.0, \App\Services\OpticalLinks\OpticalLinkTermsService::owed($partner->fresh()));
        $this->assertSame('sent', $this->send($refraction, $partner->id)->status);
        $this->assertSame('accepted', $job->fresh()->status);
    }

    public function test_the_platform_sees_every_link_and_can_pause_it_with_a_reason(): void
    {
        $partner = $this->linked();
        $this->acceptedJob($partner, 120);
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $this->actingAs($admin)->withSession(['workspace_mode' => 'platform']);
        app(TenantContext::class)->clear();

        $this->get(route('platform.optical-links'))->assertOk()->assertSee('Bright Optics')->assertSee('Hill Eye Clinic')->assertSee('120.00');
        Livewire::test(\App\Livewire\Platform\OpticalLinksComponent::class)->call('open', $partner->id)
            ->call('setStatus', 'paused')->assertHasErrors('reason')
            ->set('reason', 'Payment dispute under review')->call('setStatus', 'paused')->assertHasNoErrors();
        $partner->refresh();
        $this->assertSame(['paused', true, 'Payment dispute under review'], [$partner->link_status, $partner->link_paused_by_platform, $partner->link_status_reason]);

        // Neither clinic can resume it, and the clinic can't send.
        foreach (['optical', 'clinic'] as $side) {
            $this->as($side);
            try {
                app(OpticalLinkService::class)->setLinkStatus($partner, 'active', auth()->user());
                $this->fail('A clinic lifted the platform\'s pause.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Nexus support', $e->errors()['link'][0]);
            }
        }
        Livewire::test(OpticalCentresComponent::class)->assertSee('Paused by Nexus support: Payment dispute under review');
        $this->assertTrue(app(OpticalLinkService::class)->sendTargets()->isEmpty());

        // Only a platform admin steps in; the platform resumes its own pause.
        try {
            app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->platformSetStatus($partner->id, 'active', null, auth()->user());
            $this->fail('A clinic used the platform action.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
        }
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->platformSetStatus($partner->id, 'active', null, $admin);
        $this->assertSame(['active', false, null], [$partner->fresh()->link_status, $partner->fresh()->link_paused_by_platform, $partner->fresh()->link_status_reason]);

        // Clinic staff can't open the page.
        $this->as('clinic');
        $this->assertContains($this->get(route('platform.optical-links'))->status(), [302, 403]);
    }

    /* ---------------------------------------------------------------- ordering page for clinics not on Nexus */

    /** Turn on the ordering page for a new partner; returns [partner, token, pin]. */
    private function orderPage(string $name = 'Roadside Clinic'): array
    {
        $partner = $this->partner($name);
        $component = Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)
            ->set('pagePin', '123456')->call('setOrderPage', $partner->id)->assertHasErrors('pagePin')
            ->set('pagePin', '')->call('setOrderPage', $partner->id)->assertHasNoErrors();
        $pin = $component->get('shownPin');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);
        $partner->refresh();
        $this->assertTrue($partner->hasOrderPage());
        $this->assertArrayNotHasKey('page_pin_hash', $partner->toArray());
        $this->assertNotSame($pin, $partner->page_pin_hash);

        return [$partner, $partner->page_token, $pin];
    }

    private function pageOrder(array $overrides = []): array
    {
        return $overrides + ['sender_name' => 'Nurse Esi', 'patient_name' => 'Kofi Boateng', 'patient_phone' => '0244000111', 'reference' => 'F-17',
            'od_sph' => '-1.25', 'od_cyl' => '-0.50', 'od_axis' => '90', 'os_sph' => '-1.00', 'pd' => '62', 'lens_type' => 'Single vision',
            'frame_choice' => 'patient_chooses', 'urgency' => 'normal'];
    }

    public function test_a_clinic_not_on_nexus_orders_and_follows_jobs_with_a_link_and_pin(): void
    {
        [$partner, $token, $pin] = $this->orderPage();
        app(TenantContext::class)->clear();
        auth()->logout();

        // Without the PIN: only the PIN form; nothing about orders. A wrong link is not found.
        $this->get(route('order-page.show', $token))->assertOk()->assertSee('Enter your PIN')->assertDontSee('Your orders')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/order/'.str_repeat('A', 40))->assertNotFound();
        $this->post(route('order-page.send', $token), $this->pageOrder())->assertRedirect(route('order-page.show', $token));
        $this->assertSame(0, OpticalOrderRequest::count());

        $this->post(route('order-page.pin', $token), ['pin' => $pin])->assertRedirect(route('order-page.show', $token));
        $this->get(route('order-page.show', $token))->assertSee('Your orders')->assertSee('Send order')->assertSee('Check lenses');

        // A cylinder needs an axis; then the order goes to Incoming Orders.
        $this->post(route('order-page.send', $token), $this->pageOrder(['od_axis' => '']))->assertSessionHasErrors('od_axis');
        $this->post(route('order-page.send', $token), $this->pageOrder())->assertSessionHasNoErrors();
        $request = OpticalOrderRequest::sole();
        $this->assertSame(['page', null, 'Nurse Esi', 'Kofi Boateng', 'sent'], [$request->source, $request->sender_clinic_id, $request->sender_name, $request->patient_name, $request->status]);
        $this->assertEquals([-1.25, -0.5, 90], [$request->rx['od']['sph'], $request->rx['od']['cyl'], $request->rx['od']['axis']]);

        // The optical centre asks a question; they answer on the page.
        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->assertSee('Roadside Clinic (ordering page, Nurse Esi)')
            ->call('open', $request->id)->set('question', 'Which frame size?')->call('sendQuestion')->assertHasNoErrors();
        app(TenantContext::class)->clear();
        auth()->logout();
        $this->get(route('order-page.show', $token))->assertSee('Which frame size?');
        $this->post(route('order-page.answer', [$token, $request->id]), ['answer' => 'Medium'])->assertSessionHasNoErrors();
        $this->assertSame(['sent', 'Medium'], [$request->fresh()->status, $request->fresh()->query_answer]);

        // Priced in the order form: placed straight away as a partner job (no quote on the page).
        $this->as('optical');
        Livewire::withQueryParams(['request_id' => $request->id])->test(OpticalOrderCreateComponent::class)
            ->set('frame_source', 'custom')->set('frame_model_number', 'Black metal')->set('frame_price', 250)
            ->set('lens_fulfilment_source', 'customer')->set('lens_price', 0)->call('createOrder')->assertHasNoErrors();
        $request->refresh();
        $job = LensOrder::findOrFail($request->lens_order_id);
        $this->assertSame(['accepted', 'Pending', 250.0, $partner->id], [$request->status, $job->status, (float) $job->total, (int) $job->partner_clinic_id]);
        app(OpticalOrderWorkflowService::class)->transition($job->id, 'Sent to Lab');

        app(TenantContext::class)->clear();
        auth()->logout();
        $this->get(route('order-page.show', $token))->assertSee('Sent to Lab')->assertSee($job->order_id);
    }

    public function test_wrong_pins_lock_the_page_and_a_new_pin_or_link_signs_everyone_out(): void
    {
        [$partner, $token, $pin] = $this->orderPage();
        $optical = auth()->user();
        app(TenantContext::class)->clear();
        auth()->logout();

        foreach (range(1, 4) as $try) {
            $this->post(route('order-page.pin', $token), ['pin' => '000001'])->assertSessionHasErrors('pin');
        }
        $this->post(route('order-page.pin', $token), ['pin' => '000001'])->assertSessionHasErrors(['pin' => 'Too many wrong PINs. The page is locked for 15 minutes.']);
        // Locked: even the right PIN waits.
        $this->post(route('order-page.pin', $token), ['pin' => $pin])->assertSessionHasErrors('pin');
        $this->travel(16)->minutes();
        $this->post(route('order-page.pin', $token), ['pin' => $pin])->assertSessionHasNoErrors();
        $this->get(route('order-page.show', $token))->assertSee('Your orders');

        // A new PIN signs this browser out.
        $this->as('optical', $optical);
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)->set('pagePin', '482913')->call('setOrderPage', $partner->id)->assertHasNoErrors();
        app(TenantContext::class)->clear();
        auth()->logout();
        $this->get(route('order-page.show', $token))->assertSee('Enter your PIN');
        $this->post(route('order-page.pin', $token), ['pin' => '482913'])->assertSessionHasNoErrors();

        // A new link: the old one is gone. Turning it off: gone too.
        $this->as('optical', $optical);
        Livewire::test(PartnerClinicsComponent::class)->call('newOrderPageLink', $partner->id);
        $newToken = $partner->fresh()->page_token;
        $this->assertNotSame($token, $newToken);
        auth()->logout();
        $this->get(route('order-page.show', $token))->assertNotFound();
        $this->as('optical', $optical);
        Livewire::test(PartnerClinicsComponent::class)->call('disableOrderPage', $partner->id);
        auth()->logout();
        $this->get(route('order-page.show', $newToken))->assertNotFound();

        // Only managers turn it on.
        [$clinic, $branch] = $this->clinics['optical'];
        $this->as('optical', $this->staff($clinic, $branch, 'Secretary', 'Desk'));
        Livewire::test(PartnerClinicsComponent::class)->call('setOrderPage', $partner->id)->assertForbidden();
    }

    public function test_each_page_sees_only_its_own_orders_and_they_move_to_the_clinic_when_it_links(): void
    {
        [$roadside, $token, $pin] = $this->orderPage('Roadside Clinic');
        [$other, $otherToken, $otherPin] = $this->orderPage('Hill Eye Clinic');
        app(TenantContext::class)->clear();
        auth()->logout();

        $this->post(route('order-page.pin', $otherToken), ['pin' => $otherPin]);
        $this->post(route('order-page.send', $otherToken), $this->pageOrder(['patient_name' => 'Secret Patient']));
        $this->post(route('order-page.pin', $token), ['pin' => $pin]);
        $this->post(route('order-page.send', $token), $this->pageOrder());
        $this->get(route('order-page.show', $token))->assertSee('Kofi Boateng')->assertDontSee('Secret Patient');
        // Another page's order can't be cancelled from this page.
        $foreign = OpticalOrderRequest::where('patient_name', 'Secret Patient')->sole();
        $this->post(route('order-page.cancel', [$token, $foreign->id]))->assertNotFound();
        $this->assertSame('sent', $foreign->fresh()->status);

        // Hill Eye Clinic joins Nexus and links: its page order moves to its account, the page closes.
        $this->as('optical');
        $invite = app(OpticalLinkService::class)->createInvite($other->fresh(), auth()->user());
        $this->as('clinic');
        app(OpticalLinkService::class)->acceptInvite($invite->code, auth()->user());
        [$clinic] = $this->clinics['clinic'];
        $this->assertSame((int) $clinic->id, (int) $foreign->fresh()->sender_clinic_id);
        $this->assertFalse($other->fresh()->hasOrderPage());
        Livewire::test(SentToOpticalComponent::class)->assertSee('Secret Patient');
        auth()->logout();
        app(TenantContext::class)->clear();
        $this->get(route('order-page.show', $otherToken))->assertNotFound();
        // Roadside's page is untouched.
        $this->get(route('order-page.show', $token))->assertSee('Kofi Boateng');
    }

    /* ---------------------------------------------------------------- Check lenses on the ordering page (19 Nov 2026) */

    /** Stock lenses at the optical centre: "Clear" has both eyes of the page order, "Blue" only the right one. */
    public function test_the_doctor_sees_lens_availability_without_holding_counts_or_trade_prices(): void
    {
        $partner = $this->linked();
        $partner->forceFill(['trade_lens_pct' => 10])->save();
        $this->as('optical');
        $this->pageLensStock();
        $rx = ['od' => ['sph' => '-1.25', 'cyl' => '-0.50', 'axis' => '180'], 'os' => ['sph' => '-1.00', 'cyl' => null]];
        $service = app(\App\Services\Optical\DoctorLensAvailability::class);

        // Off until the owner turns it on.
        $this->assertSame([], $service->sources());
        \App\Models\Setting::getSettings()->update(['doctors_see_lens_stock' => true]);

        // Its own shop: prices for the owner; a doctor sees them only with "Doctors see Optical Suite lens prices".
        $this->assertSame([['id' => 'here', 'name' => 'Our optical shop']], $service->sources());
        $own = collect($service->check('here', $rx, 'Single Vision')['rows'])->keyBy('stock');
        $this->assertSame(110.0, $own['in_stock']['price']);
        [$opticalClinic, $opticalBranch] = $this->clinics['optical'];
        $doctor = $this->staff($opticalClinic, $opticalBranch, 'Doctor', 'Dr Optics');
        $this->as('optical', $doctor);
        \App\Models\Setting::getSettings()->update(['doctors_see_prices' => true, 'doctors_see_inhouse_lens_prices' => true]);
        $this->assertNull(collect($service->check('here', $rx)['rows'])->first()['price']);
        \App\Models\Setting::getSettings()->update(['doctors_see_optical_lens_prices' => true]);
        $this->assertSame(110.0, collect($service->check('here', $rx)['rows'])->keyBy('stock')['in_stock']['price']);
        \App\Models\Setting::getSettings()->update(['doctors_see_prices' => false]);
        $this->assertNull(collect($service->check('here', $rx)['rows'])->first()['price']);

        // The linked clinic: its owner turns the box on; the centre must also share its stock with this clinic.
        $this->as('clinic');
        \App\Models\Setting::getSettings()->update(['doctors_see_lens_stock' => true]);
        $this->assertSame([], $service->sources());
        $this->as('optical');
        Livewire::test(PartnerClinicsComponent::class)->call('toggleShareLensStock', $partner->id);
        $this->assertTrue($partner->fresh()->share_lens_stock);
        $this->as('clinic');

        // Its doctor: the centre, In stock / One eye in stock, no trade prices, no counts.
        $this->assertSame([['id' => 'p:'.$partner->id, 'name' => 'Bright Optics']], $service->sources());
        $result = $service->check('p:'.$partner->id, $rx, 'Single Vision');
        $this->assertSame('Bright Optics', $result['source']);
        $this->assertNull($result['error']);
        $this->assertSame(['in_stock', 'one_eye'], array_column($result['rows'], 'stock'));
        $this->assertSame([null, null], array_column($result['rows'], 'price'));
        $this->assertSame(['label', 'stock', 'eye', 'price'], array_keys($result['rows'][0]));
        // One eye in stock names which: here the right eye's lens is in stock, the left is ordered in.
        $this->assertSame('od', $result['rows'][1]['eye']);
        $this->assertSame('OD in stock · OS order in', \App\Services\Optical\DoctorLensAvailability::stockText('one_eye', 'od'));

        // On the Refraction tab it runs by itself for the powers entered, once per prescription, and holds nothing.
        $component = new \App\Livewire\Doctor\PatientRecordsComponent;
        $component->state = ['subjective_od_sphere' => '-1.25', 'subjective_od_cylinder' => '-0.50', 'subjective_os_sphere' => '-1.00', 'lensType' => 'Single Vision', 'dispensing_required' => true];
        $component->checkLensAvailability();
        $this->assertSame('p:'.$partner->id, $component->lensCheckSource);
        $this->assertCount(2, $component->lensAvailability['rows']);
        $this->assertSame($component->lensAvailabilityKey(), $component->lensAvailabilityFor);
        $this->assertSame(0, \App\Models\OpticalOrderLensLine::withoutGlobalScopes()->count());
        $this->assertSame(0, OpticalOrderRequest::withoutGlobalScopes()->count());

        // No sphere yet: nothing to check. A place that is gone: a plain message.
        $this->assertSame([], $service->check('p:'.$partner->id, ['od' => ['sph' => null], 'os' => ['sph' => '-1.00']])['rows']);
        $this->assertSame('This optical centre is not available any more.', $service->check('p:999999', $rx)['error']);
    }

    private function pageLensStock(): void
    {
        $receive = fn (string $range, string $sphere, string $power, int $price) => app(\App\Services\OpticalLensReceivingService::class)->receive(
            ['range' => $range, 'design' => 'Single Vision', 'index' => '1.56', 'coating' => 'AR', 'diameter' => 65, 'sphere' => $sphere, 'power' => $power],
            1, ['unit_cost' => 20, 'unit_price' => $price]);
        $receive('Clear', '-1.25', '-0.50', 60);
        $receive('Clear', '-1.00', '0.00', 50);
        $receive('Blue', '-1.25', '-0.50', 90);
    }

    private function signOutAndOpen(string $token, string $pin): void
    {
        app(TenantContext::class)->clear();
        auth()->logout();
        $this->post(route('order-page.pin', $token), ['pin' => $pin])->assertSessionHasNoErrors();
    }

    public function test_the_ordering_page_checks_lenses_shows_trade_prices_and_holds_the_pick(): void
    {
        [$partner, $token, $pin] = $this->orderPage();
        $partner->forceFill(['trade_lens_pct' => 10])->save();
        $this->pageLensStock();
        $this->signOutAndOpen($token, $pin);
        $check = fn () => $this->postJson(route('order-page.lenses', $token), $this->pageOrder())->assertOk()->json();

        // Both eyes in stock for Clear, only the right for Blue; prices per pair after the 10% trade discount.
        $result = $check();
        $this->assertTrue($result['prices']);
        $options = collect($result['options'])->keyBy(fn ($o) => str_starts_with($o['label'], 'Clear') ? 'clear' : 'blue');
        $this->assertSame(['In stock', 'In stock', 99.0], [$options['clear']['od'], $options['clear']['os'], (float) $options['clear']['price']]);
        $this->assertSame(['In stock', 'Order in'], [$options['blue']['od'], $options['blue']['os']]);
        // Never the stock counts or product ids.
        $this->assertSame(['key', 'label', 'od', 'os', 'price'], array_keys($result['options'][0]));
        $this->postJson(route('order-page.lenses', $token), ['od_sph' => '', 'os_sph' => ''])->assertOk()->assertJsonPath('message', 'Type the prescription first.');

        // Sending with a pick: it travels with the order and holds both Clear lenses.
        $this->post(route('order-page.send', $token), $this->pageOrder(['lens_choice' => $options['clear']['key']]))->assertSessionHasNoErrors();
        $request = OpticalOrderRequest::sole();
        $this->assertSame(['Single Vision', 99.0, 'stock', 'stock'], [$request->lens_choice['lens_type'], (float) $request->lens_choice['price'],
            $request->lens_choice['eyes']['od']['source'], $request->lens_choice['eyes']['os']['source']]);
        $this->assertSame([$options['blue']['key']], collect($check()['options'])->pluck('key')->all(), 'the picked lenses are held');
        $this->post(route('order-page.send', $token), $this->pageOrder(['patient_name' => 'Ama Owusu', 'lens_choice' => $options['clear']['key']]))
            ->assertSessionHasErrors('lens_choice');
        $this->assertSame(1, OpticalOrderRequest::count());

        // The optical centre sees the pick, and its own hold does not stop it using those lenses for the job.
        $this->as('optical');
        Livewire::test(IncomingRequestsComponent::class)->call('open', $request->id)->assertSee('Picked on their page')->assertSee('R held from stock');
        Livewire::withQueryParams(['request_id' => $request->id])->test(OpticalOrderCreateComponent::class)
            ->assertSet('wantedLens', 'Single Vision|AR')->call('checkLensAvailability')->assertSet('stock_lens_key', $options['clear']['key']);

        // Hidden prices: the check still lists the lenses, without a price.
        $partner->forceFill(['page_show_prices' => false])->save();
        $this->signOutAndOpen($token, $pin);
        $hidden = $check();
        $this->assertFalse($hidden['prices']);
        $this->assertNull($hidden['options'][0]['price']);

        // Cancelling the order frees the lenses.
        $this->post(route('order-page.cancel', [$token, $request->id]))->assertSessionHasNoErrors();
        $this->assertCount(2, $check()['options']);
    }

    public function test_the_optical_centre_switches_prices_off_for_one_partner(): void
    {
        [$partner] = $this->orderPage();
        $this->assertTrue($partner->fresh()->page_show_prices);
        Livewire::test(PartnerClinicsComponent::class)->call('openPartner', $partner->id)->assertSee('Show lens prices on their page')
            ->call('toggleOrderPagePrices', $partner->id);
        $this->assertFalse($partner->fresh()->page_show_prices);
    }

    /* ---------------------------------------------------------------- review fixes 28 Nov 2026 */

    public function test_a_job_stopped_and_charged_cannot_be_sent_for_a_remake(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner, 300);
        $this->as('clinic');
        app(OpticalLinkService::class)->askCancel($job, 'Patient travelled', auth()->user());
        $this->as('optical');
        app(OpticalLinkService::class)->acceptCancel($job->fresh(), auth()->user(), true);

        $job->refresh();
        $this->assertSame('Collected', $job->order_status);
        $this->assertFalse($job->canAskRemake());
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('setTab', 'accepted')->assertDontSeeHtml('wire:click="startRemake('.$job->id.')"');
    }

    public function test_approving_a_quote_by_hand_keeps_the_clinic_within_its_credit_limit(): void
    {
        $partner = $this->linked();
        $this->as('optical');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setTerms($partner, ['credit' => '300'], auth()->user());
        $request = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($request, 400)->assertHasNoErrors();

        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('approveQuote', $request->id)
            ->assertHasErrors('quote')->assertSee('over the credit limit');
        $this->assertSame('quoted', $request->fresh()->status);

        // Within the limit it is approved as before.
        $this->as('optical');
        app(\App\Services\OpticalLinks\OpticalLinkTermsService::class)->setTerms($partner, ['credit' => '500'], auth()->user());
        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->call('approveQuote', $request->id)->assertHasNoErrors();
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_patient_lookups_are_capped_per_person_per_hour(): void
    {
        $partner = $this->linked();
        $this->refraction();
        $this->as('clinic');
        app(OpticalLinkService::class)->setPatientLookup($partner->id, true, auth()->user());

        $user = $this->as('optical');
        $this->assertCount(1, app(OpticalLinkService::class)->lookupPatients($partner->id, '0201234567', $user));
        $limiter = 'optical-lookup:'.$user->id.':'.$partner->id;
        for ($i = 1; $i < OpticalLinkService::LOOKUPS_PER_HOUR; $i++) \Illuminate\Support\Facades\RateLimiter::hit($limiter, 3600);
        try {
            app(OpticalLinkService::class)->lookupPatients($partner->id, '0201234567', $user);
            $this->fail('Looked up more patients than the hourly cap.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('in the last hour', $e->errors()['lookupQuery'][0]);
        }
        // Another member of staff has their own count.
        [$clinic, $branch] = $this->clinics['optical'];
        $colleague = $this->as('optical', $this->staff($clinic, $branch, 'Super Admin', 'Optical colleague'));
        $this->assertCount(1, app(OpticalLinkService::class)->lookupPatients($partner->id, '0201234567', $colleague));
    }

    public function test_relinking_through_another_partner_record_keeps_the_old_jobs_on_one_account(): void
    {
        $partner = $this->linked();
        $this->acceptedJob($partner, 300);
        $this->as('clinic');
        app(OpticalLinkService::class)->setLinkStatus($partner, 'ended', auth()->user());

        // The centre invites from a new partner record: refused, the old jobs would drop off the clinic's side.
        $this->as('optical');
        $other = OpticalPartnerClinic::create(['name' => 'Hill Eye (new)', 'phone' => '0240000009', 'billing_terms' => 'on_account']);
        $invite = app(OpticalLinkService::class)->createInvite($other, auth()->user());
        $this->as('clinic');
        try {
            app(OpticalLinkService::class)->acceptInvite($invite->code, auth()->user());
            $this->fail('Linked through a second partner record while the first holds jobs.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('as "Hill Eye Clinic"', $e->errors()['code'][0]);
        }
        $this->assertSame($this->clinics['clinic'][0]->id, (int) OpticalPartnerClinic::withoutGlobalScopes()->find($partner->id)->linked_clinic_id);

        // From the original record it links again, and the old job is still owed there.
        $this->as('optical');
        $invite = app(OpticalLinkService::class)->createInvite($partner->fresh(), auth()->user());
        $this->as('clinic');
        app(OpticalLinkService::class)->acceptInvite($invite->code, auth()->user());
        $this->assertSame(300.0, app(OpticalLinkPaymentService::class)->summary()->firstWhere('link.id', $partner->id)['to_pay']);
    }

    public function test_ending_a_link_closes_orders_not_yet_started_but_started_jobs_carry_on(): void
    {
        $partner = $this->linked();
        $job = $this->acceptedJob($partner, 300);
        $new = $this->send($this->refraction(), $partner->id);
        $quoted = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($quoted, 200)->assertHasNoErrors();
        $approved = $this->send($this->refraction(), $partner->id);
        $this->priceInForm($approved, 150)->assertHasNoErrors();
        $this->as('clinic');
        app(OpticalLinkService::class)->approveQuote($approved->fresh(), auth()->user());

        Livewire::test(OpticalCentresComponent::class)->call('setLink', $partner->id, 'ended');

        $this->assertSame(['rejected', 'quote_declined', 'quote_declined', 'accepted'],
            [$new->fresh()->status, $quoted->fresh()->status, $approved->fresh()->status, $job->fresh()->status]);
        $this->assertSame('The clinic ended the link.', $new->fresh()->reject_reason);
        try {
            app(OpticalLinkService::class)->approveQuote($quoted->fresh(), auth()->user());
            $this->fail('Approved a quote after the link ended.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
        }
        $this->as('optical');
        try {
            app(OpticalLinkService::class)->startJob($approved->fresh());
            $this->fail('Started a job after the link ended.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
        }
        // Its quotations wait under Quotes to be tidied away.
        Livewire::test(IncomingRequestsComponent::class)->call('setTab', 'quotes')->assertSee('Ama Mensah');
    }

    public function test_link_actions_are_recorded_and_refused_while_a_clinic_is_read_only(): void
    {
        $partner = $this->linked();
        $first = $this->send($this->refraction(), $partner->id);
        $second = $this->send($this->refraction(), $partner->id);
        $clinicId = $this->clinics['clinic'][0]->id;
        $opticalId = $this->clinics['optical'][0]->id;
        // Both on plans with the audit trail, where these lines are kept.
        foreach ([$clinicId, $opticalId] as $id) {
            $subscription = ClinicSubscription::where('clinic_id', $id)->first();
            $features = array_merge((array) $subscription->feature_snapshot, ['audit_trail']);
            $subscription->forceFill(['feature_snapshot' => $features])->save();
            SubscriptionPlan::whereKey($subscription->subscription_plan_id)->update(['features' => json_encode($features)]);
        }

        $this->as('optical');
        app(OpticalLinkService::class)->raiseQuery($first, 'Which frame colour?', auth()->user());
        app(OpticalLinkService::class)->reject($second, 'We do not make this lens', auth()->user());
        $this->as('clinic');
        app(OpticalLinkService::class)->answerQuery($first->fresh(), 'Black', auth()->user());
        app(OpticalLinkService::class)->cancel($first->fresh(), auth()->user());

        $events = fn (int $clinic) => \App\Models\AuditTrail::withoutGlobalScopes()->where('clinic_id', $clinic)->pluck('event')->all();
        foreach (['optical.query_raised', 'optical.request_rejected'] as $event) $this->assertContains($event, $events($opticalId));
        foreach (['optical.query_answered', 'optical.request_cancelled'] as $event) $this->assertContains($event, $events($clinicId));

        // A clinic whose subscription has run out can look but not act.
        $third = $this->send($this->refraction(), $partner->id);
        ClinicSubscription::where('clinic_id', $clinicId)->update(['current_period_ends_at' => now()->subDays(2)]);
        app(\App\Services\SubscriptionService::class)->forgetCurrent();
        $this->as('clinic');
        try {
            app(OpticalLinkService::class)->cancel($third, auth()->user());
            $this->fail('A read-only clinic cancelled a request.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('sent', $third->fresh()->status);
    }

    public function test_a_job_started_from_a_patient_lookup_says_so_on_the_clinics_side(): void
    {
        $partner = $this->linked();
        $refraction = $this->refraction();
        $this->as('clinic');
        app(OpticalLinkService::class)->setPatientLookup($partner->id, true, auth()->user());
        $this->as('optical');
        app(OpticalLinkService::class)->requestFromLookup($partner->id, $refraction->id, auth()->user());

        $this->as('clinic');
        Livewire::test(SentToOpticalComponent::class)->assertSee('Started at Bright Optics from your records')
            ->assertDontSee('Bright Optics owner');
    }

    public function test_wrong_pins_lock_only_the_device_they_come_from_until_too_many_overall(): void
    {
        [$partner, $token, $pin] = $this->orderPage();
        $service = app(\App\Services\OpticalLinks\OpticalOrderPageService::class);
        $wrong = fn (string $device) => (function () use ($service, $partner, $device) {
            try { $service->checkPin($partner->fresh(), '000001', $device); } catch (ValidationException $e) { return $e->errors()['pin'][0]; }
            return null;
        })();

        foreach (range(1, 5) as $try) $last = $wrong('10.0.0.1');
        $this->assertStringContainsString('locked for 15 minutes', $last);
        // That device waits even with the right PIN; the partner's own desk signs in.
        try {
            $service->checkPin($partner->fresh(), $pin, '10.0.0.1');
            $this->fail('A locked device signed in.');
        } catch (ValidationException) {
        }
        $service->checkPin($partner->fresh(), $pin, '10.0.0.2');

        // Wrong tries from many devices together lock the whole page for an hour.
        foreach (range(1, \App\Services\OpticalLinks\OpticalOrderPageService::MAX_TRIES_ALL) as $try) $last = $wrong('10.1.0.'.$try);
        $this->assertStringContainsString('locked for an hour', $last);
        try {
            $service->checkPin($partner->fresh(), $pin, '10.0.0.2');
            $this->fail('Signed in while the whole page is locked.');
        } catch (ValidationException) {
        }
        $this->travel(61)->minutes();
        $service->checkPin($partner->fresh(), $pin, '10.0.0.2');
        $this->assertNull($partner->fresh()->page_locked_until);
    }
}
