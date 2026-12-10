<?php

namespace App\Livewire\Optical;

use App\Models\LensOrder;
use App\Support\PaymentMethods;
use App\Models\OpticalCategory;
use App\Models\Refractions;
use App\Models\Product;
use App\Models\OpticalProduct;
use App\Models\Patient;
use App\Models\OpticalPrescription;
use App\Models\OpticalSetting;
use App\Models\OpticalService;
use App\Models\OpticalPartnerClinic;
use App\Services\OpticalOrderService;
use App\Services\OpticalLensAvailabilityService;
use App\Services\OpticalOrderWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class OpticalOrderCreateComponent extends Component
{
    public $currentStep = 1;
    public ?int $editingQuotationId = null;
    #[\Livewire\Attributes\Locked]
    public ?int $remakeOfId = null;
    public string $remake_reason = '';
    public string $remake_charge = '';
    /** An order sent online by a linked clinic (OpticalOrderRequest) that this form is pricing. */
    #[\Livewire\Attributes\Locked]
    public ?int $linkRequestId = null;
    /** Incoming orders ticked for Accept & price after this one (8 Dec 2026): each Save opens the next. */
    #[\Livewire\Attributes\Locked]
    public array $linkQueue = [];
    #[\Livewire\Attributes\Locked]
    public int $linkQueueDone = 0;
    /**
     * One screen instead of the 7 steps (10 Dec 2026): an order from a linked clinic whose patient brings the frame
     * needs only the lens and its price checked. "Edit in full form" turns it off.
     */
    public bool $quickReview = false;
    /** Patient lookup at a linked clinic whose owner allows it (21 Nov 2026): the clinic, the number typed, what was found. */
    public $lookupPartnerId = '';
    public string $lookupQuery = '';
    public ?array $lookupResults = null;
    /** Set while saving: the clinic's auto-approve limit covered the quote, so the job started at once. */
    private bool $linkAutoStarted = false;

    // Step 1: Customer
    public $patient_id;
    public string $customerSearch = '';
    public $customer_name;
    public $customer_phone;
    public string $reference = '';
    public string $order_source = 'in_clinic';
    public $partner_id;
    public string $partnerSearch = '';
    public string $work_type = 'prescription';
    public string $bill_to = 'customer';
    public string $partner_clinic_name = '';
    public array $service_lines = [];

    // Step 2: Prescr (Rx)
    public $refraction_id;
    public $optical_prescription_id;
    public $frame_product_id;
    public $lens_product_id;
    public $frame_optical_product_id;
    public $lens_optical_product_id;
    public $optical_category_id;
    public $rx_od_sph = '';
    public $rx_od_cyl = '';
    public $rx_od_axis = '';
    public $rx_od_add = '';
    public $rx_od_hgt = '';
    public $rx_od_pd = '';
    
    public $rx_os_sph = '';
    public $rx_os_cyl = '';
    public $rx_os_axis = '';
    public $rx_os_add = '';
    public $rx_os_hgt = '';
    public $rx_os_pd = '';

    // Step 3: Frame
    public string $frame_source = 'custom';
    public $frame_model_number = '';
    public $frame_structure = 'Full Frame';
    public $frame_price = 0;

    // Step 4: Lenses
    public $lens_type = 'Single Vision';
    public $lens_index = '1.56';
    public $progressive_brand = 'Advance';
    public $base_color = 'White';
    public $lens_coatings = '';
    public $lens_price = 0;
    public string $stock_coating = 'AR';
    /** The chosen stock lens's form ('' = Standard). */
    public string $stock_form = '';
    /** New orders start on branch stock; the lens choice resets to it when the prescription changes. */
    public string $lens_fulfilment_source = 'stock';
    public array $lensAvailability = [];
    public array $stockLensOptions = [];
    public string $stock_lens_key = '';
    /** The lens the customer wants, "design|coating" (e.g. "Single Vision|Photo AR"); '' = any stocked lens. */
    public string $wantedLens = '';
    /** Stock option key of the lens a partner clinic picked on its ordering page; Check availability selects it. */
    public string $pickedLensKey = '';
    /** Typed price of each special-order eye of the chosen stock lens (it has no stock price). */
    public array $specialPrices = ['od' => '', 'os' => ''];
    /** The lens a whole pair was switched to special order for, shown with the special-order price. */
    public string $specialOrderLens = '';
    /** How a special-ordered lens moved the pickup date (or why it could not), shown with the lens and the date. */
    public string $leadTimeNote = '';

    // Step 5: Fitting / Lab Details (Matches screenshot)
    public $segment_height = '';
    public $pickUpDate;
    public $lab_instructions = '';

    // Step 6: Pricing
    public $glazing_fee = 0;
    public $discount_amount = 0.00;

    // Step 7: Deposit
    public $paid_amount = 0;
    public $payment_method = 'cash';
    public $deposit_reference = '';

    // Step 8: Review & Notes
    public $notes = '';

    /** A job made from an ordering-page order uses the lens that order held: it is not counted against itself. */
    public function boot(): void
    {
        if ($this->linkRequestId) app()->instance(OpticalLensAvailabilityService::IGNORE_REQUEST_HOLD, (int) $this->linkRequestId);
    }

    public function mount()
    {
        $this->payment_method = PaymentMethods::first(PaymentMethods::OPTICAL);
        OpticalService::ensureTemplates();
        $this->order_source = \App\Support\OpticalMode::opticalOnly() ? 'walk_in' : 'in_clinic';
        $this->pickUpDate = now()->addDays(5)->format('Y-m-d');
        if (request()->filled('quotation_id')) {
            $this->loadQuotation((int) request('quotation_id'));
            return;
        }
        if (request()->filled('request_id') && request()->filled('queue')) {
            $this->linkQueue = collect(explode(',', (string) request('queue')))->map(fn ($id) => (int) $id)->filter()->unique()->take(100)->values()->all();
            $this->linkQueueDone = max(0, (int) request('done'));
        }
        if (request()->filled('remake_of')) {
            $this->loadRemake((int) request('remake_of'));
            // A remake a linked clinic asked for: the job also answers their request.
            if (request()->filled('request_id')) $this->loadLinkRequest((int) request('request_id'));
            return;
        }
        if (request()->filled('request_id')) {
            $this->loadLinkRequest((int) request('request_id'));
            return;
        }
        if (request()->filled('partner_id')) {
            $this->changeOrderSource('partner');
            $this->choosePartner((int) request('partner_id'));
        }
        if (request()->filled('patient_id')) $this->choosePatient((int) request('patient_id'));
        if (request()->filled('refraction_id')) $this->chooseRefraction((int) request('refraction_id'));
        if (request()->filled('prescription_id')) $this->choosePrescription((int) request('prescription_id'));
    }

    public function choosePatient($id): void
    {
        $this->resetValidation();
        if (! $id) {
            $this->patient_id = null;
            $this->customer_name = $this->customer_phone = '';
            $this->clearPrescription();
            return;
        }
        $patient = Patient::findOrFail((int) $id);
        $this->order_source = 'in_clinic';
        $this->patient_id = $patient->id;
        $this->customer_name = $patient->name;
        $this->customer_phone = $patient->contact;
        $this->customerSearch = '';
        $this->clearPrescription();
    }

    public function updatedOrderSource(): void
    {
        $this->resetRequesterForSource();
    }

    public function changeOrderSource(string $source): void
    {
        abort_unless(in_array($source, ['in_clinic', 'partner', 'walk_in'], true), 422);
        $this->order_source = $source;
        $this->resetRequesterForSource();
    }

    public function changeBillTo(string $billTo): void
    {
        abort_unless(in_array($billTo, ['customer', 'partner'], true), 422);
        $this->bill_to = $billTo;
        $this->resetValidation(['bill_to', 'customer_name', 'reference', 'partner_clinic_name']);
    }

    public function changeWorkType(string $workType): void
    {
        abort_unless(in_array($workType, ['prescription', 'service'], true), 422);
        $this->work_type = $workType;
        $this->resetValidation();
    }

    public function nextStepWithRequester(array $requester): void
    {
        $this->applyRequester($requester);
        $this->nextStep();
    }

    /** Step 1's fields stay in the browser until Next; changing the work type sends them early so the service list can show. */
    public function syncRequester(array $requester): void
    {
        $this->applyRequester($requester);
        $this->resetValidation();
    }

    public function saveQuotationWithRequester(array $requester)
    {
        $this->applyRequester($requester);
        if ($this->needsRx()) {
            throw ValidationException::withMessages(['quotation' => 'Enter the prescription and lenses on step 2 first, then save the quotation.']);
        }
        return $this->saveAsQuotation();
    }

    private function applyRequester(array $requester): void
    {
        // A missing or odd value keeps the form's own choice; the step's validation then names the field, rather than a bare 422 page.
        $source = (string) ($requester['order_source'] ?? '');
        if (! in_array($source, ['in_clinic', 'partner', 'walk_in'], true)) $source = $this->order_source;

        // Switched away from a patient in the browser: their prescription is not this customer's.
        if ($source !== 'in_clinic' && $this->patient_id) {
            $this->patient_id = null;
            $this->clearPrescription();
        }
        $this->order_source = $source;
        $this->work_type = in_array(($requester['work_type'] ?? ''), ['prescription', 'service'], true)
            ? $requester['work_type'] : 'prescription';
        $this->bill_to = in_array(($requester['bill_to'] ?? ''), ['customer', 'partner'], true)
            ? $requester['bill_to'] : 'customer';

        if ($source === 'partner') {
            $partnerId = filter_var($requester['partner_id'] ?? null, FILTER_VALIDATE_INT);
            $partner = $partnerId ? OpticalPartnerClinic::where('is_active', true)->find($partnerId) : null;
            $this->partner_id = $partner?->id;
            $this->partner_clinic_name = $partner?->name ?? '';
            $this->patient_id = null;
        }

        $this->customer_name = trim((string) ($requester['customer_name'] ?? ''));
        $this->customer_phone = trim((string) ($requester['customer_phone'] ?? ''));
        $this->reference = trim((string) ($requester['reference'] ?? ''));
    }

    #[On('optical-order-source-changed')]
    public function handleOrderSourceChanged(string $source): void
    {
        $this->changeOrderSource($source);
    }

    private function resetRequesterForSource(): void
    {
        $this->resetValidation();
        $this->patient_id = null;
        $this->partner_id = null;
        $this->customerSearch = '';
        $this->partnerSearch = '';
        $this->customer_name = '';
        $this->customer_phone = '';
        $this->partner_clinic_name = '';
        $this->bill_to = $this->order_source === 'partner' ? 'partner' : 'customer';
        $this->clearPrescription();
    }

    public function choosePartner(int $id): void
    {
        $this->resetValidation();
        $partner = OpticalPartnerClinic::where('is_active', true)->findOrFail($id);
        $this->order_source = 'partner';
        $this->partner_id = $partner->id;
        $this->partner_clinic_name = $partner->name;
        $this->partnerSearch = '';
        $this->customerSearch = '';
        $this->patient_id = null;
        $this->clearPrescription();
        $this->bill_to = 'partner';
    }

    /** Fill the form from an order a linked clinic sent: partner, wearer, reference, Rx and notes. */
    private function loadLinkRequest(int $id): void
    {
        $request = app(\App\Services\OpticalLinks\OpticalLinkService::class)->incomingRequest($id);
        if ($request->status !== 'sent') {
            session()->flash('error', 'That request is no longer waiting to be accepted.');
            $this->redirectRoute('optical.requests', navigate: true);
            return;
        }
        if ($this->remakeOfId) {
            // Remake: the original job already filled the form; only check it is the job the clinic means.
            $original = $request->remakeOf;
            abort_unless($request->isRemake() && $original && (int) $original->lens_order_id === (int) $this->remakeOfId, 404);
            $this->linkRequestId = $request->id;
            $this->paid_amount = 0;
            $this->remake_reason = (string) $request->remake_reason;
            $this->updatedRemakeReason();
            $this->notes = collect(['Remake asked for by '.$request->senderLabel().': '.(\App\Models\LensOrder::REMAKE_REASONS[$request->remake_reason] ?? $request->remake_reason), $request->notes])->filter()->implode("\n");
            return;
        }
        $this->linkRequestId = $request->id;
        app()->instance(OpticalLensAvailabilityService::IGNORE_REQUEST_HOLD, (int) $request->id);
        $this->paid_amount = 0;
        $this->changeOrderSource('partner');
        $this->choosePartner((int) $request->optical_partner_clinic_id);
        $this->bill_to = 'partner';
        $this->customer_name = $request->patient_name;
        $this->customer_phone = $request->patient_phone;
        $this->reference = (string) $request->sender_reference;
        $this->fillMeasurements((array) $request->rx);
        if ($request->lens_type) $this->lens_type = $request->lens_type;
        if (in_array($request->frame_choice, \App\Models\OpticalOrderRequest::BRINGS_FRAME, true)) {
            $this->frame_source = 'customer';
            $this->frame_model_number = trim((string) $request->frame_notes) !== '' ? mb_substr(trim((string) $request->frame_notes), 0, 255) : 'Customer-supplied frame';
            $this->quickReview = $this->work_type === 'prescription';
        }
        // The lens wanted (10 Dec 2026): the line the clinic chose, else the lens it held, else the line that fits the
        // doctor's wording. Never a default the clinic didn't ask for: with none, the choice is left to staff.
        $pick = (array) ($request->lens_choice ?? []);
        $lines = $this->wantedLensChoices();
        $wanted = $request->lens_line && isset($lines[$request->lens_line]) ? $request->lens_line
            : ($pick ? \App\Support\Optical\LensLines::keyOf($pick) : \App\Support\Optical\LensLines::match($lines, $request->lens_type, (array) $request->rx));
        $this->wantedLens = $wanted && isset($lines[$wanted]) ? $wanted : '';
        if ($pick) $this->pickedLensKey = app(OpticalLensAvailabilityService::class)->normalizeKey((string) ($pick['key'] ?? ''));
        if ($this->wantedLens !== '') {
            [$design, $coating, $form] = array_pad(explode('|', $this->wantedLens, 3), 3, '');
            [$this->lens_type, $this->stock_coating, $this->stock_form] = [$design, $coating, $form];
        }
        if (! $pick && $request->lens_line_stock === 'order_in' && $this->wantedLens !== '') {
            // Not in stock for these powers when the clinic sent it: a special order, priced here.
            $this->lens_fulfilment_source = 'external';
            $this->specialOrderLens = $lines[$this->wantedLens];
        } elseif ($this->lens_fulfilment_source === 'stock' && $this->wantedLens !== '') {
            // 8 Dec 2026: check stock straight away, so the lens held for this order (or the only one of its line) is selected.
            try { $this->checkLensAvailability(); } catch (ValidationException) { $this->resetErrorBag(); }
        }
        $this->notes = collect([
            $request->urgency === 'urgent' ? 'URGENT' : null,
            $pick ? 'Clinic picked: '.($pick['label'] ?? 'a lens').(isset($pick['price']) ? ' (estimate '.number_format((float) $pick['price'], 2).' a pair after trade %'.(empty($pick['price_shown']) ? ', not shown to them' : '').')' : '') : null,
            $request->lens_notes ? 'Lens: '.$request->lens_notes : null,
            'Frame: '.(\App\Models\OpticalOrderRequest::FRAME_CHOICES[$request->frame_choice] ?? $request->frame_choice).($request->frame_notes ? ' - '.$request->frame_notes : ''),
            $request->notes,
            $request->query_answer ? 'Clinic answered: '.$request->query_answer : null,
        ])->filter()->implode("\n");
    }

    public function choosePrescription($id): void
    {
        if (! $id) {
            $this->clearPrescription();
            return;
        }
        $rx = OpticalPrescription::findOrFail((int) $id);
        if ($this->patient_id && (int) $this->patient_id !== (int) $rx->patient_id) abort(404);
        $this->refuseFrontDeskOrdered($rx->refraction_id);
        $this->choosePatient($rx->patient_id);
        $this->optical_prescription_id = $rx->id;
        $this->fillMeasurements($rx->measurements ?? []);
    }

    /**
     * A clinic with both modules: the front desk (Spectacles) may already have ordered glasses from this
     * prescription. Making another here would be a second pair by mistake, so it is refused with the order number.
     */
    private function refuseFrontDeskOrdered(?int $refractionId): void
    {
        if (! $refractionId || ! ($order = Refractions::activeFrontDeskOrder($refractionId))) return;
        throw ValidationException::withMessages(['refraction_id' => "The front desk already ordered glasses from this prescription ({$order->order_id}, {$order->status}). Cancel that order on Spectacles first if this one replaces it."]);
    }

    public function chooseRefraction($id): void
    {
        if (! $id) {
            $this->clearPrescription();
            return;
        }
        abort_if(\App\Support\OpticalMode::opticalOnly(), 403);
        $rx = Refractions::with('consultation.patient')->findOrFail((int) $id);
        abort_unless($rx->dispensing_required && $rx->dispensing_authorized_at && $rx->consultation?->patient, 403);
        $this->refuseFrontDeskOrdered($rx->id);
        $this->choosePatient($rx->consultation->patient->id);
        $this->refraction_id = $rx->id;
        $this->fillMeasurements([
            'od' => ['sph' => $rx->subjective_od_sphere, 'cyl' => $rx->subjective_od_cylinder, 'axis' => $rx->subjective_od_axis, 'add' => $rx->subjective_od_add],
            'os' => ['sph' => $rx->subjective_os_sphere, 'cyl' => $rx->subjective_os_cylinder, 'axis' => $rx->subjective_os_axis, 'add' => $rx->subjective_os_add],
            'pd' => $rx->pd,
        ]);
    }

    private function fillMeasurements(array $rx): void
    {
        $this->lensAvailability = [];
        $this->stockLensOptions = [];
        $this->stock_lens_key = '';
        $this->lens_fulfilment_source = 'stock';
        foreach (['od', 'os'] as $eye) foreach (['sph', 'cyl', 'axis', 'add'] as $field) {
            $key = "rx_{$eye}_{$field}";
            $this->{$key} = data_get($rx, "{$eye}.{$field}", '');
        }
        $this->rx_od_hgt = data_get($rx, 'od.hgt', '');
        $this->rx_os_hgt = data_get($rx, 'os.hgt', '');
        $this->rx_od_pd = data_get($rx, 'od.pd', data_get($rx, 'pd', ''));
        $this->rx_os_pd = data_get($rx, 'os.pd', data_get($rx, 'pd', ''));
    }

    public function clearPrescription(): void
    {
        $this->refraction_id = null;
        $this->optical_prescription_id = null;
        foreach (['od', 'os'] as $eye) foreach (['sph', 'cyl', 'axis', 'add', 'hgt', 'pd'] as $field) {
            $this->{"rx_{$eye}_{$field}"} = '';
        }
        $this->lensAvailability = [];
        $this->stockLensOptions = [];
        $this->stock_lens_key = '';
        $this->lens_fulfilment_source = 'stock';
    }

    public function chooseOpticalCategory($id): void
    {
        $this->optical_category_id = null;
        $this->lensAvailability = [];
        $this->lens_fulfilment_source = 'stock';
        if (! $id) return;
        $this->optical_category_id = OpticalCategory::findOrFail((int) $id)->id;
    }

    public function selectFrameOpticalProduct($id): void
    {
        $this->frame_optical_product_id = null;
        $this->frame_product_id = null;
        if (! $id) return;
        $product = OpticalProduct::where('is_active', true)->findOrFail((int) $id);
        abort_unless($product->isFrame(), 404);
        $this->frame_optical_product_id = $product->id;
        $this->frame_source = 'stock';
        $this->frame_model_number = $product->name;
        $this->frame_price = $product->selling_price;
    }

    public function selectLensOpticalProduct($id): void
    {
        $this->lens_optical_product_id = null;
        $this->lens_product_id = null;
        $this->lens_fulfilment_source = 'stock';
        if (! $id) return;
        $product = OpticalProduct::where('is_active', true)->findOrFail((int) $id);
        abort_unless($product->isLens(), 404);
        // A stock lens item is one lens; stock lenses are matched per eye from the prescription.
        abort_unless($product->lens_specs === null, 404);
        $this->lens_optical_product_id = $product->id;
        $this->lens_fulfilment_source = 'catalogue';
        $this->lens_price = $product->selling_price;
    }

    /**
     * A remake re-does the lenses of ready or collected glasses: same customer
     * and prescription, the customer's existing frame, a fresh stock check.
     */
    private function loadRemake(int $id): void
    {
        $order = LensOrder::with('patient')->whereIn('status', ['Ready for Collection', 'Ready', 'Collected'])->findOrFail($id);
        $this->fillFromOrder($order);
        $this->remakeOfId = $order->id;
        $this->service_lines = [];
        $this->glazing_fee = 0;
        $this->discount_amount = 0;
        $this->frame_source = 'customer';
        $this->frame_product_id = $this->frame_optical_product_id = null;
        $this->frame_price = 0;
        $this->frame_model_number = trim(($order->frame_model_number ?: 'Frame').' (from order '.$order->order_id.')');
        $this->lens_fulfilment_source = 'stock';
        $this->stock_lens_key = '';
        $this->lensAvailability = $this->stockLensOptions = [];
        $this->notes = '';
        $this->reference = 'Remake of '.$order->order_id;
    }

    public function updatedRemakeReason(): void
    {
        if (! $this->remakeOfId || ! array_key_exists($this->remake_reason, LensOrder::REMAKE_REASONS)) return;
        $original = LensOrder::find($this->remakeOfId);
        // Suggest: our mistakes are free; defects and breakage are free under warranty.
        $free = $this->remake_reason === 'lab_error'
            || (in_array($this->remake_reason, ['defect', 'breakage'], true) && $original?->isUnderWarranty());
        $this->remake_charge = $free ? 'free' : 'charged';
    }

    public function remakeIsFree(): bool
    {
        return $this->remakeOfId !== null && $this->remake_charge === 'free';
    }

    private function loadQuotation(int $id): void
    {
        $order = LensOrder::with('patient')->findOrFail($id);
        abort_unless($order->status === 'Quotation', 404);
        $this->editingQuotationId = $order->id;
        $this->fillFromOrder($order);
    }

    private function fillFromOrder(LensOrder $order): void
    {
        $this->order_source = $order->order_source ?: 'in_clinic';
        if ($order->customer) $this->choosePatient($order->customer->id);
        else {
            $this->customer_name = $order->customer_name ?? '';
            $this->customer_phone = $order->customer_phone ?? '';
        }
        $this->order_source = $order->order_source ?: 'in_clinic';
        $this->partner_id = $order->partner_clinic_id;
        $this->optical_prescription_id = $order->optical_prescription_id;
        $this->fillMeasurements($order->rx());
        $this->frame_product_id = $order->frame_product_id;
        $this->lens_product_id = $order->lens_product_id;
        $this->frame_optical_product_id = $order->frame_optical_product_id;
        $this->lens_optical_product_id = $order->lens_optical_product_id;
        $this->frame_model_number = $order->frame_model_number;
        $this->frame_price = $order->frame_price;
        $this->lens_price = $order->lens_price;
        $this->glazing_fee = $order->glazing_fee;
        $this->discount_amount = $order->discount_amount;
        $this->pickUpDate = $order->pickUpDate;
        $details = json_decode($order->notes ?? '', true);
        $details = is_array($details) ? $details : [];
        $this->lens_type = data_get($details, 'lens_details.type', $this->lens_type);
        $this->lens_index = data_get($details, 'lens_details.index', $this->lens_index);
        $this->progressive_brand = data_get($details, 'lens_details.brand', $this->progressive_brand);
        $this->base_color = data_get($details, 'lens_details.color', $this->base_color);
        $this->lens_coatings = data_get($details, 'lens_details.coatings', $this->lens_coatings);
        $this->optical_category_id = data_get($details, 'lens_details.category_id');
        $this->stock_coating = data_get($details, 'lens_details.stock_coating', $this->stock_coating);
        $this->stock_lens_key = app(OpticalLensAvailabilityService::class)->normalizeKey((string) data_get($details, 'lens_details.stock_key', ''));
        $this->stock_form = (string) data_get($details, 'lens_details.stock_form', '');
        if ($this->stock_lens_key !== '') $this->wantedLens = rtrim($this->lens_type.'|'.$this->stock_coating.'|'.$this->stock_form, '|');
        $this->specialPrices = array_merge(['od' => '', 'os' => ''], array_map('strval', (array) data_get($details, 'lens_details.special_prices', [])));
        $this->lens_fulfilment_source = $order->lens_supply_source === 'stock'
            ? 'stock'
            : ($order->lens_supply_source === 'customer' ? 'customer' : 'external');
        // Fitting values: the docket's fitting block, falling back to older orders' single fitting height.
        $this->rx_od_pd = (string) (data_get($details, 'fitting.pd_right') ?: $this->rx_od_pd);
        $this->rx_os_pd = (string) (data_get($details, 'fitting.pd_left') ?: $this->rx_os_pd);
        $this->rx_od_hgt = (string) (data_get($details, 'fitting.hgt_right') ?: data_get($details, 'fitting.fitting_height') ?: $this->rx_od_hgt);
        $this->rx_os_hgt = (string) (data_get($details, 'fitting.hgt_left') ?: data_get($details, 'fitting.fitting_height') ?: $this->rx_os_hgt);
        $this->segment_height = data_get($details, 'fitting.segment_height', '');
        $this->lab_instructions = data_get($details, 'lab.instructions', '');
        $this->frame_structure = data_get($details, 'frame_structure', $this->frame_structure);
        $this->frame_source = data_get($details, 'frame_source', ($order->frame_product_id || $order->frame_optical_product_id) ? 'stock' : 'custom');
        $this->notes = data_get($details, 'notes', '');
        $this->deposit_reference = data_get($details, 'deposit_reference', '');
        $this->reference = data_get($details, 'reference', '');
        $this->work_type = $order->work_type ?? 'prescription';
        $this->bill_to = $order->bill_to ?? 'customer';
        $this->partner_clinic_name = $order->partner_clinic_name ?? '';
        $this->service_lines = $order->serviceLines->filter(fn ($line) => $line->optical_service_id)->map(fn ($line) => [
            'service_id' => $line->optical_service_id, 'quantity' => $line->quantity,
        ])->values()->all();
    }

    public function toggleService(int $id): void
    {
        OpticalService::where('is_active', true)->findOrFail($id);
        $index = collect($this->service_lines)->search(fn ($line) => (int) ($line['service_id'] ?? 0) === $id);
        if ($index !== false) $this->removeServiceLine((int) $index);
        else $this->service_lines[] = ['service_id' => $id, 'quantity' => 1];
    }

    public function addService(int $id): void
    {
        OpticalService::where('is_active', true)->findOrFail($id);
        if (collect($this->service_lines)->contains(fn ($line) => (int) ($line['service_id'] ?? 0) === $id)) return;
        $this->service_lines[] = ['service_id' => $id, 'quantity' => 1];
        $this->resetValidation('service_lines');
    }

    public function removeServiceLine(int $index): void
    {
        unset($this->service_lines[$index]);
        $this->service_lines = array_values($this->service_lines);
    }

    private function selectedServices()
    {
        return OpticalService::whereIn('id', collect($this->service_lines)->pluck('service_id'))->where('is_active', true)->get();
    }

    private function needsRx(): bool
    {
        return $this->work_type === 'prescription' || $this->selectedServices()->contains(fn ($service) => $service->requires_rx);
    }

    private function needsFrame(): bool
    {
        return $this->work_type === 'prescription' || $this->selectedServices()->contains(fn ($service) => $service->requires_frame);
    }

    /** A lens transfer moves the customer's own lenses: the powers help the bench check them, but are not required. */
    public function rxOptional(): bool
    {
        return ! $this->needsRx() && $this->work_type === 'service'
            && $this->selectedServices()->contains(fn ($service) => $service->code === 'lens_transfer');
    }

    private function showsRxStep(): bool
    {
        return $this->needsRx() || $this->rxOptional();
    }

    /**
     * An Owner or Manager can switch a service on and price it from the order itself,
     * so a lens transfer or repair is not blocked by an empty service list.
     */
    public function switchOnService(int $id, $price): void
    {
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403);
        $service = OpticalService::where('is_active', false)->findOrFail($id);
        $key = "servicePrices.{$id}";
        $this->resetValidation($key);
        validator(['servicePrices' => [$id => $price]], [$key => 'required|numeric|min:0|max:1000000'], [
            "{$key}.*" => "Enter a price for {$service->name} from 0 up.",
        ])->validate();
        app(\App\Services\ClinicAccessService::class)->assertWritable('optical');
        $service->price = round((float) $price, 2);
        $service->is_active = true;
        \App\Models\AuditTrail::recordSave($service, 'optical.service', 'optical service '.$service->name);
        $this->addService($service->id);
    }

    private function nextApplicableStep(int $from, int $direction): int
    {
        $step = $from;
        do {
            $step = max(1, min(7, $step + $direction));
        } while (($step === 2 && ! $this->showsRxStep()) || ($step === 3 && ! $this->needsFrame()) || ($step === 6 && $this->linkRequestId));
        return $step;
    }

    public function setStep($step)
    {
        $target = max(1, min(7, (int) $step));
        // A linked clinic pays through its account, so its jobs take no deposit.
        if (($target === 2 && ! $this->showsRxStep()) || ($target === 3 && ! $this->needsFrame()) || ($target === 6 && $this->linkRequestId)) return;

        if ($target <= $this->currentStep) {
            $this->resetValidation();
            $this->currentStep = $target;
            return;
        }

        // Forward navigation must pass the same validation and stock checks as
        // the Next button. Do not let the step bar bypass required data.
        if ($target === $this->nextApplicableStep($this->currentStep, 1)) {
            $this->nextStep();
        }
    }

    public function nextStep()
    {
        if ($this->currentStep === 1) {
            $rules = [
                'order_source' => 'required|in:in_clinic,partner,walk_in',
                'patient_id' => $this->order_source === 'in_clinic' ? 'required|integer' : 'nullable',
                'partner_id' => $this->order_source === 'partner' ? 'required|integer' : 'nullable',
                'customer_name' => $this->order_source === 'walk_in' || ($this->order_source === 'partner' && $this->bill_to === 'customer') ? 'required|string|max:255' : 'nullable|string|max:255',
                'customer_phone' => 'nullable|string|max:50',
                'reference' => $this->order_source === 'partner' && ! trim((string) $this->customer_name) ? 'required|string|max:255' : 'nullable|string|max:255',
                'work_type' => 'required|in:prescription,service',
                'bill_to' => 'required|in:customer,partner',
                'partner_clinic_name' => $this->bill_to === 'partner' && $this->order_source === 'in_clinic' ? 'required|string|max:255' : 'nullable',
                'service_lines' => $this->work_type === 'service' ? 'required|array|min:1' : 'array',
            ];
            if ($this->work_type === 'service') $rules += [
                'service_lines.*.service_id' => [
                    'required', 'integer', Rule::exists('optical_services', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())->where('is_active', true),
                ],
                'service_lines.*.quantity' => 'required|integer|min:1|max:1000',
            ];
            if ($this->remakeOfId) $rules += [
                'remake_reason' => ['required', Rule::in(array_keys(LensOrder::REMAKE_REASONS))],
                'remake_charge' => 'required|in:free,charged',
            ];
            $this->validate($rules, [
                'remake_reason.required' => 'Choose why the glasses are being remade.',
                'remake_charge.required' => 'Choose whether this remake is free or charged.',
            ]);
        }
        if ($this->currentStep === 2 && $this->rxOptional()) $this->validateRxMeasurements(false);
        if ($this->currentStep === 2 && $this->needsRx()) {
            $this->validateRxMeasurements();
            if ($this->work_type === 'prescription') {
                $this->validate([
                    'lens_fulfilment_source' => 'required|in:stock,external,customer',
                    'stock_lens_key' => $this->lens_fulfilment_source === 'stock' ? 'required|string' : 'nullable',
                ], ['stock_lens_key.required' => 'Press Check stock and pick one of the stock lenses, or choose Special order or Customer supplied.']);
                if ($this->lens_fulfilment_source === 'stock') $this->selectStockLensOption($this->stock_lens_key);
                if ($this->lens_fulfilment_source === 'stock' && ! $this->stockLensUsable()) {
                    throw ValidationException::withMessages([
                        'lens_stock' => 'Neither lens is in stock for this design. Choose special order or customer supplied lenses to continue.',
                    ]);
                }
                $this->validateSpecialPrices();
            }
        }
        if ($this->currentStep === 3 && $this->needsFrame()) {
            $this->normalizeFrameSelection();
            $this->validate([
                'frame_source' => 'required|in:stock,customer,custom',
                'frame_optical_product_id' => $this->frame_source === 'stock' ? 'required|integer' : 'nullable',
                'frame_model_number' => 'required|string|max:255',
                'frame_price' => 'required|numeric|min:0',
            ]);
        }
        if ($this->currentStep === 4) $this->validateFitting();
        if ($this->currentStep === 5) $this->validatePricing();
        if ($this->currentStep === 6) $this->validateDeposit();
        $this->currentStep = $this->nextApplicableStep($this->currentStep, 1);
    }

    /** Discount is optional; a blank field means no discount. */
    private function normalizeDiscount(): void
    {
        if (trim((string) $this->discount_amount) === '') $this->discount_amount = 0;
    }

    private function validatePricing(): void
    {
        $this->normalizeDiscount();
        $this->validate([
            'service_lines' => $this->work_type === 'service' ? 'required|array|min:1|max:20' : 'array|max:20',
            'service_lines.*.service_id' => [
                'required', 'integer', Rule::exists('optical_services', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())->where('is_active', true),
            ],
            'service_lines.*.quantity' => 'required|integer|min:1|max:1000',
            'discount_amount' => 'nullable|numeric|min:0',
        ], [
            'service_lines.*.quantity.*' => 'Enter a whole-number quantity from 1 to 1000 for each service.',
        ]);
        $pricing = $this->priceBreakdown();
        if ((float) $this->discount_amount > round($pricing['subtotal'] - $pricing['trade'], 2)) {
            throw ValidationException::withMessages(['discount_amount' => $pricing['trade'] > 0 ? 'Discount cannot be more than the order subtotal after the agreed trade discount.' : 'Discount cannot be more than the order subtotal.']);
        }
        $this->checkDiscountLimit($pricing);
    }

    /** The seller's discount limit at the optical till applies to orders too (agreed trade discounts don't count). */
    private function checkDiscountLimit(array $pricing): void
    {
        if ($this->remakeIsFree()) return;
        $discount = (float) $this->discount_amount;
        // A quotation already priced (e.g. by a Manager) keeps its discount when desk staff turn it into an order.
        if ($this->editingQuotationId && $discount <= (float) (LensOrder::find($this->editingQuotationId)?->discount_amount ?? 0) + 0.004) return;
        $base = max(0, round($pricing['subtotal'] - $pricing['trade'], 2));
        if (! \App\Support\Access\DiscountLimits::allows(auth()->user(), \App\Support\Access\DiscountLimits::OPTICAL, $discount, $base)) {
            $limit = \App\Support\Access\DiscountLimits::forUser(auth()->user(), \App\Support\Access\DiscountLimits::OPTICAL);
            throw ValidationException::withMessages(['discount_amount' => "Your limit is {$limit}% of the order. A Manager or the Owner must give a bigger discount."]);
        }
    }

    private function normalizeFrameSelection(): void
    {
        if ($this->frame_source === 'customer') {
            $this->frame_product_id = null;
            $this->frame_optical_product_id = null;
            $this->frame_price = 0;
            $this->frame_model_number = trim((string) $this->frame_model_number) ?: 'Customer-supplied frame';
        } elseif ($this->frame_source === 'custom') {
            $this->frame_product_id = null;
            $this->frame_optical_product_id = null;
        }
    }

    /** $required false: the powers may be left blank (a lens transfer), but what is typed must still be valid. */
    private function validateRxMeasurements(bool $required = true): void
    {
        $rules = [
            'rx_od_axis' => [filled($this->rx_od_cyl) ? 'required' : 'nullable', 'integer', 'between:0,180'],
            'rx_os_axis' => [filled($this->rx_os_cyl) ? 'required' : 'nullable', 'integer', 'between:0,180'],
        ];
        $messages = [
            'rx_od_axis.required' => 'Enter a right-eye axis when cylinder is entered.',
            'rx_os_axis.required' => 'Enter a left-eye axis when cylinder is entered.',
            'rx_od_axis.between' => 'Right-eye axis must be between 0 and 180.',
            'rx_os_axis.between' => 'Left-eye axis must be between 0 and 180.',
        ];

        // Saved prescriptions and authorized refractions are read-only here;
        // manually entered powers must be clinically plausible before stock
        // matching or moving on, not only when the order is finally saved.
        if (! $this->optical_prescription_id && ! $this->refraction_id) {
            $quarterStep = function (string $attribute, $value, \Closure $fail) {
                if (is_numeric($value) && fmod(abs((float) $value) * 100, 25) != 0) $fail('The :attribute must be in 0.25 steps.');
            };
            foreach (['od' => 'Right-eye', 'os' => 'Left-eye'] as $eye => $label) {
                $rules += [
                    "rx_{$eye}_sph" => [$required ? 'required' : 'nullable', 'numeric', 'between:-30,30', $quarterStep],
                    "rx_{$eye}_cyl" => ['nullable', 'numeric', 'between:-15,15', $quarterStep],
                    "rx_{$eye}_add" => ['nullable', 'numeric', 'between:0,8', $quarterStep],
                ];
                $messages += [
                    "rx_{$eye}_sph.required" => "Enter the {$label} sphere (SPH).",
                    "rx_{$eye}_sph.between" => "{$label} SPH must be between -30.00 and +30.00.",
                    "rx_{$eye}_cyl.between" => "{$label} CYL must be between -15.00 and +15.00.",
                    "rx_{$eye}_add.between" => "{$label} ADD must be between 0.00 and +8.00.",
                ];
            }
        }

        $this->validate($rules, $messages, [
            'rx_od_sph' => 'right-eye SPH', 'rx_os_sph' => 'left-eye SPH',
            'rx_od_cyl' => 'right-eye CYL', 'rx_os_cyl' => 'left-eye CYL',
            'rx_od_add' => 'right-eye ADD', 'rx_os_add' => 'left-eye ADD',
        ]);
    }

    /** The shop's minimum deposit (Optical → Settings); partner jobs billed on account need none. */
    public function minimumDepositPercent(): int
    {
        $onAccount = $this->order_source === 'partner' && OpticalPartnerClinic::find($this->partner_id)?->billing_terms === 'on_account';
        return $onAccount ? 0 : (int) (OpticalSetting::first()?->min_deposit_percentage ?? 0);
    }

    public function minimumDeposit(): float
    {
        return round($this->calculateTotalProperty() * $this->minimumDepositPercent() / 100, 2);
    }

    /** A deposit of at least the shop minimum and no more than the order total. */
    private function validateDeposit(): void
    {
        $minimum = $this->minimumDeposit();
        $total = round((float) $this->calculateTotalProperty(), 2);
        $money = fn ($amount) => currency().' '.number_format($amount, 2);
        $this->validate(['paid_amount' => ['required', 'numeric', 'min:'.$minimum, 'max:'.max($total, $minimum)]], [
            'paid_amount.required' => 'Enter the deposit paid'.($minimum > 0 ? ", at least {$money($minimum)}." : ', or 0.'),
            'paid_amount.min' => "A deposit of at least {$money($minimum)} ({$this->minimumDepositPercent()}% of {$money($total)}) is required. If the customer isn't paying yet, save it as a quotation.",
            'paid_amount.max' => "The deposit can't be more than the order total of {$money($total)}.",
        ]);
    }

    /** Monocular PDs and fitting heights, measured with the frame at fitting. */
    private function validateFitting(): void
    {
        $rules = ['segment_height' => ['nullable', 'numeric', 'between:0,60']];
        $messages = ['segment_height.between' => 'Segment height must be between 0 and 60 mm.'];
        foreach (['od' => 'Right-eye', 'os' => 'Left-eye'] as $eye => $label) {
            $rules += ["rx_{$eye}_pd" => ['nullable', 'numeric', 'between:20,80'], "rx_{$eye}_hgt" => ['nullable', 'numeric', 'between:0,60']];
            $messages += ["rx_{$eye}_pd.between" => "{$label} PD must be between 20 and 80 mm.", "rx_{$eye}_hgt.between" => "{$label} fitting height must be between 0 and 60 mm."];
        }
        $this->validate($rules, $messages);
    }

    public function updated($property): void
    {
        // PDs and fitting heights (rx_*_pd, rx_*_hgt, typed at Fitting) don't change which lens
        // is needed; only the powers do. Clearing on them lost the stock lens chosen at step 2.
        $power = (bool) preg_match('/^rx_(od|os)_(sph|cyl|axis|add)$/', $property);
        if ($power || in_array($property, ['lens_type', 'lens_index', 'stock_coating', 'base_color', 'progressive_brand'], true)) {
            $this->lensAvailability = [];
            if ($power) {
                $this->stockLensOptions = [];
                $this->stock_lens_key = '';
            }
        }
        if ($property === 'lens_fulfilment_source' && $this->lens_fulfilment_source !== 'catalogue') $this->lens_optical_product_id = null;
        if ($property === 'lens_fulfilment_source' && $this->lens_fulfilment_source === 'customer') $this->lens_price = 0;
    }

    /** The prescription as typed, for the one-screen review. */
    public function currentMeasurementsForView(): array
    {
        return $this->currentMeasurements();
    }

    private function currentMeasurements(): array
    {
        return [
            'od' => ['sph' => $this->rx_od_sph, 'cyl' => $this->rx_od_cyl, 'axis' => $this->rx_od_axis, 'add' => $this->rx_od_add, 'hgt' => $this->rx_od_hgt, 'pd' => $this->rx_od_pd],
            'os' => ['sph' => $this->rx_os_sph, 'cyl' => $this->rx_os_cyl, 'axis' => $this->rx_os_axis, 'add' => $this->rx_os_add, 'hgt' => $this->rx_os_hgt, 'pd' => $this->rx_os_pd],
        ];
    }

    private function applyLensStepInput(array $input): void
    {
        foreach (['od', 'os'] as $eye) {
            foreach (['sph', 'cyl', 'axis', 'add', 'hgt', 'pd'] as $field) {
                if (! array_key_exists($field, (array) data_get($input, $eye, []))) continue;
                $property = "rx_{$eye}_{$field}";
                $this->{$property} = trim((string) data_get($input, "{$eye}.{$field}", ''));
            }
        }

        // No radio ticked (or an unknown value) keeps the current choice, and the step's validation reports it if that is not usable either.
        $source = (string) ($input['fulfilment'] ?? '');
        if (! in_array($source, ['stock', 'external', 'customer'], true)) $source = $this->lens_fulfilment_source;
        $this->lens_fulfilment_source = $source;
        if ($source === 'customer') $this->lens_price = 0;
        elseif ($source === 'external') $this->lens_price = max(0, (float) ($input['lens_price'] ?? 0));
    }

    public function checkLensAvailabilityFromClient(array $input): void
    {
        $input['fulfilment'] = 'stock';
        $this->applyLensStepInput($input);
        $wanted = (string) ($input['wanted'] ?? '');
        $this->wantedLens = array_key_exists($wanted, $this->wantedLensChoices()) ? $wanted : '';
        $this->checkLensAvailability();
    }

    public function nextStepWithLens(array $input): void
    {
        $this->applyLensStepInput($input);
        $this->nextStep();
    }

    public function checkLensAvailability(): void
    {
        if ($this->work_type !== 'prescription') return;
        $this->validateRxMeasurements();
        $this->stockLensOptions = $this->withWantedFirst(app(OpticalLensAvailabilityService::class)->stockOptions($this->currentMeasurements()));
        $this->stock_lens_key = '';
        $this->lensAvailability = [];
        $usable = collect($this->stockLensOptions)->whereIn('status', ['available', 'partial']);
        // Only the wanted lens is chosen for staff; an alternative is always their decision.
        $matching = $usable->where('matches', true);
        if ($this->pickedLensKey !== '' && $usable->contains('key', $this->pickedLensKey)) {
            // The exact lens the partner clinic picked on its ordering page (same design and coating can come in several ranges).
            $this->selectStockLensOption($this->pickedLensKey);
        } elseif ($matching->count() === 1) {
            $this->selectStockLensOption($matching->first()['key']);
        } elseif ($matching->isEmpty()) {
            $this->lensAvailability = [
                'status' => 'outside_sourcing',
                'message' => $this->wantedLens !== '' && $usable->isNotEmpty()
                    ? $this->wantedMissingMessage()
                    : $this->noStockMessage($this->currentMeasurements()),
                'eyes' => [],
            ];
        }
    }

    /**
     * The lens lines this shop stocks, as "design|coating" => label, grouped by design in the
     * order single vision, progressive, bifocal. Built from received stock, so new lines appear
     * as soon as they are received.
     *
     * @return array<string, string>
     */
    public function wantedLensChoices(): array
    {
        return \App\Support\Optical\LensLines::choices();
    }

    /** Flags the options that are the wanted lens and lists them first; with nothing wanted, every option matches. */
    private function withWantedFirst(array $options): array
    {
        [$design, $coating, $form] = array_pad(explode('|', $this->wantedLens, 3), 3, '');
        // An invisible bifocal is never offered as a match for a flat-top one, or the reverse.
        return collect($options)->map(fn ($option) => $option + ['matches' => $this->wantedLens === ''
                || (($option['lens_type'] ?? '') === $design && strcasecmp((string) ($option['coating'] ?? ''), $coating) === 0 && (string) ($option['form'] ?? '') === $form)])
            ->sortBy(fn ($option) => $option['matches'] ? 0 : 1)->values()->all();
    }

    private function wantedMissingMessage(): string
    {
        [$designCode, $coatingCode, $formCode] = array_pad(explode('|', $this->wantedLens, 3), 3, '');
        // "Bifocal Invisible" reads as one name; a Standard form adds nothing.
        $design = \App\Support\Optical\LensOptions::label('design', $designCode).($formCode !== '' ? ' '.\App\Support\Optical\LensOptions::label('form', $formCode) : '');
        $coating = \App\Support\Optical\LensOptions::label('treatment', $coatingCode);
        $hasAdd = collect($this->currentMeasurements())->contains(fn ($eye) => is_numeric($eye['add'] ?? null) && (float) $eye['add'] != 0);
        if ($hasAdd && $designCode === 'Single Vision') {
            return "This prescription has an ADD, so it needs a progressive or bifocal lens, not {$design} {$coating}. Choose another lens wanted, or special order.";
        }
        if (! $hasAdd && $designCode !== 'Single Vision') {
            return "{$design} {$coating} lenses need an ADD in the prescription. Choose a single vision lens wanted, or enter the ADD.";
        }
        return "{$design} {$coating} is not in stock at this branch for these powers. Special order it, or offer one of the alternatives below.";
    }

    /** Explains why nothing matched, and points reading-only prescriptions at single vision stock. */
    private function noStockMessage(array $measurements): string
    {
        $num = fn ($value) => is_numeric($value) ? (float) $value : 0.0;
        $power = fn ($value) => sprintf('%+.2f', $value);
        $adds = array_filter([$num($measurements['od']['add'] ?? ''), $num($measurements['os']['add'] ?? '')]);
        if (! $adds) {
            return 'Neither eye\'s lens power is in single vision stock at this branch. Choose special order.';
        }

        $addText = count(array_unique(array_map($power, $adds))) === 1 ? 'ADD '.$power(reset($adds)) : 'This ADD';
        $hasEyeSpecificStock = OpticalProduct::whereNotNull('lens_specs')->where('is_active', true)
            ->whereIn('lens_specs->design', \App\Support\LensDesign::EYE_SPECIFIC)
            ->whereHas('stocks', fn ($stock) => $stock->where('quantity', '>', 0))->exists();
        $message = $hasEyeSpecificStock
            ? "{$addText} needs a progressive or bifocal lens, and none are in stock at this branch for these powers. Choose special order."
            : "{$addText} needs a progressive or bifocal lens, and this branch has no progressive or bifocal lenses in stock. Choose special order.";

        // Reading glasses: the near power is SPH + ADD in a single vision lens. Stock
        // multifocals and this shortcut both need a prescription without cylinder.
        if ($num($measurements['od']['cyl'] ?? '') == 0 && $num($measurements['os']['cyl'] ?? '') == 0) {
            $reading = [];
            foreach (['od', 'os'] as $eye) {
                $reading[$eye] = ['sph' => $power($num($measurements[$eye]['sph'] ?? '') + $num($measurements[$eye]['add'] ?? '')), 'cyl' => '', 'add' => ''];
            }
            $label = 'SPH '.$reading['od']['sph'].($reading['os']['sph'] !== $reading['od']['sph'] ? ' (R) / '.$reading['os']['sph'].' (L)' : '');
            $inStock = collect(app(OpticalLensAvailabilityService::class)->stockOptions($reading))->contains('status', 'available');
            $message .= " If these are reading glasses only, enter {$label} with no ADD to use single vision lenses"
                .($inStock ? ', which are in stock.' : ' (not currently in stock either).');
        }

        return $message;
    }

    private function stockLensUsable(): bool
    {
        return in_array($this->lensAvailability['status'] ?? null, ['available', 'partial'], true);
    }

    public function selectStockLensOption(string $key): void
    {
        $key = app(OpticalLensAvailabilityService::class)->normalizeKey($key);
        $options = $this->withWantedFirst(app(OpticalLensAvailabilityService::class)->stockOptions($this->currentMeasurements()));
        $option = collect($options)->firstWhere('key', $key);
        if (! $option) {
            $this->stockLensOptions = $options;
            $this->stock_lens_key = '';
            $this->lensAvailability = [];
            throw ValidationException::withMessages(['lens_stock' => 'The prescription or stock changed. Check available lens stock again.']);
        }

        $this->stockLensOptions = $options;
        $this->stock_lens_key = $key;
        $this->lens_fulfilment_source = 'stock';
        $this->lens_type = $option['lens_type'];
        $this->lens_index = $option['index'];
        $this->stock_coating = $option['coating'];
        $this->stock_form = (string) ($option['form'] ?? '');
        $this->base_color = $option['coating'] === 'Transitions' ? 'Photochromic' : 'White';
        // A special-order eye is charged what staff enter for it. A power the catalogue prices
        // starts at that price; a made-to-order lens or an unpriced power starts empty and
        // counts as nothing until priced.
        $listed = $option;
        foreach (['od', 'os'] as $eye) {
            $line = $option['eyes'][$eye] ?? [];
            if (($line['source'] ?? null) !== 'special_order') $this->specialPrices[$eye] = '';
            elseif ($this->specialPrices[$eye] === '' && $this->hasListPrice($line)) $this->specialPrices[$eye] = number_format((float) $line['unit_price'], 2, '.', '');
        }
        $option = app(OpticalLensAvailabilityService::class)->withSpecialPrices($option, array_map(fn ($price) => is_numeric($price) ? $price : 0, $this->specialPrices));
        $this->lens_price = $option['price'];
        $this->lensAvailability = $this->availabilitySummary($option);
        foreach ($listed['eyes'] ?? [] as $eye => $line) {
            $this->lensAvailability['eyes'][$eye]['list_price'] = $this->hasListPrice($line) ? (float) $line['unit_price'] : null;
        }
        if ($this->specialOrderEyes()) $this->datePickupForSpecialOrder($key);
        else $this->leadTimeNote = '';
    }

    /**
     * A special-ordered lens can't be ready before the supplier delivers it: move the pickup
     * date to the range supplier's lead time plus a day to glaze. The date only moves later.
     */
    private function datePickupForSpecialOrder(string $key): void
    {
        $supplier = app(OpticalLensAvailabilityService::class)->rangeSupplier($key);
        $days = (int) ($supplier?->lead_time_days ?? 0);
        if ($days < 1) {
            $this->leadTimeNote = ($supplier ? "{$supplier->name} has no lead time set" : 'No supplier is known for this lens yet')
                .', so the pickup date was not moved. Set a lead time under Purchasing → Suppliers.';
            return;
        }
        $ready = today()->addDays($days + 1);
        if (! $this->pickUpDate || \Illuminate\Support\Carbon::parse($this->pickUpDate)->lt($ready)) $this->pickUpDate = $ready->toDateString();
        $this->leadTimeNote = "Ready about {$ready->format('j M')}: {$supplier->name} takes {$days} ".($days === 1 ? 'day' : 'days').' to supply the lens, plus a day to glaze.';
    }

    /** The catalogue has a price for this exact power: it is not made to order or estimated from the range. */
    private function hasListPrice(array $line): bool
    {
        return empty($line['price_estimated']) && empty($line['reason']);
    }

    /**
     * Prices staff set by hand: a special-order eye with no catalogue price, or one changed
     * from it. These are charged and reported to the owner; catalogue prices are not.
     */
    private function typedSpecialPrices(): array
    {
        $typed = [];
        foreach ($this->specialOrderEyes() as $eye) {
            $list = $this->lensAvailability['eyes'][$eye]['list_price'] ?? null;
            if (is_numeric($this->specialPrices[$eye] ?? null) && ($list === null || round((float) $this->specialPrices[$eye], 2) !== round($list, 2))) {
                $typed[$eye] = $this->specialPrices[$eye];
            }
        }
        return $typed;
    }

    public function updatedSpecialPrices(): void
    {
        if ($this->stock_lens_key !== '') $this->selectStockLensOption($this->stock_lens_key);
    }

    /** Eyes of the chosen stock lens that are special-ordered, each needing a typed price. */
    private function specialOrderEyes(): array
    {
        return $this->lens_fulfilment_source === 'stock'
            ? array_keys(array_filter($this->lensAvailability['eyes'] ?? [], fn ($eye) => ($eye['source'] ?? null) === 'special_order'))
            : [];
    }

    private function validateSpecialPrices(): void
    {
        $rules = $messages = [];
        foreach ($this->specialOrderEyes() as $eye) {
            $rules["specialPrices.$eye"] = 'required|numeric|min:0|max:1000000';
            $messages["specialPrices.$eye.required"] = 'Enter the price of the special-order '.strtoupper($eye).' lens. It has no stock price.';
            $messages["specialPrices.$eye.numeric"] = 'The '.strtoupper($eye).' lens price must be a number.';
        }
        if ($rules) $this->validate($rules, $messages);
    }

    /**
     * A progressive or bifocal pair with one eye made to order: make both eyes on the same
     * special order, so the two lenses match, and leave the stocked lens on the shelf.
     */
    public function specialOrderBothEyes(): void
    {
        // Both lenses now come from the supplier, so the date follows its lead time too.
        if ($this->stock_lens_key !== '') $this->datePickupForSpecialOrder($this->stock_lens_key);
        $this->lens_fulfilment_source = 'external';
        $this->specialOrderLens = trim($this->lens_type.' '.$this->stock_coating);
        $this->stock_lens_key = '';
        $this->stockLensOptions = $this->lensAvailability = [];
        $this->specialPrices = ['od' => '', 'os' => ''];
        $this->lens_price = 0;
    }

    private function availabilitySummary(array $option): array
    {
        $eyes = [];
        foreach ($option['eyes'] ?? [] as $eye => $line) {
            $eyes[$eye] = [
                'sphere' => $line['sphere'], 'cylinder' => $line['power'], 'source' => $line['source'],
                'power_type' => $line['power_type'] ?? 'cyl', 'reason' => $line['reason'] ?? null,
                'available' => $line['free'], 'unit_price' => $line['unit_price'], 'price_estimated' => $line['price_estimated'],
                // Only named when the lens comes in more than one size, so the lab takes the right blank.
                'diameter' => count($option['diameters'] ?? []) > 1 ? ($line['diameter'] ?? null) : null,
            ];
        }
        $ordered = collect($eyes)->where('source', 'special_order')->keys()->map(fn ($eye) => strtoupper($eye));

        return [
            'status' => $option['status'] === 'none' ? 'outside_sourcing' : $option['status'],
            'message' => match ($option['status']) {
                'available' => 'Both lenses are in stock at this branch.',
                'partial' => 'Half pair in stock. The '.$ordered->implode(' and ').' lens will be special-ordered in the same design.',
                default => 'This lens design does not have enough stock for both eyes.',
            },
            'split' => $option['split'] ?? null,
            'eyes' => $eyes,
        ];
    }

    public function prevStep()
    {
        $this->currentStep = $this->nextApplicableStep($this->currentStep, -1);
    }

    /**
     * Itemised charges shown on the Pricing and Review steps. Mirrors how
     * OpticalOrderService prices the order so the customer sees what is saved.
     */
    public function priceBreakdown(): array
    {
        $lines = [];
        if ($this->needsFrame() && $this->frame_source !== 'customer') {
            $frame = (float) ($this->frame_optical_product_id ? OpticalProduct::find($this->frame_optical_product_id)?->selling_price : $this->frame_price);
            $lines[] = ['label' => 'Frame'.($this->frame_model_number ? ' · '.$this->frame_model_number : ''), 'amount' => $frame, 'kind' => 'frame'];
        }
        if ($this->work_type === 'prescription') {
            $eyes = $this->lens_fulfilment_source === 'stock' ? ($this->lensAvailability['eyes'] ?? []) : [];
            if ($eyes && isset(reset($eyes)['unit_price'])) {
                foreach ($eyes as $eye => $line) {
                    $lines[] = ['label' => strtoupper($eye).' lens · '.(($line['source'] ?? 'stock') === 'stock' ? 'branch stock' : 'special order'), 'amount' => (float) $line['unit_price'], 'kind' => 'lens'];
                }
            } elseif ($this->lens_optical_product_id) {
                $lines[] = ['label' => 'Lenses (pair)', 'amount' => (float) OpticalProduct::find($this->lens_optical_product_id)?->selling_price, 'kind' => 'lens'];
            } elseif ($this->lens_fulfilment_source === 'customer') {
                $lines[] = ['label' => 'Lenses · customer supplied', 'amount' => 0.0, 'kind' => 'lens'];
            } else {
                $lines[] = ['label' => 'Lenses (pair)'.($this->lens_fulfilment_source === 'stock' ? ' · branch stock' : ' · special order'), 'amount' => (float) $this->lens_price, 'kind' => 'lens'];
            }
        }
        $catalogue = $this->selectedServices()->keyBy('id');
        foreach ($this->service_lines as $index => $line) {
            $service = $catalogue->get((int) ($line['service_id'] ?? 0));
            if (! $service) continue;
            $quantity = max(0, (int) ($line['quantity'] ?? 0));
            // name, unit and service_index let the page recount the line as the quantity is typed.
            $lines[] = ['label' => $service->name.($quantity !== 1 ? ' × '.$quantity : ''), 'amount' => round($quantity * (float) $service->price, 2),
                'name' => $service->name, 'unit' => (float) $service->price, 'service_index' => $index, 'kind' => 'service'];
        }
        if ((float) $this->glazing_fee > 0) {
            $lines[] = ['label' => 'Glazing fee (from earlier quotation)', 'amount' => (float) $this->glazing_fee, 'kind' => 'service'];
        }
        if ($this->remakeIsFree()) {
            $lines = array_map(fn ($line) => ['label' => $line['label'], 'amount' => 0.0], $lines);
            $lines[] = ['label' => 'Free remake (no charge)', 'amount' => 0.0];
        }
        $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
        // A job from a linked clinic gets the trade % agreed on the link, line by line (OpticalLinkTermsService).
        $terms = $this->remakeIsFree() ? null : $this->linkTerms();
        $trade = 0.0;
        if ($terms) {
            $pct = $terms->tradePercents();
            foreach ($lines as $line) $trade += (float) $line['amount'] * ($pct[$line['kind'] ?? ''] ?? 0) / 100;
            $trade = round($trade, 2);
        }

        return [
            'lines' => $lines,
            'free' => $this->remakeIsFree(),
            'subtotal' => $subtotal,
            'trade' => $trade,
            'trade_pct' => $terms ? $terms->tradePercents() : null,
            'trade_label' => $terms ? 'Agreed trade discount ('.$terms->tradeSummary().')' : null,
            'discount' => $this->remakeIsFree() ? 0.0 : (float) $this->discount_amount,
            'total' => $this->remakeIsFree() ? 0.0 : max(0, round($subtotal - $trade - (float) $this->discount_amount, 2)),
        ];
    }

    /** The link this job came through, when it carries an agreed trade %. */
    private function linkTerms(): ?OpticalPartnerClinic
    {
        if (! $this->linkRequestId || ! $this->partner_id) return null;
        $partner = OpticalPartnerClinic::find((int) $this->partner_id);

        return $partner && $partner->linked_clinic_id && $partner->hasTradeTerms() ? $partner : null;
    }

    public function calculateTotalProperty()
    {
        return $this->priceBreakdown()['total'];
    }

    public function calculateBalanceProperty()
    {
        return max(0, $this->calculateTotalProperty() - (float)$this->paid_amount);
    }

    public function saveAsQuotation()
    {
        if ($this->linkRequestId) return $this->sendLinkedJob();
        abort_if($this->remakeOfId !== null, 422, 'Place a remake as an order, not a quotation.');
        $this->saveOrder('Quotation');
        session()->flash('success', $this->editingQuotationId ? 'Optical quotation updated.' : 'Optical quotation created.');
        return redirect()->route('optical.orders');
    }

    /** A job from a linked clinic: quote it to the clinic (or place a free one) and go back to Incoming Orders. */
    private function sendLinkedJob()
    {
        $request = \App\Models\OpticalOrderRequest::find($this->linkRequestId);
        // Orders from the ordering page (partner not on Nexus) have no quote step: the job is placed.
        // Saving resets the form, the bulk queue with it: keep it for opening the next one.
        [$queue, $done] = [$this->linkQueue, $this->linkQueueDone];
        $quoted = $this->priceBreakdown()['total'] > 0 && ! $request?->fromPage();
        $this->saveOrder($quoted ? 'Quotation' : 'Pending');
        $clinic = $request?->senderLabel() ?? 'the clinic';
        session()->flash('success', match (true) {
            $quoted && $this->linkAutoStarted => "The quote was approved at once (agreed prices or {$clinic}'s approval limit), so the job has started.",
            $quoted => "Quote sent to {$clinic}. Start the job here once they approve it.",
            default => "Job placed for {$clinic}.",
        });

        [$this->linkQueue, $this->linkQueueDone] = [$queue, $done];
        return $this->nextQueued() ?? redirect()->route('optical.requests');
    }

    /** The one-screen review's lens: from stock (checked again) or a special order priced here. */
    public function quickLensSource(string $source): void
    {
        abort_unless(in_array($source, ['stock', 'external'], true) && $this->linkRequestId, 422);
        $this->resetErrorBag();
        $this->lens_fulfilment_source = $source;
        if ($source === 'stock') {
            $this->checkLensAvailability();
            return;
        }
        $this->stock_lens_key = '';
        $this->lensAvailability = [];
        $this->specialOrderLens = $this->wantedLensChoices()[$this->wantedLens] ?? trim($this->lens_type.' '.$this->stock_coating);
    }

    /** A quote at this total would be approved at once (prices agreed, or within the clinic's own limit). */
    public function startsAtOnce(): bool
    {
        if (! $this->linkRequestId || ! $this->partner_id) return false;
        $link = OpticalPartnerClinic::find((int) $this->partner_id);

        return $link && $link->linked_clinic_id && \App\Services\OpticalLinks\OpticalLinkTermsService::autoApproves($link, (float) $this->priceBreakdown()['total']);
    }

    /** Leave the one-screen review for the 7 steps, keeping everything filled in. */
    public function fullForm(): void
    {
        $this->quickReview = false;
        $this->currentStep = 1;
        $this->resetErrorBag();
    }

    /** Accept & send quote from the one-screen review: every step's checks, then the same save as the full form. */
    public function acceptQuick()
    {
        abort_unless($this->quickReview && $this->linkRequestId, 422);
        if ($this->work_type === 'prescription' && $this->lens_fulfilment_source === 'external') {
            $this->validate(['lens_price' => 'required|numeric|gt:0|max:1000000'], ['lens_price.*' => 'Enter the price of the special-order lenses (per pair).']);
        }
        $this->currentStep = 1;
        for ($guard = 0; $guard < 8 && $this->currentStep < 7; $guard++) $this->nextStep();

        return $this->sendLinkedJob();
    }

    /** Leave this ticked order in New and open the next one. */
    public function skipQueued()
    {
        return $this->nextQueued() ?? redirect()->route('optical.requests');
    }

    /** The next ticked order still waiting (Accept & price in bulk), or null when the list is done. */
    private function nextQueued()
    {
        $links = app(\App\Services\OpticalLinks\OpticalLinkService::class);
        $queue = $this->linkQueue;
        while ($queue) {
            $id = array_shift($queue);
            $next = \App\Models\OpticalOrderRequest::forOptical((int) app(\App\Support\Tenancy\TenantContext::class)->clinicId())->find($id);
            if (! $next || $next->status !== 'sent' || ($next->isRemake() && ! $next->remakeOf?->lens_order_id)) continue;
            $url = \App\Livewire\Optical\IncomingRequestsComponent::acceptUrl($next, $queue);

            return redirect()->to($url.'&done='.($this->linkQueueDone + 1));
        }

        return null;
    }

    public function createOrder()
    {
        if ($this->linkRequestId) return $this->sendLinkedJob();
        $this->validateDeposit();
        if ($this->editingQuotationId) {
            DB::transaction(function () {
                $this->saveOrder('Quotation');
                app(OpticalOrderWorkflowService::class)->activateQuotation($this->editingQuotationId, (float) $this->paid_amount, $this->payment_method);
            });
        } else {
            $this->saveOrder('Pending');
        }
        session()->flash('success', 'Optical Order created successfully!');
        return redirect()->route('optical.orders');
    }

    protected function saveOrder($status = 'Pending')
    {
        // Checked again here: the front desk may have ordered it after this form was opened.
        if ($this->order_source === 'in_clinic') {
            $this->refuseFrontDeskOrdered($this->refraction_id ?: OpticalPrescription::whereKey($this->optical_prescription_id)->value('refraction_id'));
        }
        if ($this->needsFrame()) $this->normalizeFrameSelection();
        if ($this->needsRx()) $this->validateRxMeasurements();
        elseif ($this->rxOptional()) $this->validateRxMeasurements(false);
        if ($this->work_type === 'prescription' && $this->lens_fulfilment_source === 'stock') {
            $this->validate(['stock_lens_key' => 'required|string']);
            $this->selectStockLensOption($this->stock_lens_key);
            if (! $this->stockLensUsable()) {
                throw ValidationException::withMessages(['lens_stock' => 'These lenses are no longer in stock. Check availability again or choose special order.']);
            }
            $this->validateSpecialPrices();
        }
        $this->normalizeDiscount();
        $this->checkDiscountLimit($this->priceBreakdown());
        $this->validate([
            'order_source' => 'required|in:in_clinic,partner,walk_in',
            'patient_id' => $this->order_source === 'in_clinic'
                ? ['required', Rule::exists('patients', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())] : 'nullable',
            'partner_id' => $this->order_source === 'partner'
                ? ['required', Rule::exists('optical_partner_clinics', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())->where('is_active', true)] : 'nullable',
            'customer_name' => $this->order_source === 'walk_in' || ($this->order_source === 'partner' && $this->bill_to === 'customer') ? 'required|string|max:255' : 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'work_type' => 'required|in:prescription,service',
            'bill_to' => 'required|in:customer,partner',
            'partner_clinic_name' => $this->bill_to === 'partner' && $this->order_source === 'in_clinic' ? 'required|string|max:255' : 'nullable',
            'service_lines' => $this->work_type === 'service' ? 'required|array|min:1' : 'array',
            'frame_source' => $this->needsFrame() ? 'required|in:stock,customer,custom' : 'nullable',
            'frame_optical_product_id' => $this->needsFrame() && $this->frame_source === 'stock' ? 'required|integer' : 'nullable',
            'frame_optical_product_id' => $this->frame_optical_product_id ? ['integer', Rule::exists('optical_products', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())->where('is_active', true)->whereNull('deleted_at')] : 'nullable',
            'lens_optical_product_id' => $this->lens_optical_product_id ? ['integer', Rule::exists('optical_products', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())->where('is_active', true)->whereNull('deleted_at')] : 'nullable',
            'frame_model_number' => $this->needsFrame() ? 'required|string|max:255' : 'nullable',
            'frame_price' => 'required|numeric|min:0',
            'lens_price' => 'required|numeric|min:0',
            'optical_category_id' => ['nullable', Rule::exists('optical_categories', 'id')->where('clinic_id', app(TenantContext::class)->clinicId())],
            'glazing_fee' => 'required|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'paid_amount' => 'required|numeric|min:0',
            'pickUpDate' => 'required|date',
            'reference' => $this->order_source === 'partner' && ! trim((string) $this->customer_name) ? 'required|string|max:255' : 'nullable|string|max:255',
            'payment_method' => ['required', Rule::in(PaymentMethods::keys(PaymentMethods::OPTICAL))],
        ]);

        $data = [
            'patient_id' => $this->order_source === 'in_clinic' ? $this->patient_id : null,
            'order_source' => $this->order_source,
            'partner_id' => $this->order_source === 'partner' ? $this->partner_id : null,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'work_type' => $this->work_type,
            'services' => $this->service_lines,
            'remake' => $this->remakeOfId ? ['of' => $this->remakeOfId, 'reason' => $this->remake_reason, 'charge' => $this->remake_charge] : null,
            'bill_to' => $this->bill_to,
            'partner_clinic_name' => trim($this->partner_clinic_name) ?: null,
            'optical_prescription_id' => $this->order_source === 'in_clinic' ? $this->optical_prescription_id : null,
            'refraction_id' => $this->order_source === 'in_clinic' ? $this->refraction_id : null,
            'measurements' => $this->currentMeasurements(),
            'frame_product_id' => $this->needsFrame() ? ($this->frame_product_id ?: null) : null,
            'lens_product_id' => $this->work_type === 'prescription' && $this->lens_fulfilment_source !== 'stock' ? ($this->lens_product_id ?: null) : null,
            'frame_optical_product_id' => $this->needsFrame() && $this->frame_source === 'stock' ? ($this->frame_optical_product_id ?: null) : null,
            'lens_optical_product_id' => $this->work_type === 'prescription' && $this->lens_fulfilment_source === 'catalogue' ? ($this->lens_optical_product_id ?: null) : null,
            'lens_fulfilment_source' => $this->work_type === 'prescription' ? $this->lens_fulfilment_source : 'external',
            'frame_model_number' => $this->needsFrame() ? $this->frame_model_number : null,
            'frame_price' => $this->needsFrame() ? $this->frame_price : 0, 'lens_price' => $this->work_type === 'prescription' ? $this->lens_price : 0,
            'glazing_fee' => $this->glazing_fee, 'discount_amount' => $this->discount_amount,
            'paid_amount' => $this->paid_amount, 'payment_method' => $this->payment_method,
            'pickup_date' => $this->pickUpDate,
            'docket' => [
                'lens_details' => ['category_id' => $this->work_type === 'prescription' ? $this->optical_category_id : null, 'category_name' => $this->optical_category_id ? OpticalCategory::find($this->optical_category_id)?->name : null, 'type' => $this->lens_type, 'index' => $this->lens_index, 'brand' => $this->progressive_brand, 'color' => $this->base_color, 'coatings' => $this->lens_coatings, 'stock_coating' => $this->stock_coating, 'stock_form' => $this->stock_form ?: null, 'stock_key' => $this->lens_fulfilment_source === 'stock' ? $this->stock_lens_key : null, 'stock_split' => $this->lens_fulfilment_source === 'stock' ? ($this->lensAvailability['split'] ?? null) : null, 'special_prices' => $this->typedSpecialPrices() ?: null],
                'fitting' => ['pd_right' => $this->rx_od_pd, 'pd_left' => $this->rx_os_pd, 'hgt_right' => $this->rx_od_hgt, 'hgt_left' => $this->rx_os_hgt, 'segment_height' => $this->segment_height],
                'lab' => ['instructions' => $this->lab_instructions],
                'frame_structure' => $this->frame_structure, 'notes' => $this->notes,
                'frame_source' => $this->frame_source,
                'deposit_reference' => $this->deposit_reference,
                'reference' => $this->reference,
            ],
        ];
        if ($this->editingQuotationId) {
            return app(OpticalOrderService::class)->updateQuotation($this->editingQuotationId, $data);
        }
        if ($this->linkRequestId) {
            // A priced job goes to the clinic as a quote to approve; a free one (e.g. a free remake) starts at once.
            // Saved together with the request, so the clinic never sees a job its request doesn't point to.
            $breakdown = $this->priceBreakdown();
            $quote = ($status === 'Quotation' || $breakdown['total'] > 0) && ! \App\Models\OpticalOrderRequest::find($this->linkRequestId)?->fromPage();
            $data['link_request'] = true;
            $data['paid_amount'] = 0;
            // The agreed trade discount is saved as part of the order's discount; the quote shows it as its own line.
            $data['discount_amount'] = round($breakdown['discount'] + $breakdown['trade'], 2);
            $lines = array_map(fn ($line) => ['label' => $line['label'], 'amount' => $line['amount']], $breakdown['lines']);
            if ($breakdown['trade'] > 0) $lines[] = ['label' => $breakdown['trade_label'], 'amount' => -$breakdown['trade']];
            if ($breakdown['discount'] > 0) $lines[] = ['label' => 'Discount', 'amount' => -$breakdown['discount']];
            return DB::transaction(function () use ($data, $quote, $lines) {
                $links = app(\App\Services\OpticalLinks\OpticalLinkService::class);
                $order = app(OpticalOrderService::class)->create($data, $quote);
                $this->linkAutoStarted = $quote ? $links->markQuoted($this->linkRequestId, $order, $lines) : false;
                if (! $quote) $links->markAccepted($this->linkRequestId, $order);
                return $order;
            });
        }
        return app(OpticalOrderService::class)->create($data, $status === 'Quotation');
    }

    /** Find a linked clinic's patient by full phone or patient number (recorded in that clinic's audit trail). */
    public function findLinkedPatient(): void
    {
        $this->resetValidation('lookupQuery');
        $this->lookupResults = null;
        try {
            $this->lookupResults = app(\App\Services\OpticalLinks\OpticalLinkService::class)->lookupPatients((int) $this->lookupPartnerId, $this->lookupQuery, auth()->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('lookupQuery', $e->validator->errors()->first());
        }
    }

    /** Start the job from the looked-up prescription: it becomes the clinic's order to us, then opens here. */
    public function useLinkedPrescription(int $refractionId): void
    {
        $this->resetValidation('lookupQuery');
        try {
            $request = app(\App\Services\OpticalLinks\OpticalLinkService::class)->requestFromLookup((int) $this->lookupPartnerId, $refractionId, auth()->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('lookupQuery', $e->validator->errors()->first());
            return;
        }
        $this->redirectRoute('optical.orders.create', ['request_id' => $request->id], navigate: true);
    }

    public function render()
    {
        return view('livewire.optical.optical-order-create-component', [
            'customers' => $this->order_source === 'in_clinic' && strlen(trim($this->customerSearch)) > 0
                ? Patient::where(function ($query) {
                    $term = '%'.trim($this->customerSearch).'%';
                    $query->where('name', 'like', $term)
                        ->orWhere('contact', 'like', $term)
                        ->orWhere('pxnumber', 'like', $term);
                })->orderBy('name')->limit(10)->get()
                : collect(),
            // The special-order tour tells managers how to order the lens themselves.
            'specialTourContext' => ['buyer' => \App\Support\Access\Access::can('optical.manage')],
            'lookupPartners' => $this->linkRequestId ? collect() : app(\App\Services\OpticalLinks\OpticalLinkService::class)->lookupPartners(),
            // Every active partner: the picker filters them in the browser.
            'partners' => OpticalPartnerClinic::where('is_active', true)->orderBy('name')->get(),
            'prescriptions' => $this->patient_id ? OpticalPrescription::where('patient_id', $this->patient_id)->latest()->get() : collect(),
            'clinicRefractions' => $this->patient_id && ! \App\Support\OpticalMode::opticalOnly()
                ? Refractions::whereHas('consultation', fn ($q) => $q->where('patient_id', $this->patient_id))
                    ->where('dispensing_required', true)->whereNotNull('dispensing_authorized_at')->latest()->get()
                : collect(),
            'frames' => OpticalProduct::with('stocks')->where('is_active', true)->where('type', 'frame')->orderBy('name')->get(),
            // SKU choices belong only to the finished/catalogued-lens workflow.
            // Branch lens blanks are matched directly from the Rx specification on Next.
            'lenses' => $this->lens_fulfilment_source === 'catalogue'
                ? OpticalProduct::with('stocks')->where('is_active', true)->whereNull('lens_specs')->where('type', 'lens')->orderBy('name')->get()
                : collect(),
            'serviceCatalogue' => OpticalService::where('is_active', true)->orderBy('name')->get(),
            // Services not switched on yet: a manager can switch them on here, others are told who can.
            'servicesOff' => $this->work_type === 'service' ? OpticalService::where('is_active', false)->orderBy('name')->get() : collect(),
            'canManageServices' => \App\Support\Access\Access::can('optical.manage'),
            'nextStep' => $this->nextApplicableStep($this->currentStep, 1),
            'previousStep' => $this->nextApplicableStep($this->currentStep, -1),
        ])->layout('layouts.optical');
    }
}
