<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\Attributes\On;
use App\Support\Clinical\PrescriptionLines;
use App\Services\Clinical\DeskLensRequests;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\Sales;
use App\Models\Patient;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Setting;
use App\Models\AuditTrail;
use App\Models\DiscountApprovalRequest;
use App\Models\SaleAdjustment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\SmsService;
use App\Services\Insurance\InsuranceBilling;
use App\Services\Visits\PatientVisits;
use App\Support\PaymentMethods;
use App\Models\PatientVisit;
use App\Models\Insurer;
use App\Models\SmsTemplate;
use Livewire\Attributes\Locked;

class POSComponent extends Component
{

    protected $listeners = [
        'confirmCheckout' => 'checkout',
        'sellWithoutPendingDiscount' => 'sellWithoutPendingDiscount',
    ];

    protected $paginationTheme = 'tailwind';

    public $cart = [];
    public $totalAmount = 0;

    public $patientId;
    public $patientSearchTerm = '';
    /** The waiting list shows today's patients; 2+ letters here look up unpaid bills from other days. */
    public string $queueSearch = '';
    /** The bill just closed with "Didn't buy", for Undo: ['ids' => [...], 'name' => '...']. */
    public array $lastNotBought = [];
    public $searchResults = [];
    public $showPatientDropdown = false;
    public $purchaseMode = 'patient';
    public $directCustomerName = '';
    public $addToOpenVisitBill = true;


    // Frame editing on prescription carts
    public $hasPrescriptionCart        = false;
    public $prescriptionConsultationId = null;
    /** Search box of "Lens for this prescription" (Settings → Prescribing → front desk chooses the lens). */
    public string $deskLensSearch = '';
    /** The bill line of the lens being changed ("Change lens"), or null. */
    public ?string $changingDeskLens = null;
    /** Changing the lens the doctor chose (Settings → Prescribing, 14 Dec 2026): why, kept with the prescription. */
    public string $lensChangeReason = '';
    #[Locked]
    public $visitClearanceUuid = null;
    /**
     * Services the patient already paid at registration that the desk chose to charge again,
     * as "patientId:cartKey". Until a repeated service is answered (charge again, or take it off),
     * the bill is not taken.
     */
    public array $chargeAgain = [];
    public $frameSearchTerm            = '';
    public $frameSearchResults         = [];

    // Split payment entries: [['method' => 'cash', 'amount' => 200.00], ...]
    public $payments         = [];
    public $newPaymentMethod = 'cash';
    public $newPaymentAmount = '';

    public $amountPaid = 0; // computed: sum of $payments
    public $change     = 0;

    // Discount
    public $discountType   = 'percentage'; // 'percentage' | 'fixed'
    public $discountValue  = 0;
    public $discountAmount = 0;
    public $finalAmount    = 0;

    // Discount approval
    public $discountApproved     = false;
    public $discountApprovedBy   = null;   // approver name (display only)
    public $discountApprovedById = null;   // approver user_id (saved to sale)
    public $showApprovalModal    = false;
    public $approvalEmail        = '';
    public $approvalPassword     = '';
    public $approvalError        = '';
    public $pendingDiscountApprovalId = null;
    public $pendingDiscountApprovalStatus = null;

    public $lastSaleId;

    // One receipt per visit (when the clinic has it on): the visit the last checkout went to.
    public $visitReceiptUrl    = null;
    public $visitReceiptNumber = null;

    // Receipt data for inline printing
    public $receiptData = null;
    public $showReceipt = false;

    // Guard flag — prevents double-firing from Livewire listener + Alpine
    public $checkoutProcessing = false;
    public $checkoutIdempotencyKey;

    // Part payment
    public $isPartPayment     = false;
    public $hasFramesOrLenses = false;
    /** Part payment is offered: some item's category allows it (owner's rule on Categories). */
    #[Locked]
    public $partPaymentAllowed = false;
    /** Least the patient must pay now: full price of items whose category is off, plus the deposit % of the rest. */
    #[Locked]
    public $minimumDueNow = 0;

    // Insurance co-pay: for an insured patient the insurer's share is billed to the
    // insurer and the patient pays amountDue now. Recomputed from the database on checkout.
    public $insurerName           = null;
    public $billInsurer           = true;
    public $computedInsurerAmount = 0; // from the coverage rules
    public $insurerOverride       = ''; // cashier's adjusted insurer share ('' = use the rules)
    public $insuranceReason       = '';
    public $insurerAmount         = 0;
    public $amountDue             = 0;

    protected $casts = [
        'amountPaid'     => 'float',
        'totalAmount'    => 'float',
        'change'         => 'float',
        'discountValue'  => 'float',
        'discountAmount' => 'float',
        'finalAmount'    => 'float',
        'insurerAmount'  => 'float',
        'amountDue'      => 'float',
    ];

    // Within-request cache — reset on each Livewire hydration cycle (private, not persisted)
    private $cachedCartProducts = null;
    private ?InsuranceBilling $insuranceBilling = null;
    private $cartInsurer = false; // false = not resolved yet this request
    // cartKey => ['unit_price' => float, 'insurer' => float] for the current cart
    private array $lineSplits = [];

    public function mount()
    {
        $this->newPaymentMethod = PaymentMethods::first(PaymentMethods::CLINIC);
        $this->rotateCheckoutIdempotencyKey();
        $this->calculateTotal();
    }

    /* ===================== PATIENT ===================== */

    public function selectPatientPurchaseMode()
    {
        $this->purchaseMode = 'patient';
        $this->directCustomerName = '';
    }

    public function selectDirectPurchaseMode()
    {
        if ($this->patientId || $this->hasPrescriptionCart) {
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'Clear the selected patient or Doctor Cart before starting a direct purchase.',
            ]);
            return;
        }

        $this->purchaseMode = 'direct';
        $this->isPartPayment = false;
        $this->patientSearchTerm = '';
        $this->searchResults = [];
        $this->showPatientDropdown = false;
    }

    public function updatedPatientSearchTerm()
    {
        if (strlen($this->patientSearchTerm) >= 2) {
            $this->searchResults = Patient::quickSearch($this->patientSearchTerm)
                ->limit(10)
                ->get()
                ->map(fn ($p) => [
                    'id'       => $p->id,
                    'name'     => $p->name,
                    'contact'  => $p->contact  ?? '',
                    'pxnumber' => $p->pxnumber ?? '',
                ])
                ->toArray();
            $this->showPatientDropdown = true;
        } else {
            $this->showPatientDropdown = false;
        }
    }

    public function selectPatient($id)
    {
        $patient = Patient::find($id);
        if (!$patient) return;

        $this->patientId           = $patient->id;
        $this->purchaseMode        = 'patient';
        $this->directCustomerName  = '';
        $this->patientSearchTerm   = $patient->name;
        $this->showPatientDropdown = false;
        $this->resetInsuranceChoices();

        // This loads items if a Doctor already prescribed them
        $this->loadPatientCart();

        $this->dispatch('notify', ...[
            'type'    => 'info',
            'message' => 'Patient selected. You can now add items to the cart.'
        ]);
    }

    public function clearPatient()
    {
        $this->patientId                  = null;
        $this->patientSearchTerm          = '';
        $this->cart                       = [];
        $this->payments                   = [];
        $this->newPaymentMethod           = PaymentMethods::first(PaymentMethods::CLINIC);
        $this->newPaymentAmount           = '';
        $this->amountPaid                 = 0;
        $this->discountValue              = 0;
        $this->hasPrescriptionCart        = false;
        $this->prescriptionConsultationId = null;
        $this->visitClearanceUuid         = null;
        $this->frameSearchTerm            = '';
        $this->frameSearchResults         = [];
        $this->isPartPayment              = false;
        $this->addToOpenVisitBill         = true;
        $this->visitReceiptUrl            = null;
        $this->visitReceiptNumber         = null;
        $this->resetInsuranceChoices();
        $this->resetDiscountApproval();
        $this->calculateTotal();

        $this->dispatch('notify', ...[
            'type'    => 'info',
            'message' => 'Patient cleared. Cart reset.'
        ]);
    }

    /* ===================== PENDING CARTS ===================== */

    /**
     * Patients waiting to pay (the till's left column): doctors' carts not yet paid, one row per
     * patient, oldest first, as a queue. Today's patients only (2026-12-16): bills from other days,
     * and bills closed with "Didn't buy", are found by typing in the list's search box.
     * Light on purpose: it is read on every render.
     */
    private function waitingQueue(): array
    {
        return $this->queueRows(false);
    }

    /** Unpaid bills from other days (and "Didn't buy" ones) matching the list's search box, newest first. */
    private function earlierQueue(): array
    {
        return mb_strlen(trim($this->queueSearch)) >= 2 ? $this->queueRows(true) : [];
    }

    private function queueRows(bool $otherDays): array
    {
        $today = now()->startOfDay();
        $term = trim($this->queueSearch);
        $matches = function ($patient) use ($term) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $patient->where(fn ($p) => $p->where('name', 'like', $like)->orWhere('pxnumber', 'like', $like));
        };

        $rows = Cart::with(['patient:id,name,pxnumber', 'dispensedBy:id,name'])
            ->where('purchased', false)
            ->when($otherDays,
                fn ($q) => $q->whereIn('status', ['pending', Cart::STATUS_NOT_BOUGHT])->where('created_at', '<', $today)->whereHas('patient', $matches),
                fn ($q) => $q->where('status', 'pending')->where('created_at', '>=', $today))
            ->where('quantity', '>', 0)
            ->whereNotNull('consultation_id')
            ->where('consultation_id', '!=', 0)
            ->when($otherDays, fn ($q) => $q->orderByDesc('created_at'), fn ($q) => $q->orderBy('created_at'))
            ->limit(300)
            ->get(['id', 'patient_id', 'consultation_id', 'dispensed_by', 'total', 'status', 'created_at']);

        // Front desk chooses the lens (Settings → Prescribing): visits whose lens the desk has picked, and their doctors.
        $deskLenses = app(DeskLensRequests::class);
        $lensChosen = $deskLenses->withLensOnBill($rows->pluck('consultation_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $lensDoctors = $lensChosen
            ? \App\Models\Refractions::with('dispensingAuthorizedBy:id,name')->whereIn('consultation_id', $lensChosen)
                ->where('dispensing_required', true)->get()->mapWithKeys(fn ($r) => [(int) $r->consultation_id => $r->dispensingAuthorizedBy?->name])
            : collect();

        $queue = $rows->groupBy('patient_id')->map(function ($items, $patientId) use ($lensChosen, $lensDoctors, $otherDays) {
            $first = $items->first();
            $chosen = $items->first(fn ($row) => in_array((int) $row->consultation_id, $lensChosen, true));
            // A bill the desk started (only the lens on it) is still the doctor's patient.
            $prescriber = $items->first(fn ($row) => PrescriptionLines::addedByPrescriber($row->dispensed_by))?->dispensedBy?->name;
            // Other days: one row per patient for their newest unpaid visit (the one the bill opens).
            $visit = $otherDays ? $items->where('consultation_id', $first->consultation_id) : $items;

            return [
                'patient_id'      => (int) $patientId,
                'consultation_id' => $otherDays ? $first->consultation_id : $items->last()->consultation_id,
                'name'            => $first->patient?->name ?? 'Patient',
                'number'          => $first->patient?->pxnumber,
                'by'              => $prescriber ?? ($chosen ? $lensDoctors->get((int) $chosen->consultation_id) : null) ?? $first->dispensedBy?->name,
                'items'           => $visit->count(),
                'total'           => (float) $visit->sum('total'),
                'waiting'         => $otherDays ? $this->queueDay($first->created_at) : $first->created_at?->diffForHumans(null, true, true),
                'lens'            => null,
                'lens_chosen'     => (bool) $chosen,
                'not_bought'      => $visit->every(fn ($row) => $row->status === Cart::STATUS_NOT_BOUGHT),
                'can_close'       => true,
            ];
        });

        // Glasses whose lens the desk chooses (Settings → Prescribing): "Lens to price", even with nothing else on the bill.
        foreach (app(DeskLensRequests::class)->pending() as $refraction) {
            $authorizedAt = $refraction->dispensing_authorized_at;
            if ($otherDays ? ($authorizedAt && $authorizedAt->gte($today)) : ($authorizedAt && $authorizedAt->lt($today))) {
                continue;
            }
            $patient = $refraction->consultation->patient;
            if ($otherDays && ! (mb_stripos((string) $patient?->name, $term) !== false || mb_stripos((string) $patient?->pxnumber, $term) !== false)) {
                continue;
            }
            $patientId = (int) $refraction->consultation->patient_id;
            $lens = $refraction->lensType ?: 'Lens';
            if ($queue->has($patientId)) {
                $queue[$patientId] = ['lens' => $lens] + $queue[$patientId];
                continue;
            }
            $queue[$patientId] = [
                'patient_id'      => $patientId,
                'consultation_id' => (int) $refraction->consultation_id,
                'name'            => $patient->name ?? 'Patient',
                'number'          => $patient->pxnumber ?? null,
                'by'              => $refraction->dispensingAuthorizedBy?->name,
                'items'           => 0,
                'total'           => 0.0,
                'waiting'         => $otherDays ? $this->queueDay($authorizedAt) : $authorizedAt?->diffForHumans(null, true, true),
                'lens'            => $lens,
                'lens_chosen'     => false,
                'not_bought'      => false,
                // Nothing is on the bill yet: the lens request ends on its own after DeskLensRequests::DAYS.
                'can_close'       => false,
            ];
        }

        return $queue->values()->take($otherDays ? 20 : 50)->all();
    }

    /** "Yesterday", or a date such as "2 Dec", for a bill from another day. */
    private function queueDay($at): string
    {
        if (! $at) {
            return '';
        }

        return $at->isYesterday() ? 'Yesterday' : $at->format($at->isCurrentYear() ? 'j M' : 'j M Y');
    }

    /* ===================== DIDN'T BUY ===================== */

    /**
     * Close a patient's unpaid bill from the doctor ("Didn't buy"): the lines leave the waiting list but
     * stay in the patient's file. Opening the bill again (search the list, or Find a patient) brings
     * them back. The reason is optional.
     */
    public function markNotBought($patientId, $consultationId = null, $reason = null): void
    {
        if (! \App\Support\Access\Access::can('pos.sell')) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'You cannot close bills at the till.']);
            return;
        }

        $patient = Patient::find((int) $patientId);
        if (! $patient) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Patient not found.']);
            return;
        }

        $lines = Cart::where('patient_id', $patient->id)
            ->where('purchased', false)
            ->where('status', 'pending')
            ->whereNotNull('consultation_id')
            ->where('consultation_id', '!=', 0)
            // A row from another day closes that visit's bill; today's row closes today's bills.
            ->when($consultationId && $this->isEarlierVisit((int) $consultationId, $patient->id),
                fn ($q) => $q->where('consultation_id', (int) $consultationId),
                fn ($q) => $q->where('created_at', '>=', now()->startOfDay()))
            ->get(['id', 'total']);

        if ($lines->isEmpty()) {
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'Nothing is waiting to pay for ' . $patient->name . '.']);
            return;
        }

        $reason = trim(strip_tags((string) $reason));
        $reason = $reason === '' ? null : Str::limit($reason, 250, '');
        $ids = $lines->pluck('id')->all();

        Cart::whereIn('id', $ids)->update([
            'status'            => Cart::STATUS_NOT_BOUGHT,
            'not_bought_at'     => now(),
            'not_bought_by'     => Auth::id(),
            'not_bought_reason' => $reason,
        ]);

        AuditTrail::record('pos.not_bought', "Didn't buy: closed {$patient->name}'s unpaid bill at the till", $patient, [],
            ['lines' => count($ids), 'total' => round((float) $lines->sum('total'), 2), 'reason' => $reason], $patient->id);

        // The bill was open on the till: clear it so it cannot be paid by mistake.
        if ((int) $this->patientId === $patient->id) {
            $this->cart = [];
            $this->payments = [];
            $this->calculateTotal();
        }

        $this->lastNotBought = ['ids' => $ids, 'name' => $patient->name];
        $this->dispatch('notify', ...['type' => 'success', 'message' => $patient->name . "'s bill closed: didn't buy."]);
    }

    /** Undo the last "Didn't buy" (a wrong tap): the bill goes back on the waiting list. */
    public function undoNotBought(): void
    {
        $ids = array_map('intval', $this->lastNotBought['ids'] ?? []);
        $this->lastNotBought = [];
        if ($ids === []) {
            return;
        }

        // Only lines this person closed, still closed and unpaid (the property comes from the browser).
        Cart::whereIn('id', $ids)
            ->where('status', Cart::STATUS_NOT_BOUGHT)
            ->where('purchased', false)
            ->where('not_bought_by', Auth::id())
            ->update(['status' => 'pending', 'not_bought_at' => null, 'not_bought_by' => null, 'not_bought_reason' => null]);

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Bill back on the waiting list.']);
    }

    /** The visit is the patient's and was before today. */
    private function isEarlierVisit(int $consultationId, int $patientId): bool
    {
        return Cart::where('consultation_id', $consultationId)->where('patient_id', $patientId)
            ->where('created_at', '<', now()->startOfDay())->exists();
    }

    /**
     * "Front desk chooses the lens" (Settings → Prescribing): the prescription on this bill (or the
     * patient's newest) still waiting for its lens, or null.
     */
    public function deskLensRequest(): ?\App\Models\Refractions
    {
        if (!$this->patientId || $this->purchaseMode === 'direct') return null;
        // Changing the lens already picked: the same prescription, although it now has a lens.
        if ($this->changingDeskLens !== null) {
            if ($this->changesDoctorsChoice($this->changingDeskLens)) {
                // Changing the doctor's lens (Settings → Prescribing): the visit's prescription, whatever the desk-lens switch.
                return \App\Models\Refractions::with('dispensingAuthorizedBy:id,name')->where('consultation_id', (int) $this->prescriptionConsultationId)
                    ->where('dispensing_required', true)->latest('id')->first();
            }
            if (($this->cart[$this->changingDeskLens]['desk_lens'] ?? false) && $this->prescriptionConsultationId) {
                return app(DeskLensRequests::class)->prescriptionFor((int) $this->prescriptionConsultationId);
            }
            $this->changingDeskLens = null;
        }

        return app(DeskLensRequests::class)->forPatient((int) $this->patientId, $this->prescriptionConsultationId ? (int) $this->prescriptionConsultationId : null);
    }

    /** Stocked lenses for the picker; those named like the doctor's lens type (e.g. "Bifocal") first. */
    private function deskLensOptions(?\App\Models\Refractions $request): array
    {
        if (!$request) return [];
        $family = strtolower(trim((string) ($request->lensType ?? '')));
        $words = array_filter(preg_split('/[^a-z0-9]+/', $family) ?: [], fn ($word) => strlen($word) >= 3);
        $search = strtolower(trim($this->deskLensSearch));

        return Product::with('category')
            ->inActiveCategory()
            ->whereHas('category', fn ($category) => $category->where(fn ($c) => $c->where('type', 'lens')->orWhere('name', 'like', '%lens%')))
            ->where('selling_price', '>', 0)
            ->inStock()
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->limit(200)
            ->get()
            ->map(fn (Product $product) => [
                'id'      => $product->id,
                'name'    => $product->name,
                'price'   => (float) $product->selling_price,
                'stock'   => $product->stockLabel(),
                'matches' => $words !== [] && collect($words)->contains(fn ($word) => str_contains(strtolower($product->name), $word)),
            ])
            ->sortByDesc('matches')
            ->values()
            ->take(30)
            ->all();
    }

    /** "Change lens" on the bill: the lens list opens again; the next pick replaces this line. */
    public function startChangeDeskLens(string $cartKey): void
    {
        if (!($this->cart[$cartKey]['desk_lens'] ?? false) && !$this->canChangeDoctorLens($cartKey)) return;
        $this->changingDeskLens = $cartKey;
        $this->deskLensSearch = '';
        $this->lensChangeReason = '';
    }

    public function cancelChangeDeskLens(): void
    {
        $this->changingDeskLens = null;
        $this->deskLensSearch = '';
        $this->lensChangeReason = '';
    }

    /** The lens line the doctor put on this bill (not one picked at the desk). */
    public function isDoctorLens(?string $cartKey): bool
    {
        $line = $cartKey !== null ? ($this->cart[$cartKey] ?? null) : null;
        if (!is_array($line) || !($line['from_prescription'] ?? false) || ($line['is_frame'] ?? false) || ($line['desk_lens'] ?? false)) return false;
        $product = Product::with('category')->find($line['product_id'] ?? 0);

        return $product && \App\Support\Clinical\PrescribingRules::isLens($product);
    }

    /**
     * Changing this line changes the doctor's choice: the doctor's own lens line, or one already changed at the
     * till, while the doctor picks lenses and the owner lets the desk change them.
     */
    public function changesDoctorsChoice(?string $cartKey): bool
    {
        if ($cartKey === null || !$this->prescriptionConsultationId || !\App\Support\Clinical\PrescribingRules::deskChangesDoctorLens()) return false;

        return $this->isDoctorLens($cartKey) || (bool) ($this->cart[$cartKey]['desk_lens'] ?? false);
    }

    /** "Change lens" on the doctor's lens: only where the owner allows it, and before payment. */
    public function canChangeDoctorLens(string $cartKey): bool
    {
        return \App\Support\Clinical\PrescribingRules::deskChangesDoctorLens() && $this->prescriptionConsultationId && $this->isDoctorLens($cartKey);
    }

    /** Takes the desk-picked lens off the bill (its saved line too), before another one goes on. */
    private function dropDeskLensLine(string $cartKey): void
    {
        $line = $this->cart[$cartKey] ?? null;
        unset($this->cart[$cartKey]);
        if (!is_array($line) || !$this->patientId) return;

        Cart::where('patient_id', $this->patientId)->where('purchased', false)
            ->when(!empty($line['cart_id']),
                fn ($query) => $query->whereKey($line['cart_id']),
                fn ($query) => $query->where('dispensed_by', Auth::id())->where('product_id', $line['product_id']))
            ->delete();
    }

    /** The cashier picks the lens for the doctor's prescription: one lens line on that visit's bill. */
    public function addDeskLens($productId): void
    {
        $request = $this->deskLensRequest();
        if (!$request) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'This patient has no prescription waiting for a lens.']);
            return;
        }

        $product = Product::with('category')->find($productId);
        if (!$product || !\App\Support\Clinical\PrescribingRules::isLens($product) || !$product->inActiveCategory()) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Choose a lens from the list.']);
            return;
        }
        if (!$product->canSupply()) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => $product->name.' is out of stock.']);
            return;
        }

        // "Change lens": the new pick replaces the old line, at its own price.
        $doctorLens = null;
        if ($this->changingDeskLens !== null) {
            $oldKey = $this->changingDeskLens;
            if ((int) ($this->cart[$oldKey]['product_id'] ?? 0) === (int) $product->id) {
                $this->changingDeskLens = null;
                $this->deskLensSearch = '';
                return;
            }
            // The doctor's own choice: only with the owner's switch, and with a reason kept on the prescription.
            if ($this->isDoctorLens($oldKey) || $this->changesDoctorsChoice($oldKey)) {
                if (!$this->changesDoctorsChoice($oldKey)) {
                    $this->dispatch('notify', ...['type' => 'error', 'message' => 'Only the doctor can change this lens.']);
                    return;
                }
                $reason = trim($this->lensChangeReason);
                if (mb_strlen($reason) < 3) {
                    $this->addError('lensChangeReason', 'Say why the lens is changed, for example "patient wanted Photo Gray".');
                    return;
                }
                // Changed twice: the doctor's choice is still the first one.
                $earlier = (string) ($request->lens_change_note ?? '');
                $doctorChose = str_starts_with($earlier, 'Doctor chose ') ? \Illuminate\Support\Str::between($earlier, 'Doctor chose ', ';') : null;
                $doctorLens = ['name' => $doctorChose ?: (Product::find($this->cart[$oldKey]['product_id'])?->name ?? 'the doctor\'s lens'), 'reason' => mb_substr($reason, 0, 150)];
            }
            $this->changingDeskLens = null;
            $this->dropDeskLensLine($oldKey);
        }

        // The lens belongs to the doctor's visit, so the spectacle order and the receipt follow it.
        $consultationId = (int) $request->consultation_id;
        if ((int) $this->prescriptionConsultationId !== $consultationId) {
            $this->prescriptionConsultationId = $consultationId;
            $this->visitClearanceUuid = \App\Models\CashierPatientClearance::whereHas('consultation', fn ($query) => $query->whereKey($consultationId))->value('uuid');
        }

        $key = 'desk_lens_'.$product->id;
        $this->cart[$key] = [
            'product_id'        => (int) $product->id,
            'quantity'          => 1,
            'frequency'         => null,
            'duration_value'    => null,
            'duration_unit'     => null,
            'eye'               => null,
            'cart_id'           => null,
            'from_prescription' => false,
            'is_frame'          => false,
            'desk_lens'         => true,
        ];

        $this->deskLensSearch = '';
        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();
        $this->persistCart($key);

        if ($doctorLens) {
            // The doctor's choice stays on the record: the doctor sees it, and the spectacle order carries it.
            $note = 'Doctor chose '.$doctorLens['name'].'; changed at the till to '.$product->name.' by '.(Auth::user()->name ?? 'staff')
                .' on '.now()->format('d M Y H:i').': '.$doctorLens['reason'];
            $request->forceFill(['lens_change_note' => mb_substr($note, 0, 300)])->save();
            \App\Models\AuditTrail::record('prescription.lens_changed_at_till', $note, $request, ['lens' => $doctorLens['name']], ['lens' => $product->name, 'reason' => $doctorLens['reason']],
                (int) $this->patientId);
            $this->lensChangeReason = '';
            $this->resetErrorBag('lensChangeReason');
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Lens changed to '.$product->name.'. The doctor will see why.']);
            return;
        }

        $this->dispatch('notify', ...['type' => 'success', 'message' => $product->name.' added for '.($request->lensType ?: 'the prescription').'.']);
    }

    /** "+ Walk-in sale": a direct purchase with the item picker open. */
    public function startWalkIn(): void
    {
        $this->selectDirectPurchaseMode();
        $this->dispatch('pos-open-picker');
    }

    public function loadAllPendingCarts()
    {
        try {
            Log::info('=== loadAllPendingCarts START ===');

            // Fetch doctor prescription carts that are waiting for cashier checkout.
            $pendingCarts = Cart::with(['product', 'patient', 'dispensedBy'])
                ->where('purchased', false)
                ->where('status', 'pending')
                ->where('quantity', '>', 0) // a line left at 0 is not for sale
                ->whereNotNull('consultation_id')
                ->where('consultation_id', '!=', 0)
                ->orderBy('created_at', 'desc')
                ->limit(500)
                ->get();

            if ($pendingCarts->isEmpty()) {
                $this->dispatch('notify', ...[
                    'type'    => 'info',
                    'message' => 'No doctor prescription carts are waiting.'
                ]);
                return;
            }

            // Group the items by patient so one patient shows as one "Order"
            $groupedCarts = $pendingCarts->groupBy('patient_id');
            $cartsData    = [];

            foreach ($groupedCarts as $patientId => $items) {
                $firstItem = $items->first();
                $patient   = $firstItem->patient;
                $dispenser = $firstItem->dispensedBy; // The Doctor/Pharmacist who added items

                $cartsData[] = [
                    'patient_id'       => $patientId,
                    'patient_name'     => $patient ? $patient->name : 'Walk-in Patient',
                    'patient_contact'  => $patient ? $patient->contact : 'N/A',
                    'patient_number'   => $patient ? $patient->pxnumber : 'N/A',
                    // Show the name of the person who prepared the order
                    'cashier_name'     => $dispenser ? $dispenser->name : 'System',
                    'cashier_id'       => $firstItem->dispensed_by,
                    'item_count'       => $items->count(),
                    'total_quantity'   => $items->sum('quantity'),
                    'total_amount'     => (float) $items->sum('total'),
                    'created_at'       => $firstItem->created_at->format('d M Y, h:i A'),
                    'created_at_human' => $firstItem->created_at->diffForHumans(),
                    'consultation_id'   => $firstItem->consultation_id,
                    // 'is_mine' tells the Cashier if THEY were the one who added the items
                    'is_mine'          => $firstItem->dispensed_by == Auth::id(),
                    'items'            => $items->map(function ($item) {
                        return [
                            'product_name' => $item->product ? $item->product->name : 'Unknown Product',
                            'quantity'     => $item->quantity,
                            'frequency'    => $item->frequency,
                            'duration_value' => $item->duration_value,
                            'duration_unit' => $item->duration_unit,
                            'eye'          => $item->eye,
                            'instructions' => collect([
                                \App\Support\Clinical\DrugCourse::form($item)?->doseLabel($item->dose),
                                \App\Enums\MealTiming::tryFrom((string) $item->meal_timing)?->label(),
                                \App\Support\Clinical\DrugInstructions::line($item->instructions, $item->taper),
                            ])->filter()->implode(' · ') ?: null,
                            'price'        => (float) $item->price,
                            'total'        => (float) $item->total,
                        ];
                    })->toArray()
                ];
            }

            // Sort so that carts created by the current user appear at the top
            usort($cartsData, function ($a, $b) {
                return $b['is_mine'] <=> $a['is_mine'];
            });

            // Send the data to the Alpine.js modal
            $this->dispatch('show-pending-carts', ...[
                'carts'         => $cartsData,
                'totalCarts'    => count($cartsData),
                'currentUserId' => Auth::id()
            ]);

        } catch (\Exception $e) {
            Log::error('loadAllPendingCarts ERROR: ' . $e->getMessage());
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Failed to load queue: ' . $e->getMessage()
            ]);
        }
    }

    public function loadApprovedDiscounts()
    {
        $requests = DiscountApprovalRequest::with(['patient', 'cashier', 'approver'])
            ->where('status', DiscountApprovalRequest::STATUS_APPROVED)
            ->where('cashier_id', Auth::id())
            ->latest('approved_at')
            ->latest()
            ->get();

        $approvedDiscounts = $requests
            ->filter(function ($request) {
                if ($this->discountRequestCartIsStillOpen($request)) {
                    return true;
                }

                $this->dropStaleDiscountRequest($request);
                return false;
            })
            ->map(function ($request) {
                return [
                    'id' => $request->id,
                    'patient_id' => $request->patient_id,
                    'patient_name' => $request->patient->name ?? 'Walk-in Patient',
                    'patient_number' => $request->patient->pxnumber ?? 'N/A',
                    'cashier_name' => $request->cashier->name ?? 'Cashier',
                    'approver_name' => $request->approver->name ?? 'Manager',
                    'discount_type' => $request->discount_type,
                    'discount_value' => (float) $request->discount_value,
                    'discount_amount' => (float) $request->discount_amount,
                    'gross_amount' => (float) $request->gross_amount,
                    'final_amount' => (float) $request->final_amount,
                    'price_increase' => $request->priceIncreaseTotal(),
                    'approved_at' => optional($request->approved_at)->format('d M Y, h:i A') ?? $request->updated_at->format('d M Y, h:i A'),
                    'approved_at_human' => optional($request->approved_at ?? $request->updated_at)->diffForHumans(),
                    'items' => collect($request->cart_snapshot ?? [])->map(function ($item) {
                        return [
                            'name' => $item['name'] ?? 'Item',
                            'quantity' => (int) ($item['quantity'] ?? 1),
                            'total' => (float) ($item['total'] ?? $item['subtotal'] ?? 0),
                            'price_increase' => (float) ($item['price_increase'] ?? 0),
                        ];
                    })->values()->toArray(),
                ];
            })
            ->values()
            ->toArray();

        if (empty($approvedDiscounts)) {
            $this->dispatch('notify', ...[
                'type' => 'info',
                'message' => 'No approved discounts are waiting for you.',
            ]);
        }

        $this->dispatch('show-approved-discounts', ...[
            'discounts' => $approvedDiscounts,
            'totalDiscounts' => count($approvedDiscounts),
        ]);
    }

    public function applyApprovedDiscount($requestId)
    {
        $request = DiscountApprovalRequest::with(['patient', 'approver'])
            ->where('cashier_id', Auth::id())
            ->where('status', DiscountApprovalRequest::STATUS_APPROVED)
            ->find($requestId);

        if (!$request) {
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'Approved discount was not found or has already been used.',
            ]);
            return;
        }

        if (!$this->discountRequestCartIsStillOpen($request)) {
            $this->dropStaleDiscountRequest($request);

            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => $request->patient_id
                    ? 'This approved discount can no longer be used because the cart was already sold or deleted.'
                    : 'This approved walk-in discount has expired (after ' . DiscountApprovalRequest::DIRECT_PURCHASE_OPEN_HOURS . ' hours). Ask for approval again.',
            ]);
            return;
        }

        if ($request->patient_id) {
            $this->patientId = $request->patient_id;
            $this->purchaseMode = 'patient';
            $this->directCustomerName = '';
            $this->patientSearchTerm = $request->patient->name ?? '';
            $this->showPatientDropdown = false;
            $this->resetInsuranceChoices();
            $this->loadPatientCart(null, $this->discountRequestCartIds($request)->toArray());
        }

        if (empty($this->cart)) {
            $this->loadCartFromDiscountSnapshot($request->cart_snapshot ?? []);
        }

        // Price raises live only on the till: put back the ones the approver saw.
        $this->restoreSnapshotPriceIncreases($request->cart_snapshot ?? []);

        if (!$this->currentCartMatchesDiscountRequest($request)) {
            $this->resetDiscountApproval();

            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'The current cart no longer matches this approved discount (items, quantities or raised prices changed).',
            ]);
            return;
        }

        $this->discountType = $request->discount_type;
        $this->discountValue = (float) $request->discount_value;
        $this->calculateTotal();

        $discountEligibleSubtotal = $this->getDiscountEligibleSubtotal();
        if ($discountEligibleSubtotal <= 0) {
            $this->resetDiscountApproval();
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'Approved discounts can only be applied to Frames and Lenses.',
            ]);
            return;
        }

        $this->discountAmount = min((float) $request->discount_amount, (float) $discountEligibleSubtotal);
        $this->finalAmount = max(0, (float) $this->totalAmount - (float) $this->discountAmount);
        $this->applyInsuranceSplit();
        $this->discountApproved = true;
        $this->discountApprovedBy = $request->approver->name ?? 'Manager';
        $this->discountApprovedById = $request->approved_by;
        $this->pendingDiscountApprovalId = $request->id;
        $this->pendingDiscountApprovalStatus = $request->status;
        $this->updateChange();
        $this->newPaymentAmount = $this->amountDue > 0 ? $this->amountDue : '';

        $this->dispatch('close-approved-discounts-modal');
        $this->dispatch('pos-cart-loaded');
        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Approved discount and cart loaded. Proceed with payment.',
        ]);
    }

    public function loadCartFromList($patientId, $consultationId = null)
    {
        $patient = Patient::find($patientId);
        if (!$patient) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Patient not found.'
            ]);
            return;
        }

        $this->patientId = $patient->id;
        $this->purchaseMode = 'patient';
        $this->directCustomerName = '';
        $this->patientSearchTerm = $patient->name;
        $this->showPatientDropdown = false;
        $this->resetInsuranceChoices();
        $this->loadPatientCart($consultationId);
        $this->newPaymentAmount = $this->amountDue > 0 ? $this->amountDue : '';

        $this->dispatch('close-pending-carts-modal');
        $this->dispatch('pos-cart-loaded');
        $lensRequest = $this->deskLensRequest();
        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => $lensRequest && count($this->cart) === 0
                ? 'Choose the lens for ' . $patient->name . ' (' . ($lensRequest->lensType ?: 'glasses') . ') with the patient.'
                : count($this->cart) . ' item(s) loaded for ' . $patient->name . '. Proceed with payment.'
                    . ($lensRequest ? ' The lens is still to choose.' : '')
        ]);
    }

    public function deletePendingCart($patientId, $cashierId)
    {
        try {
            if ($cashierId !== Auth::id()) {
                $this->dispatch('notify', ...[
                    'type'    => 'error',
                    'message' => 'You can only delete your own carts.'
                ]);
                return;
            }

            $deleted = Cart::where('patient_id', $patientId)
                ->where('dispensed_by', $cashierId)
                ->where('purchased', false)
                ->where('status', 'pending')
                ->delete();

            if ($deleted > 0) {
                $this->dispatch('notify', ...[
                    'type'    => 'success',
                    'message' => 'Cart deleted successfully.'
                ]);
                $this->loadAllPendingCarts();
            } else {
                $this->dispatch('notify', ...[
                    'type'    => 'warning',
                    'message' => 'No items found to delete.'
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Delete pending cart error: ' . $e->getMessage());
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Failed to delete cart.'
            ]);
        }
    }

    /* ===================== CART ===================== */

    /** Also called when a product is clicked in the grid (PosProductGrid). */
    #[On('pos-add-product')]
    public function addToCart($productId)
    {
        $product = Product::with('category')->find($productId);
        if (!$product || !$product->canSupply()) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Product not available or out of stock.'
            ]);
            return;
        }

        if (!$product->inActiveCategory()) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => $product->name . ' is in a category that has been switched off.']);
            return;
        }

        // A registered patient buys drugs and lenses on a doctor's prescription; frames, services
        // and other items can be sold at the till straight away.
        // With a prescription loaded the desk still does not add them: a second copy of the
        // doctor's drug or lens would be billed twice and lock up on the doctor's screen.
        $deskAddsRx = \App\Support\Clinical\PrescribingRules::deskAddsRxItems();
        $deskRxAdded = false;
        if ($this->patientId && $this->needsPrescription($product) && $deskAddsRx) {
            // Owner switch (Settings → Prescribing): the desk may add drugs and lenses too. The lens for a
            // prescription waiting at the desk still goes through its picker, and the doctor's own line is not doubled.
            if (\App\Support\Clinical\PrescribingRules::isLens($product) && $this->deskLensRequest()) {
                $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Choose the lens under "Lens for this prescription" on the bill.']);
                return;
            }
            $doctorsLine = collect($this->cart)->contains(fn ($line) => is_array($line) && ($line['from_prescription'] ?? false)
                && (int) ($line['product_id'] ?? 0) === (int) $product->id);
            if ($doctorsLine) {
                $this->dispatch('notify', ...['type' => 'warning', 'message' => $product->name.' is already on the bill from the doctor. To change it, ask the doctor to update the prescription.']);
                return;
            }
            $deskRxAdded = true;
        } elseif ($this->patientId && $this->needsPrescription($product)) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => \App\Support\Clinical\PrescribingRules::isLens($product) && $this->deskLensRequest()
                    ? 'Choose the lens under "Lens for this prescription" on the bill.'
                    : ($this->prescriptionConsultationId
                    ? $product->name . ' comes from the doctor. To change a drug or lens, or its quantity, ask the doctor to update the prescription on the patient\'s file.'
                    : $product->name . ' needs a doctor\'s prescription. The doctor adds it on the patient\'s file, then it loads here.'),
            ]);
            return;
        }

        $currentQty = isset($this->cart[$productId]) ? $this->cart[$productId]['quantity'] : 0;
        if (!$product->canSupply($currentQty + 1)) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'Cannot add more. Maximum stock: ' . $product->quantity
            ]);
            return;
        }

        $this->cart[$productId] = [
            'product_id' => $productId,
            'quantity'  => $currentQty + 1,
            'frequency' => null,
            'duration_value' => null,
            'duration_unit' => null,
            'eye'       => null,
            'cart_id'   => $this->cart[$productId]['cart_id'] ?? null,
            'price_increase' => $this->cart[$productId]['price_increase'] ?? 0,
            'price_increase_reason' => $this->cart[$productId]['price_increase_reason'] ?? null,
        ];

        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();
        $this->persistCart($productId);

        if ($currentQty === 0 && ($receipt = $this->servicesPaidAtRegistration()[(int) $productId] ?? null)) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => $product->name." was already paid at registration today ({$receipt}). Confirm on the bill whether to charge it again."]);
            return;
        }

        // The owner sees every drug or lens the desk put on a patient's bill (Settings → Prescribing).
        if ($deskRxAdded && $currentQty === 0) {
            AuditTrail::record('pos.desk_rx_item_added', 'Added '.$product->name.' at the till (not from the doctor)', $product, [],
                ['product' => $product->name, 'consultation_id' => $this->prescriptionConsultationId], (int) $this->patientId);
        }

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => $product->name . ' added to cart.'
        ]);
    }

    public function updateQuantity($cartKey, $qty)
    {
        // The lens picked for a prescription is one pair; another lens is picked with "Change lens".
        if (is_array($this->cart[$cartKey] ?? null) && ($this->cart[$cartKey]['desk_lens'] ?? false)) {
            return;
        }

        $productId = $this->getCartItemProductId($cartKey);
        $product = Product::find($productId);
        if (!$product) return;

        $qty = max(1, min((int) $qty, $product->maxSupply()));

        if (isset($this->cart[$cartKey])) {
            $this->cart[$cartKey]['quantity'] = $qty;
        } else {
            $this->cart[$cartKey] = [
                'product_id' => $productId,
                'quantity'  => $qty,
                'frequency' => null,
                'duration_value' => null,
                'duration_unit' => null,
                'eye'       => null,
                'cart_id'   => null,
            ];
        }

        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();
        $this->persistCart($cartKey);
    }

    /**
     * Services paid at registration for this patient's visit (today's registrations, and the
     * registration of the visit being billed), not refunded: product id => receipt number.
     */
    private function servicesPaidAtRegistration(): array
    {
        if (!$this->patientId) return [];
        $saleIds = \App\Models\CashierPatientClearance::where('patient_id', $this->patientId)
            ->where('payment_status', 'Paid')->whereNotNull('sale_id')
            ->where(fn ($q) => $q->whereDate('clearance_date', today())
                ->when($this->visitClearanceUuid, fn ($v) => $v->orWhere('uuid', $this->visitClearanceUuid)))
            ->pluck('sale_id');
        if ($saleIds->isEmpty()) return [];

        return SaleItem::join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereIn('sale_items.sale_id', $saleIds)
            ->where('sales.is_refunded', false)
            ->where('sale_items.notes', \App\Models\CashierPatientClearance::SERVICE_LINE)
            ->whereColumn('sale_items.refunded_quantity', '<', 'sale_items.dispensed_quantity')
            ->pluck('sales.transaction_id', 'sale_items.product_id')->all();
    }

    /**
     * Bill lines for a service the patient already paid at registration (added at the desk, or by
     * the doctor on the prescription) that nobody has answered yet: cart key => receipt number.
     */
    public function repeatServices(): array
    {
        $paid = $this->servicesPaidAtRegistration();
        if (!$paid) return [];

        $repeats = [];
        foreach ($this->cart as $cartKey => $cartItem) {
            $productId = (int) $this->getCartItemProductId($cartKey, $cartItem);
            if (isset($paid[$productId]) && !in_array($this->patientId.':'.$cartKey, $this->chargeAgain, true)) {
                $repeats[$cartKey] = $paid[$productId];
            }
        }

        return $repeats;
    }

    /** The desk confirms the patient is paying for this service again (a second one, say). */
    public function confirmChargeAgain($cartKey): void
    {
        $receipt = $this->repeatServices()[$cartKey] ?? null;
        if (!isset($this->cart[$cartKey]) || !$receipt) return;
        $this->chargeAgain[] = $this->patientId.':'.$cartKey;
        $product = Product::find($this->getCartItemProductId($cartKey, $this->cart[$cartKey]));
        AuditTrail::record('pos.paid_service_charged_again', 'Charged '.($product->name ?? 'a service').' again at the till: already paid at registration ('.$receipt.')',
            $product, [], ['receipt' => $receipt, 'consultation_id' => $this->prescriptionConsultationId], (int) $this->patientId);
    }

    /**
     * Take a service already paid at registration off this bill. A desk line is removed; the doctor's
     * line (which the desk can't remove) is settled by the registration payment, so it no longer waits here.
     */
    public function leaveOffPaidService($cartKey): void
    {
        $cartItem = $this->cart[$cartKey] ?? null;
        $receipt = $this->repeatServices()[$cartKey] ?? null;
        if (!$cartItem || !$receipt) return;

        $fromDoctor = is_array($cartItem) && ($cartItem['from_prescription'] ?? false);
        if (!$fromDoctor) {
            $this->removeFromCart($cartKey);
            return;
        }

        $productId = $this->getCartItemProductId($cartKey, $cartItem);
        unset($this->cart[$cartKey]);
        if (!empty($cartItem['cart_id'])) {
            Cart::where('id', $cartItem['cart_id'])->where('patient_id', $this->patientId)->where('purchased', false)
                ->update(['purchased' => true, 'status' => 'completed', 'is_dispensed' => true, 'dispensed_at' => now()]);
        }
        $this->hasPrescriptionCart = collect($this->cart)->contains(fn ($item) => is_array($item) && ($item['from_prescription'] ?? false));
        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();
        $product = Product::find($productId);
        AuditTrail::record('pos.paid_service_left_off', 'Left '.($product->name ?? 'a service').' off the bill: the doctor\'s line was already paid at registration ('.$receipt.')',
            $product, [], ['receipt' => $receipt, 'cart_id' => $cartItem['cart_id'] ?? null, 'consultation_id' => $this->prescriptionConsultationId], (int) $this->patientId);
        $this->dispatch('notify', ...['type' => 'success', 'message' => ($product->name ?? 'The service').' left off: it was paid at registration ('.$receipt.').']);
    }

    public function removeFromCart($cartKey)
    {
        $cartItem = $this->cart[$cartKey] ?? null;
        if ($this->changingDeskLens === (string) $cartKey) {
            $this->changingDeskLens = null;
        }

        // Block removal of non-Frame prescription items
        if (
            is_array($cartItem) &&
            ($cartItem['from_prescription'] ?? false) &&
            !($cartItem['is_frame'] ?? false)
        ) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Prescription items can only be removed if they belong to the Frame category.',
            ]);
            return;
        }

        $productId = $this->getCartItemProductId($cartKey, $cartItem);
        unset($this->cart[$cartKey]);
        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();

        if ($this->patientId) {
            if (is_array($cartItem) && !empty($cartItem['cart_id'])) {
                Cart::where('id', $cartItem['cart_id'])
                    ->where('patient_id', $this->patientId)
                    ->where('purchased', false)
                    ->delete();
            } else {
                Cart::where('patient_id', $this->patientId)
                    ->where('dispensed_by', Auth::id())
                    ->where('product_id', $productId)
                    ->where('purchased', false)
                    ->delete();
            }
        }

        $this->dispatch('notify', ...[
            'type'    => 'info',
            'message' => 'Item removed from cart.'
        ]);
    }

    public function clearCart()
    {
        if (empty($this->cart)) return;

        if ($this->patientId) {
            Cart::where('patient_id', $this->patientId)
                ->where('purchased', false)
                ->delete();
        }

        $this->cart                = [];
        $this->payments            = [];
        $this->newPaymentMethod    = PaymentMethods::first(PaymentMethods::CLINIC);
        $this->newPaymentAmount    = '';
        $this->amountPaid          = 0;
        $this->discountValue       = 0;
        $this->hasPrescriptionCart        = false;
        $this->prescriptionConsultationId = null;
        $this->visitClearanceUuid         = null;
        $this->frameSearchTerm            = '';
        $this->frameSearchResults         = [];
        $this->rotateCheckoutIdempotencyKey();
        $this->resetDiscountApproval();
        $this->calculateTotal();

        $this->dispatch('notify', ...[
            'type'    => 'info',
            'message' => 'Cart cleared successfully.'
        ]);
    }

    /* ===================== RAISE PRICE (add-on) ===================== */

    /** The clinic has the add-on and this person may raise prices at the till. */
    public function canRaisePrices(): bool
    {
        return \App\Services\LicenseService::has(\App\Support\Feature::POS_PRICE_INCREASE)
            && \App\Support\Access\Access::can('pos.raise_price');
    }

    /** Prices of this product may be raised here: the add-on, the permission and the owner's category switch. */
    public function canRaisePriceOf(?Product $product): bool
    {
        return $product !== null && (bool) ($product->category?->price_increase) && $this->canRaisePrices();
    }

    /**
     * The GHS amount added to each item on a cart line. The cart is browser state, so it counts only
     * when this person may raise this product's price now; anything else is 0.
     */
    private function lineIncrease($cartItem, Product $product): float
    {
        $increase = is_array($cartItem) ? ($cartItem['price_increase'] ?? 0) : 0;
        if (!is_numeric($increase) || (float) $increase <= 0 || !$this->canRaisePriceOf($product)) {
            return 0.0;
        }

        return round(min((float) $increase, 1000000), 2);
    }

    /** Add an amount (GHS, per item) to a line's price, or remove it with 0. Locked once paid: it is only on the open cart. */
    public function raisePrice($cartKey, $amount, $reason = null): void
    {
        if (!isset($this->cart[$cartKey]) || !is_array($this->cart[$cartKey])) {
            return;
        }
        $product = Product::with('category')->find($this->getCartItemProductId($cartKey, $this->cart[$cartKey]));
        if (!$this->canRaisePriceOf($product)) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'The price of this item cannot be raised here.']);
            return;
        }

        $amount = is_numeric($amount) ? round((float) $amount, 2) : -1;
        if ($amount < 0 || $amount > 1000000) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Enter the amount to add, in ' . currency() . ' (0 to remove it).']);
            return;
        }
        $reason = trim(Str::limit(strip_tags((string) $reason), 250, ''));

        $this->cart[$cartKey]['price_increase'] = $amount;
        $this->cart[$cartKey]['price_increase_reason'] = $amount > 0 && $reason !== '' ? $reason : null;

        // A new price means a new bill: drop a discount and any payments typed in so far.
        $this->resetDiscountApprovalForCartChange();
        $this->payments = [];
        $this->calculateTotal();
        $this->newPaymentAmount = $this->amountDue > 0 ? $this->amountDue : '';

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => $amount > 0
                ? $product->name . ': ' . currency() . ' ' . number_format($amount, 2) . ' added to the price.'
                : $product->name . ': back to the list price.',
        ]);
    }

    /** cartKey => ['unit' => price charged per item, 'list' => list price, 'increase' => amount added] for the cart view. */
    private function linePrices(\Illuminate\Support\Collection $products): array
    {
        $prices = [];
        foreach ($this->cart as $cartKey => $cartItem) {
            $product = $products[$this->getCartItemProductId($cartKey, $cartItem)] ?? null;
            if (!$product) continue;
            $split = $this->lineSplits[$cartKey] ?? null;
            $increase = $split['increase'] ?? $this->lineIncrease($cartItem, $product);
            $prices[$cartKey] = [
                'unit'      => (float) ($split['unit_price'] ?? ((float) $product->selling_price + $increase)),
                'list'      => (float) ($split['list_price'] ?? $product->selling_price),
                'increase'  => (float) $increase,
                'entered'   => is_array($cartItem) && is_numeric($cartItem['price_increase'] ?? null) ? (float) $cartItem['price_increase'] : 0.0,
                'reason'    => is_array($cartItem) ? ($cartItem['price_increase_reason'] ?? null) : null,
                'can_raise' => $this->canRaisePriceOf($product),
            ];
        }

        return $prices;
    }

    /* ===================== FRAME EDITING ===================== */

    private function isFrameProduct(Product $product): bool
    {
        return str_contains(strtolower($product->category->name ?? ''), 'frame');
    }

    /** Drugs and lenses are only sold to a registered patient on a doctor's prescription. */
    private function needsPrescription(Product $product): bool
    {
        $type = strtolower((string) ($product->category->type ?? ''));
        $name = strtolower((string) ($product->category->name ?? ''));

        return $product->isDrugCategory() || $type === 'lens' || str_contains($name, 'lens');
    }

    public function updatedFrameSearchTerm()
    {
        if (strlen($this->frameSearchTerm) < 2) {
            $this->frameSearchResults = [];
            return;
        }

        $frameCategoryIds = Category::whereRaw('LOWER(name) LIKE ?', ['%frame%'])->pluck('id');

        $this->frameSearchResults = Product::with('category')
            ->inActiveCategory()
            ->whereIn('category_id', $frameCategoryIds)
            ->searchNameOrBatch($this->frameSearchTerm)
            ->inStock()
            ->orderBy('name')
            ->limit(8)
            ->get()
            ->map(fn ($p) => [
                'id'    => $p->id,
                'name'  => $p->name,
                'batch' => $p->batch_number ?? '',
                'price' => (float) $p->selling_price,
                'stock' => $p->made_to_order ? 'Made to order' : $p->quantity,
            ])
            ->toArray();
    }

    public function addFrameProduct($productId)
    {
        $product = Product::with('category')->find($productId);

        if (!$product) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Product not found.']);
            return;
        }

        if (!$this->isFrameProduct($product) || !$product->inActiveCategory()) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Only frames from an active Frames category can be added here.']);
            return;
        }

        if (!$product->canSupply()) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'This frame is out of stock.']);
            return;
        }

        // Check if already in cart; if so, increment quantity
        foreach ($this->cart as $cartKey => $cartItem) {
            $existingProductId = $this->getCartItemProductId($cartKey, $cartItem);
            if ($existingProductId === (int) $productId) {
                $currentQty = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
                if (!$product->canSupply($currentQty + 1)) {
                    $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Maximum stock reached for this frame.']);
                    return;
                }
                if (is_array($this->cart[$cartKey])) {
                    $this->cart[$cartKey]['quantity'] = $currentQty + 1;
                } else {
                    $this->cart[$cartKey] = $currentQty + 1;
                }
                $this->resetDiscountApprovalForCartChange();
                $this->calculateTotal();
                $this->persistCart($cartKey);
                $this->frameSearchTerm    = '';
                $this->frameSearchResults = [];
                $this->dispatch('notify', ...['type' => 'success', 'message' => $product->name . ' quantity updated.']);
                return;
            }
        }

        // New item — add as a regular (non-prescription) cart entry
        $this->cart[$productId] = [
            'product_id'       => (int) $productId,
            'quantity'         => 1,
            'frequency'        => null,
            'eye'              => null,
            'cart_id'          => null,
            'from_prescription' => false,
            'is_frame'         => true,
        ];

        $this->resetDiscountApprovalForCartChange();
        $this->calculateTotal();
        $this->persistCart($productId);

        $this->frameSearchTerm    = '';
        $this->frameSearchResults = [];

        $this->dispatch('notify', ...['type' => 'success', 'message' => $product->name . ' added to cart.']);
    }

    /* ===================================================== */

    public function updateCartItemMetadata($cartKey, $frequency, $eye)
    {
        if (!isset($this->cart[$cartKey])) return;

        $productId = $this->getCartItemProductId($cartKey);
        $product = Product::with('category')->find($productId);

        if (!$product) {
            return;
        }

        if (!$product->isDrugCategory()) {
            $frequency = null;
            $eye = null;
        }

        if (is_array($this->cart[$cartKey])) {
            $this->cart[$cartKey]['product_id'] = $productId;
            $this->cart[$cartKey]['frequency'] = $frequency ?: null;
            $this->cart[$cartKey]['eye']       = $eye ?: null;
        } else {
            $qty = $this->cart[$cartKey];
            $this->cart[$cartKey] = [
                'product_id' => $productId,
                'quantity'  => $qty,
                'frequency' => $frequency ?: null,
                'eye'       => $eye ?: null,
                'cart_id'   => null,
            ];
        }

        $this->resetDiscountApprovalForCartChange();
        $this->persistCart($cartKey);

        if ($product->isDrugCategory()) {
            $this->dispatch('notify', ...[
                'type'    => 'success',
                'message' => 'Frequency and eye information updated.'
            ]);
        }
    }

    /* ===================== TOTALS ===================== */

    private function getCartItemProductId($cartKey, $cartItem = null): ?int
    {
        $cartItem = $cartItem ?? ($this->cart[$cartKey] ?? null);

        if (is_array($cartItem) && !empty($cartItem['product_id'])) {
            return (int) $cartItem['product_id'];
        }

        return is_numeric($cartKey) ? (int) $cartKey : null;
    }

    private function getCartProductIds(): array
    {
        return collect($this->cart)
            ->map(fn ($cartItem, $cartKey) => $this->getCartItemProductId($cartKey, $cartItem))
            ->filter()
            ->unique()
            ->values()
            ->toArray();
    }

    // Fetches cart products once per request; subsequent calls return the cached collection.
    private function fetchCartProducts(): \Illuminate\Support\Collection
    {
        if ($this->cachedCartProducts === null) {
            $productIds = $this->getCartProductIds();
            $this->cachedCartProducts = $productIds
                ? Product::with('category')->whereIn('id', $productIds)->get()->keyBy('id')
                : collect();
        }
        return $this->cachedCartProducts;
    }

    private function isDiscountEligibleProduct($product): bool
    {
        $categoryName = strtolower($product->category->name ?? '');

        return str_contains($categoryName, 'frame') || str_contains($categoryName, 'lens');
    }

    private function getDiscountEligibleSubtotal(): float
    {
        $products = $this->fetchCartProducts();

        return round(collect($this->cart)->map(function ($cartItem, $cartKey) use ($products) {
            $productId = $this->getCartItemProductId($cartKey, $cartItem);
            $product = $products[$productId] ?? null;

            if (!$product || !$this->isDiscountEligibleProduct($product)) {
                return 0;
            }

            $qty = is_array($cartItem) ? ($cartItem['quantity'] ?? 1) : $cartItem;

            return (float) $qty * (float) $product->selling_price;
        })->sum(), 2);
    }

    private function calculateTotal()
    {
        // What the payment box was filled with, to refresh it below if the cashier left it as filled.
        $remainingBefore = round(max(0, (float) $this->amountDue - $this->getTotalPaid()), 2);
        $this->recalculateTotal();
        $this->refreshFilledPaymentAmount($remainingBefore);
    }

    /**
     * The payment box is filled with what is left to pay. When the bill changes (a discount applied or
     * approved, an item added, a price raised), a box still holding the old figure follows the new one,
     * so a cashier pressing Add does not take the pre-discount amount. A figure the cashier typed stays.
     */
    private function refreshFilledPaymentAmount(float $remainingBefore): void
    {
        $typed = $this->newPaymentAmount;
        $leftAsFilled = $typed === '' || $typed === null
            || (is_numeric($typed) && abs((float) $typed - $remainingBefore) < 0.005);
        if (!$leftAsFilled) {
            return;
        }
        $remaining = round(max(0, (float) $this->amountDue - $this->getTotalPaid()), 2);
        $this->newPaymentAmount = $remaining > 0 ? $remaining : '';
    }

    private function recalculateTotal(): void
    {
        $this->totalAmount = 0;

        $this->lineSplits = [];
        $insurer = $this->cartInsurer();
        $this->insurerName = $insurer?->name;

        if (empty($this->cart)) {
            $this->hasFramesOrLenses = false;
            $this->partPaymentAllowed = false;
            $this->minimumDueNow = 0;
            $this->isPartPayment     = false;
            $this->discountAmount    = 0;
            $this->finalAmount       = 0;
            $this->computedInsurerAmount = 0;
            $this->applyInsuranceSplit();
            $this->updateChange();
            return;
        }

        $this->cachedCartProducts = null; // invalidate so we get fresh data after cart changes
        $products = $this->fetchCartProducts();
        $billInsurer = $insurer && $this->billInsurer;
        foreach ($this->cart as $cartKey => $cartItem) {
            $productId = $this->getCartItemProductId($cartKey, $cartItem);

            if (isset($products[$productId])) {
                $qty      = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
                $increase = $this->lineIncrease($cartItem, $products[$productId]);
                $split = $billInsurer
                    ? $this->insuranceBilling()->splitLine($insurer, $products[$productId], (int) $qty, $increase)
                    : ['unit_price' => round((float) $products[$productId]->selling_price + $increase, 2), 'insurer' => 0.0];
                // What the line would cost without the increase (an insurer's tariff can swallow some of it).
                $listUnit = $increase <= 0 ? $split['unit_price'] : ($billInsurer
                    ? $this->insuranceBilling()->splitLine($insurer, $products[$productId], (int) $qty)['unit_price']
                    : (float) $products[$productId]->selling_price);
                $this->lineSplits[$cartKey] = [
                    'unit_price' => $split['unit_price'],
                    'insurer'    => $split['insurer'],
                    'list_price' => round((float) $listUnit, 2),
                    'increase'   => round(max(0, $split['unit_price'] - $listUnit), 2),
                ];
                $this->totalAmount += $qty * $split['unit_price'];
            }
        }
        $this->computedInsurerAmount = round(collect($this->lineSplits)->sum('insurer'), 2);

        $this->totalAmount = (float) $this->totalAmount;

        $this->hasFramesOrLenses = $products->contains(fn ($product) => $this->isDiscountEligibleProduct($product));

        // Apply discount only to Frames and Lenses.
        $discountEligibleSubtotal = $this->getDiscountEligibleSubtotal();
        $discountValue = (float) ($this->discountValue ?? 0);
        if ($discountValue > 0 && $discountEligibleSubtotal > 0) {
            if ($this->discountType === 'percentage') {
                // Over 100% is a typing slip (an amount typed as a percent), never "the whole bill".
                $this->discountAmount = $discountValue > 100 ? 0 : round($discountEligibleSubtotal * ($discountValue / 100), 2);
            } else {
                $this->discountAmount = round(min($discountEligibleSubtotal, $discountValue), 2);
            }
        } else {
            $this->discountAmount = 0;
        }
        $this->finalAmount = max(0, $this->totalAmount - $this->discountAmount);

        $this->applyInsuranceSplit();

        // Auto-disable part payment if it is no longer allowed for this cart or nothing is due
        if (!$this->partPaymentAllowed || $this->amountDue <= 0) {
            $this->isPartPayment = false;
        }

        $this->amountPaid = $this->getTotalPaid();
        $this->updateChange();
    }

    /* ===================== INSURANCE ===================== */

    private function insuranceBilling(): InsuranceBilling
    {
        return $this->insuranceBilling ??= app(InsuranceBilling::class);
    }

    /** The patient's active insurer, when this sale can be billed to one. */
    private function cartInsurer(): ?Insurer
    {
        if ($this->cartInsurer === false) {
            $this->cartInsurer = $this->patientId && $this->purchaseMode !== 'direct'
                ? $this->insuranceBilling()->insurerFor(Patient::find($this->patientId))
                : null;
        }

        return $this->cartInsurer;
    }

    /** Set insurerAmount and amountDue from finalAmount and the coverage rules (or the cashier's override). */
    private function applyInsuranceSplit(): void
    {
        $final = round((float) $this->finalAmount, 2);
        $insurerAmount = 0.0;

        if ($this->cartInsurer() && $this->billInsurer) {
            $insurerAmount = (float) $this->computedInsurerAmount;
            if ($this->insurerOverride !== '' && $this->insurerOverride !== null && is_numeric($this->insurerOverride)) {
                $insurerAmount = round((float) $this->insurerOverride, 2);
            }
            $insurerAmount = min(max(0, $insurerAmount), $final);
        }

        $this->insurerAmount = round($insurerAmount, 2);
        $this->amountDue     = round(max(0, $final - $this->insurerAmount), 2);
        // Whatever changed the amount due (cart, discount, insurer share) also changes what may wait.
        $this->applyPartPaymentRule($this->fetchCartProducts());
    }

    /** True when the cashier changed what the rules say the insurer pays. */
    private function insuranceSplitChanged(): bool
    {
        return $this->cartInsurer() !== null
            && (!$this->billInsurer || abs((float) $this->insurerAmount - min((float) $this->computedInsurerAmount, (float) $this->finalAmount)) > 0.005);
    }

    private function resetInsuranceChoices(): void
    {
        $this->billInsurer     = true;
        $this->insurerOverride = '';
        $this->insuranceReason = '';
        $this->cartInsurer     = false;
    }

    public function updatedBillInsurer(): void
    {
        $this->insurerOverride = '';
        $this->payments = [];
        $this->calculateTotal();
        $this->newPaymentAmount = $this->amountDue > 0 ? $this->amountDue : '';
    }

    public function updatedInsurerOverride(): void
    {
        $this->payments = [];
        $this->calculateTotal();
        $this->newPaymentAmount = $this->amountDue > 0 ? $this->amountDue : '';
    }

    /**
     * Spread the sale's insurer share over its lines, in proportion to what the rules
     * gave each line (or to the line totals when the rules gave nothing), so each line
     * records its share for refunds and later claim adjustments.
     *
     * @return array<string, float> cartKey => insurer share
     */
    private function allocateInsurerToLines(array $lineTotals): array
    {
        $target = round((float) $this->insurerAmount, 2);
        $allocation = array_fill_keys(array_keys($lineTotals), 0.0);
        if ($target <= 0 || !$lineTotals) {
            return $allocation;
        }

        $weights = collect($this->lineSplits)->map(fn ($split) => (float) $split['insurer'])->only(array_keys($lineTotals))->all();
        if (array_sum($weights) <= 0) {
            $weights = $lineTotals;
        }
        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0) {
            return $allocation;
        }

        $allocated = 0.0;
        $keys = array_keys($weights);
        foreach ($keys as $i => $key) {
            $share = $i === count($keys) - 1
                ? round($target - $allocated, 2)
                : round($target * $weights[$key] / $totalWeight, 2);
            $share = min($share, (float) $lineTotals[$key]);
            $allocation[$key] = $share;
            $allocated += $share;
        }

        return $allocation;
    }

    /* ===================== SPLIT PAYMENT ===================== */

    /**
     * Per-item part payment (owner's rule on each category): what the patient pays for each line is its
     * price less its insurer share and its share of the frames/lenses discount; of that, the category's
     * holdable share may be left owing. The rest must be paid now.
     */
    private function applyPartPaymentRule(\Illuminate\Support\Collection $products): void
    {
        $eligible = $this->getDiscountEligibleSubtotal();
        $owed = [];
        $holdable = [];
        foreach ($this->cart as $cartKey => $cartItem) {
            $product = $products[$this->getCartItemProductId($cartKey, $cartItem)] ?? null;
            if (!$product) continue;
            $qty = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
            $gross = $qty * (float) ($this->lineSplits[$cartKey]['unit_price'] ?? $product->selling_price);
            $discount = $eligible > 0 && $this->isDiscountEligibleProduct($product) ? (float) $this->discountAmount * $qty * (float) $product->selling_price / $eligible : 0;
            $line = max(0, $gross - (float) ($this->lineSplits[$cartKey]['insurer'] ?? 0) - $discount);
            $owed[] = $line;
            $holdable[] = $line * ($product->category?->holdableShare() ?? 0.0);
        }
        // The cashier may change the insurer's share; spread the patient's actual amount the same way.
        $scale = array_sum($owed) > 0 ? (float) $this->amountDue / array_sum($owed) : 0;
        $canHold = round(array_sum($holdable) * $scale, 2);

        $this->partPaymentAllowed = $canHold > 0;
        $this->minimumDueNow = round(max(0, (float) $this->amountDue - $canHold), 2);
    }

    public function updatedIsPartPayment($enabled)
    {
        if ($enabled && !$this->patientId) {
            $this->isPartPayment = false;
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'Part payment requires a registered patient.',
            ]);
        }
    }

    public function addPayment()
    {
        $amount = round((float) ($this->newPaymentAmount ?? 0), 2);

        if (!PaymentMethods::isActive(PaymentMethods::CLINIC, $this->newPaymentMethod)) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Choose one of the payment methods shown.',
            ]);
            return;
        }

        if ($amount <= 0) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Enter a valid payment amount.',
            ]);
            return;
        }

        $this->payments[] = [
            'method' => $this->newPaymentMethod,
            'amount' => $amount,
        ];

        // Pre-fill next entry with remaining balance
        $remaining = max(0, round($this->amountDue - $this->getTotalPaid(), 2));
        $this->newPaymentAmount = $remaining > 0 ? $remaining : '';

        $this->amountPaid = $this->getTotalPaid();
        $this->updateChange();
    }

    public function removePayment($index)
    {
        array_splice($this->payments, $index, 1);
        $this->amountPaid = $this->getTotalPaid();

        // Pre-fill remaining after removal
        $remaining = max(0, round($this->amountDue - $this->getTotalPaid(), 2));
        $this->newPaymentAmount = $remaining > 0 ? $remaining : '';

        $this->updateChange();
    }

    public function selectNewPaymentMethod($method)
    {
        if (!PaymentMethods::isActive(PaymentMethods::CLINIC, $method)) {
            return;
        }
        $this->newPaymentMethod = $method;
        // Pre-fill with remaining when switching method
        $remaining = max(0, round($this->amountDue - $this->getTotalPaid(), 2));
        if ($remaining > 0 && (float) ($this->newPaymentAmount ?? 0) == 0) {
            $this->newPaymentAmount = $remaining;
        }
    }

    private function getTotalPaid(): float
    {
        return round(collect($this->payments)->sum('amount'), 2);
    }

    public function updatedDiscountType()
    {
        $this->resetDiscountApproval();
        $this->calculateTotal();
        $this->warnIfPercentOverHundred();
    }

    public function updatedDiscountValue()
    {
        $this->resetDiscountApproval();
        $this->calculateTotal();
        $this->warnIfPercentOverHundred();
    }

    /** A percentage over 100 counts as no discount; say why, and what was probably meant. */
    private function percentOverHundred(): bool
    {
        return $this->discountType === 'percentage' && is_numeric($this->discountValue) && (float) $this->discountValue > 100;
    }

    private function warnIfPercentOverHundred(): bool
    {
        if (!$this->percentOverHundred()) {
            return false;
        }

        $this->dispatch('notify', ...[
            'type'    => 'error',
            'message' => 'A discount cannot be more than 100%. To take ' . currency() . ' ' . number_format((float) $this->discountValue, 2) . ' off, choose the amount (' . currency() . ') button instead of %.',
        ]);

        return true;
    }

    private function resetDiscountApproval()
    {
        $this->discountApproved     = false;
        $this->discountApprovedBy   = null;
        $this->discountApprovedById = null;
        $this->pendingDiscountApprovalId = null;
        $this->pendingDiscountApprovalStatus = null;
    }

    private function resetDiscountApprovalForCartChange(): void
    {
        if ($this->discountApproved || $this->pendingDiscountApprovalId || (float) $this->discountAmount > 0) {
            $this->resetDiscountApproval();
        }
    }

    public function removeDiscount()
    {
        $this->discountValue = 0;
        $this->discountAmount = 0;
        $this->finalAmount = (float) $this->totalAmount;
        $this->applyInsuranceSplit();
        $this->resetDiscountApproval();
        $this->newPaymentAmount = max(0, round($this->amountDue - $this->getTotalPaid(), 2));
        $this->updateChange();

        $this->dispatch('notify', ...[
            'type' => 'info',
            'message' => 'Discount removed. You can sell at full price.',
        ]);
    }

    public function sellWithoutPendingDiscount()
    {
        $this->deletePendingDiscountRequestsForCurrentCart();
        $this->removeDiscount();
        $this->initiateCheckout();
    }

    public function confirmSellWithoutPendingDiscount($request = null)
    {
        if (!$request) {
            $request = $this->findPendingDiscountRequestForCurrentCart();
        }

        $this->dispatch('confirm-sell-without-pending-discount', ...[
            'discountAmount' => number_format((float) ($request->discount_amount ?? $this->discountAmount), 2),
            'fullAmount' => number_format((float) $this->totalAmount, 2),
            'discountedAmount' => number_format((float) ($request->final_amount ?? $this->finalAmount), 2),
        ]);
    }

    /* ===================== DISCOUNT APPROVAL ===================== */

    public function requestDiscountApproval()
    {
        if (!\App\Services\LicenseService::has(\App\Support\Feature::DISCOUNTS)) {
            $this->removeDiscount();
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Discounts are not included in your plan.']);
            return;
        }

        if (!$this->hasFramesOrLenses || $this->getDiscountEligibleSubtotal() <= 0) {
            $this->removeDiscount();
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'Discounts can only be applied to Frames and Lenses.',
            ]);
            return;
        }

        if ($this->warnIfPercentOverHundred()) {
            return;
        }

        if ($this->discountAmount <= 0) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'Enter a discount amount first.',
            ]);
            return;
        }

        // Without approvals (plans below Pro) the cashier's discount applies at once. With them, it
        // applies at once when it is within the seller's limit (set per role by the Owner).
        $approvalsOn = \App\Services\LicenseService::has(\App\Support\Feature::APPROVALS);
        if (!$approvalsOn || $this->discountWithinOwnLimit()) {
            $this->recordApprovedDiscount(Auth::user());

            $this->dispatch('notify', ...[
                'type' => 'success',
                'message' => 'Discount applied.',
            ]);
            return;
        }

        if ($this->pendingDiscountApprovalId) {
            $request = DiscountApprovalRequest::find($this->pendingDiscountApprovalId);
            if ($request && $request->status === DiscountApprovalRequest::STATUS_PENDING) {
                $this->dispatch('notify', ...[
                    'type' => 'info',
                    'message' => 'Discount approval request is already pending.',
                ]);
                return;
            }
        }

        $snapshot = $this->discountApprovalCartSnapshot();
        $duplicateRequest = $this->findActiveDiscountRequestForSnapshot($snapshot);

        if ($duplicateRequest && $this->discountRequestFitsTill($duplicateRequest)) {
            $this->pendingDiscountApprovalId = $duplicateRequest->id;
            $this->pendingDiscountApprovalStatus = $duplicateRequest->status;

            if ($duplicateRequest->status === DiscountApprovalRequest::STATUS_APPROVED) {
                $approver = $duplicateRequest->approver;
                $this->discountApproved = true;
                $this->discountApprovedBy = $approver->name ?? 'Manager';
                $this->discountApprovedById = $duplicateRequest->approved_by;
                $this->dispatch('notify', ...[
                    'type' => 'success',
                    'message' => 'This discount was already approved by ' . $this->discountApprovedBy . '. You can complete the sale now.',
                ]);
                return;
            }

            $this->dispatch('notify', ...[
                'type' => 'info',
                'message' => 'Discount approval request is already pending.',
            ]);
            return;
        }

        if ($duplicateRequest) {
            // The bill, its raised prices or the discount changed since that request: it no longer
            // describes this sale. Close it (kept on record) and ask again for what is on the till now.
            $duplicateRequest->update([
                'status' => DiscountApprovalRequest::STATUS_REJECTED,
                'rejected_at' => now(),
                'notes' => trim(($duplicateRequest->notes ? $duplicateRequest->notes . "\n" : '')
                    . 'Replaced by a new request from the till: the bill or the discount changed.'),
            ]);
        }

        $request = DiscountApprovalRequest::create([
            'cashier_id' => Auth::id(),
            'patient_id' => $this->patientId,
            'discount_type' => $this->discountType,
            'discount_value' => $this->discountValue,
            'discount_amount' => $this->discountAmount,
            'gross_amount' => $this->totalAmount,
            'final_amount' => $this->finalAmount,
            'cart_snapshot' => $snapshot,
            'status' => DiscountApprovalRequest::STATUS_PENDING,
        ]);

        // Notify all Managers and Super Admins that a discount needs approval
        \App\Services\NotificationService::sendToRoles(
            ['Manager', 'Super Admin'],
            'discount_approval_request',
            'Discount Approval Requested',
            Auth::user()->name . ' is requesting a '
                . $this->discountValue
                . ($this->discountType === 'percentage' ? '%' : ' ' . currency())
                . ' discount.',
            'fas fa-percent',
            'text-warning',
            route('admin.discount-approvals')
        );
        app(\App\Services\OwnerAlerts::class)->discountRequested($request);

        $this->pendingDiscountApprovalId = $request->id;
        $this->pendingDiscountApprovalStatus = $request->status;
        $this->showApprovalModal = false;
        $this->approvalEmail = '';
        $this->approvalPassword = '';
        $this->approvalError = '';

        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Discount approval request sent to a Manager or the Owner.',
        ]);
        return;
    }

    public function checkDiscountApprovalStatus()
    {
        if (!$this->pendingDiscountApprovalId || $this->discountApproved) {
            return;
        }

        $request = DiscountApprovalRequest::with('approver')->find($this->pendingDiscountApprovalId);

        if (!$request) {
            $this->pendingDiscountApprovalId = null;
            $this->pendingDiscountApprovalStatus = null;
            return;
        }

        $this->pendingDiscountApprovalStatus = $request->status;

        if ($request->status === DiscountApprovalRequest::STATUS_APPROVED) {
            $this->discountApproved = true;
            $this->discountApprovedBy = $request->approver->name ?? 'Manager';
            $this->discountApprovedById = $request->approved_by;

            $this->dispatch('notify', ...[
                'type' => 'success',
                'message' => 'Discount approved by ' . $this->discountApprovedBy . '. You can complete the sale now.',
            ]);
            return;
        }

        if ($request->status === DiscountApprovalRequest::STATUS_REJECTED) {
            $this->pendingDiscountApprovalId = null;
            $this->pendingDiscountApprovalStatus = null;
            $this->discountValue = 0;
            $this->calculateTotal();

            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'Discount request was rejected.',
            ]);
        }
    }

    public function approveDiscount()
    {
        $this->approvalError = '';

        $throttleKey = 'discount-approve:' . (request()->ip() ?? auth()->id());

        if (RateLimiter::tooManyAttempts($throttleKey, maxAttempts: 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->approvalError    = "Too many failed attempts. Please wait {$seconds} seconds before trying again.";
            $this->approvalPassword = '';
            return;
        }

        $approver = \App\Models\User::where('email', trim($this->approvalEmail))
            ->where('is_active', true)
            ->first();

        if (!$approver || !\Illuminate\Support\Facades\Hash::check($this->approvalPassword, $approver->password)) {
            RateLimiter::hit($throttleKey, decay: 600); // 10-minute window
            $this->approvalError    = 'Invalid credentials. Please try again.';
            $this->approvalPassword = '';
            return;
        }

        if (!\App\Support\Access\Access::allows($approver, 'approve.discounts')) {
            RateLimiter::hit($throttleKey, decay: 600);
            $this->approvalError    = 'This account does not have permission to approve discounts. A Manager or the Owner is required.';
            $this->approvalPassword = '';
            return;
        }

        $approverRoles = $approver->getRoleNames();
        if (config('tenancy.enabled')) {
            $context = app(\App\Support\Tenancy\TenantContext::class);
            // The approver's roles in this branch, which may differ from their roles elsewhere.
            $approverRoles = DB::table('branch_user_role as bur')
                ->join('roles as r', 'r.id', '=', 'bur.role_id')
                ->join('branch_user as bu', function ($join) {
                    $join->on('bu.branch_id', '=', 'bur.branch_id')->on('bu.user_id', '=', 'bur.user_id');
                })
                ->join('clinic_user as cu', 'cu.user_id', '=', 'bur.user_id')
                ->where('bur.user_id', $approver->id)
                ->where('bur.branch_id', $context->branchId())
                ->where('cu.clinic_id', $context->clinicId())
                ->where('bu.status', 'active')->where('cu.status', 'active')
                ->pluck('r.name');
            if (!\App\Support\Access\RoleMap::grants($approverRoles, 'approve.discounts')) {
                RateLimiter::hit($throttleKey, decay: 600);
                $this->approvalError = 'The approver is not authorized in this clinic branch.';
                $this->approvalPassword = '';
                return;
            }
        }

        // Never your own discount (the Owner excepted): another Manager or the Owner signs it.
        if ((int) $approver->id === (int) Auth::id() && !collect($approverRoles)->contains(\App\Support\Access\RoleMap::OWNER)) {
            $this->approvalError    = \App\Support\Access\MakerChecker::MESSAGE;
            $this->approvalPassword = '';
            return;
        }

        RateLimiter::clear($throttleKey);

        $this->recordApprovedDiscount($approver);
        $this->showApprovalModal    = false;
        $this->approvalEmail        = '';
        $this->approvalPassword     = '';

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => 'Discount of ' . currency() . ' ' . number_format($this->discountAmount, 2) . ' approved by ' . $approver->name . '.',
        ]);
    }

    private function recordApprovedDiscount(\App\Models\User $approver): void
    {
        $snapshot = $this->discountApprovalCartSnapshot();
        $request = $this->pendingDiscountApprovalId
            ? DiscountApprovalRequest::where('cashier_id', Auth::id())
                ->where('status', DiscountApprovalRequest::STATUS_PENDING)
                ->find($this->pendingDiscountApprovalId)
            : null;

        if (!$request || !$this->currentCartMatchesDiscountRequest($request)) {
            $request = DiscountApprovalRequest::create([
                'cashier_id' => Auth::id(), 'patient_id' => $this->patientId,
                'discount_type' => $this->discountType, 'discount_value' => $this->discountValue,
                'discount_amount' => $this->discountAmount, 'gross_amount' => $this->totalAmount,
                'final_amount' => $this->finalAmount, 'cart_snapshot' => $snapshot,
                'status' => DiscountApprovalRequest::STATUS_PENDING,
            ]);
        }

        $request->update([
            'status' => DiscountApprovalRequest::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);
        $this->discountApproved = true;
        $this->discountApprovedBy = $approver->name;
        $this->discountApprovedById = $approver->id;
        $this->pendingDiscountApprovalId = $request->id;
        $this->pendingDiscountApprovalStatus = $request->status;
    }

    /** The seller's own discount limit (percent of the frames and lenses) at this till. */
    public function ownDiscountLimit(): int
    {
        return \App\Support\Access\DiscountLimits::forUser(Auth::user(), \App\Support\Access\DiscountLimits::CLINICAL);
    }

    public function discountIsWithinOwnLimit(): bool
    {
        return $this->discountWithinOwnLimit();
    }

    private function discountWithinOwnLimit(): bool
    {
        return \App\Support\Access\DiscountLimits::allows(Auth::user(), \App\Support\Access\DiscountLimits::CLINICAL,
            (float) $this->discountAmount, $this->getDiscountEligibleSubtotal());
    }

    public function cancelApproval()
    {
        $this->showApprovalModal = false;
        $this->approvalEmail     = '';
        $this->approvalPassword  = '';
        $this->approvalError     = '';
    }

    private function updateChange()
    {
        $totalPaid    = $this->getTotalPaid();
        $this->change = max(0, $totalPaid - (float) ($this->amountDue ?? 0));
    }

    private function discountApprovalCartSnapshot(): array
    {
        $products = $this->fetchCartProducts();

        return collect($this->cart)->map(function ($cartItem, $cartKey) use ($products) {
            $productId = $this->getCartItemProductId($cartKey, $cartItem);
            $product = $products[$productId] ?? null;
            $quantity = is_array($cartItem) ? ($cartItem['quantity'] ?? 1) : $cartItem;
            // What the cashier added to the price (Raise price), and what each item is charged with it.
            $increase = $product ? $this->lineIncrease($cartItem, $product) : 0.0;
            $charged = (float) ($this->lineSplits[$cartKey]['unit_price'] ?? (($product->selling_price ?? 0) + $increase));

            return [
                'product_id' => $productId,
                'name' => $product->name ?? 'Unknown product',
                'quantity' => (int) $quantity,
                'price' => (float) ($product->selling_price ?? 0),
                'price_increase' => $increase,
                'price_increase_reason' => $increase > 0 && is_array($cartItem) ? ($cartItem['price_increase_reason'] ?? null) : null,
                'charged_price' => round($charged, 2),
                'subtotal' => round((float) $quantity * $charged, 2),
                'frequency' => is_array($cartItem) ? ($cartItem['frequency'] ?? null) : null,
                'duration_value' => is_array($cartItem) ? ($cartItem['duration_value'] ?? null) : null,
                'duration_unit' => is_array($cartItem) ? ($cartItem['duration_unit'] ?? null) : null,
                'eye' => is_array($cartItem) ? ($cartItem['eye'] ?? null) : null,
                'cart_id' => is_array($cartItem) ? ($cartItem['cart_id'] ?? null) : null,
            ];
        })->values()->toArray();
    }

    private function findActiveDiscountRequestForSnapshot(array $snapshot): ?DiscountApprovalRequest
    {
        $productIds = collect($snapshot)
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return null;
        }

        return DiscountApprovalRequest::whereIn('status', [
                DiscountApprovalRequest::STATUS_PENDING,
                DiscountApprovalRequest::STATUS_APPROVED,
            ])
            ->when($this->patientId, fn ($query) => $query->where('patient_id', $this->patientId))
            ->when(!$this->patientId, fn ($query) => $query->where('cashier_id', Auth::id())->whereNull('patient_id'))
            ->latest()
            ->get()
            ->first(function ($request) use ($productIds) {
                if (!$this->discountRequestCartIsStillOpen($request)) {
                    $this->dropStaleDiscountRequest($request);
                    return false;
                }

                $requestProductIds = collect($request->cart_snapshot ?? [])
                    ->pluck('product_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id);

                return $requestProductIds->intersect($productIds)->isNotEmpty();
            });
    }

    private function discountRequestCartIds(DiscountApprovalRequest $request)
    {
        return collect($request->cart_snapshot ?? [])
            ->pluck('cart_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    private function discountRequestProductIds(DiscountApprovalRequest $request)
    {
        return collect($request->cart_snapshot ?? [])
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    private function discountRequestCartIsStillOpen(DiscountApprovalRequest $request): bool
    {
        $cartIds = $this->discountRequestCartIds($request);

        if ($cartIds->isNotEmpty()) {
            $query = Cart::whereIn('id', $cartIds)
                ->where('purchased', false)
                ->where('status', 'pending');

            if ($request->patient_id) {
                $query->where('patient_id', $request->patient_id);
            }

            return (int) $query->count() === $cartIds->count();
        }

        $productIds = $this->discountRequestProductIds($request);

        if ($productIds->isEmpty()) {
            return false;
        }

        // No saved cart lines: the items live only on the till (a walk-in, or a registered patient
        // billed at the till without a doctor's lines). The request is good for a working day.
        if ($request->isTillOnlyStillOpen()) {
            return true;
        }
        if (!$request->patient_id) {
            return false;
        }

        $openProductIds = Cart::where('patient_id', $request->patient_id)
            ->where('purchased', false)
            ->where('status', 'pending')
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->unique();

        return $productIds->diff($openProductIds)->isEmpty();
    }

    private function snapshotQuantities(array $snapshot): array
    {
        return collect($snapshot)
            ->filter(fn ($item) => !empty($item['product_id']))
            ->groupBy(fn ($item) => (int) $item['product_id'])
            ->map(fn ($items) => (int) $items->sum(fn ($item) => (int) ($item['quantity'] ?? 1)))
            ->sortKeys()
            ->toArray();
    }

    private function currentCartQuantities(): array
    {
        return collect($this->cart)
            ->map(function ($cartItem, $cartKey) {
                return [
                    'product_id' => $this->getCartItemProductId($cartKey, $cartItem),
                    'quantity' => is_array($cartItem) ? (int) ($cartItem['quantity'] ?? 1) : (int) $cartItem,
                ];
            })
            ->filter(fn ($item) => !empty($item['product_id']))
            ->groupBy('product_id')
            ->map(fn ($items) => (int) $items->sum('quantity'))
            ->sortKeys()
            ->toArray();
    }

    private function currentCartMatchesDiscountRequest(DiscountApprovalRequest $request): bool
    {
        $requestCartIds = $this->discountRequestCartIds($request);

        if ($requestCartIds->isNotEmpty()) {
            $currentCartIds = collect($this->cart)
                ->pluck('cart_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values();

            if ($currentCartIds->toArray() !== $requestCartIds->sort()->values()->toArray()) {
                return false;
            }
        }

        return $this->currentCartQuantities() === $this->snapshotQuantities($request->cart_snapshot ?? [])
            && $this->currentCartIncreases() === $this->snapshotIncreases($request->cart_snapshot ?? []);
    }

    /** product id => GHS added per item (Raise price), only lines that have one. */
    private function currentCartIncreases(): array
    {
        $products = $this->fetchCartProducts();

        return collect($this->cart)
            ->map(function ($cartItem, $cartKey) use ($products) {
                $productId = (int) $this->getCartItemProductId($cartKey, $cartItem);
                $product = $products[$productId] ?? null;

                return ['product_id' => $productId, 'increase' => $product ? $this->lineIncrease($cartItem, $product) : 0.0];
            })
            ->filter(fn ($line) => $line['product_id'] && $line['increase'] > 0)
            ->mapWithKeys(fn ($line) => [$line['product_id'] => number_format($line['increase'], 2, '.', '')])
            ->sortKeys()
            ->toArray();
    }

    /** The same, as the approval request recorded it (requests from before raises were recorded have none). */
    private function snapshotIncreases(array $snapshot): array
    {
        return collect($snapshot)
            ->filter(fn ($item) => !empty($item['product_id']) && (float) ($item['price_increase'] ?? 0) > 0)
            ->mapWithKeys(fn ($item) => [(int) $item['product_id'] => number_format((float) $item['price_increase'], 2, '.', '')])
            ->sortKeys()
            ->toArray();
    }

    /**
     * Puts back the raises an approval request recorded on lines that have none yet: the cart reloaded
     * from the patient's saved lines does not carry them. Only where this person may still raise that price.
     */
    private function restoreSnapshotPriceIncreases(array $snapshot): void
    {
        $raised = collect($snapshot)->filter(fn ($item) => !empty($item['product_id']) && (float) ($item['price_increase'] ?? 0) > 0);
        if ($raised->isEmpty()) {
            return;
        }

        $this->cachedCartProducts = null;
        $products = $this->fetchCartProducts();
        foreach ($this->cart as $cartKey => $cartItem) {
            if (!is_array($cartItem) || (float) ($cartItem['price_increase'] ?? 0) > 0) {
                continue;
            }
            $productId = (int) $this->getCartItemProductId($cartKey, $cartItem);
            $cartId = (int) ($cartItem['cart_id'] ?? 0);
            $item = $raised->first(fn ($i) => $cartId && (int) ($i['cart_id'] ?? 0) === $cartId)
                ?? $raised->first(fn ($i) => (int) $i['product_id'] === $productId && empty($i['cart_id']));
            if (!$item || !$this->canRaisePriceOf($products[$productId] ?? null)) {
                continue;
            }
            $this->cart[$cartKey]['price_increase'] = round((float) $item['price_increase'], 2);
            $this->cart[$cartKey]['price_increase_reason'] = $item['price_increase_reason'] ?? null;
        }

        $this->calculateTotal();
    }

    /** The request still describes what is on the till: same cart, raises and discount, and it is this cashier's. */
    private function discountRequestFitsTill(DiscountApprovalRequest $request): bool
    {
        return (int) $request->cashier_id === (int) Auth::id()
            && $request->discount_type === $this->discountType
            && abs((float) $request->discount_value - (float) $this->discountValue) <= 0.009
            && abs((float) $request->discount_amount - (float) $this->discountAmount) <= 0.009
            && $this->currentCartMatchesDiscountRequest($request);
    }

    /**
     * A request whose cart is gone (sold, removed, or a walk-in older than a working day). A pending one
     * is deleted as before; an approved one stays on record, unused, and simply no longer applies.
     */
    private function dropStaleDiscountRequest(DiscountApprovalRequest $request): void
    {
        if ($request->status === DiscountApprovalRequest::STATUS_PENDING) {
            $request->delete();
        }
    }

    private function currentCartIds()
    {
        return collect($this->cart)
            ->pluck('cart_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();
    }

    private function findPendingDiscountRequestForCurrentCart(): ?DiscountApprovalRequest
    {
        if (empty($this->cart)) {
            return null;
        }

        $currentCartIds = $this->currentCartIds();
        $currentProductIds = collect($this->getCartProductIds())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($currentProductIds->isEmpty()) {
            return null;
        }

        return DiscountApprovalRequest::where('status', DiscountApprovalRequest::STATUS_PENDING)
            ->when($this->patientId, fn ($query) => $query->where('patient_id', $this->patientId))
            ->when(!$this->patientId, fn ($query) => $query->where('cashier_id', Auth::id())->whereNull('patient_id'))
            ->latest()
            ->get()
            ->first(function ($request) use ($currentCartIds, $currentProductIds) {
                if (!$this->discountRequestCartIsStillOpen($request)) {
                    $request->delete();
                    return false;
                }

                $requestCartIds = $this->discountRequestCartIds($request);

                if ($requestCartIds->isNotEmpty() && $currentCartIds->isNotEmpty()) {
                    return $requestCartIds->intersect($currentCartIds)->isNotEmpty();
                }

                $requestProductIds = $this->discountRequestProductIds($request);

                return $requestProductIds->intersect($currentProductIds)->isNotEmpty()
                    && $this->currentCartQuantities() === $this->snapshotQuantities($request->cart_snapshot ?? []);
            });
    }

    private function deletePendingDiscountRequestsForCurrentCart(): void
    {
        while ($request = $this->findPendingDiscountRequestForCurrentCart()) {
            $request->delete();
        }
    }

    /* ===================== CART PERSISTENCE ===================== */

    private function persistCart($cartKey)
    {
        // Cart rows hang off a doctor's consultation; a till sale with no prescription stays on the
        // till until checkout (a cart row needs a consultation to belong to).
        if (!$this->patientId || !$this->prescriptionConsultationId) return;

        $cartData = $this->cart[$cartKey] ?? null;
        $productId = $this->getCartItemProductId($cartKey, $cartData);
        $product = Product::with('category')->find($productId);
        if (!$product) return;

        $quantity  = is_array($cartData) ? $cartData['quantity'] : $cartData;
        $frequency = is_array($cartData) ? ($cartData['frequency'] ?? null) : null;
        $durationValue = is_array($cartData) ? ($cartData['duration_value'] ?? null) : null;
        $durationUnit = is_array($cartData) ? ($cartData['duration_unit'] ?? null) : null;
        $eye       = is_array($cartData) ? ($cartData['eye'] ?? null) : null;
        $cartId    = is_array($cartData) ? ($cartData['cart_id'] ?? null) : null;

        if (!$product->isDrugCategory()) {
            $frequency = null;
            $durationValue = null;
            $durationUnit = null;
            $eye = null;
        }

        if ($cartId) {
            Cart::where('id', $cartId)
                ->where('patient_id', $this->patientId)
                ->where('purchased', false)
                ->update([
                    'quantity'     => $quantity,
                    'price'        => $product->selling_price,
                    'total'        => $product->selling_price * $quantity,
                    'frequency'    => $frequency,
                    'duration_value' => $durationValue,
                    'duration_unit' => $durationUnit,
                    'eye'          => $eye,
                    'status'       => 'pending',
                    'is_dispensed' => false,
                ]);

            return;
        }

        $row = Cart::updateOrCreate(
            [
                'patient_id'   => $this->patientId,
                'dispensed_by' => Auth::id(),
                'product_id'   => $productId,
                'purchased'    => false,
            ],
            [
                'consultation_id' => $this->prescriptionConsultationId,
                'quantity'        => $quantity,
                'price'           => $product->selling_price,
                'total'           => $product->selling_price * $quantity,
                'frequency'       => $frequency,
                'duration_value'  => $durationValue,
                'duration_unit'   => $durationUnit,
                'eye'             => $eye,
                'status'          => 'pending',
                'is_dispensed'    => false,
            ]
        );

        // Remember the row on the till's line, so checkout marks exactly this row as sold
        // (items reception adds, e.g. a frame, would otherwise stay pending on the prescription).
        if (is_array($this->cart[$cartKey] ?? null)) {
            $this->cart[$cartKey]['cart_id'] = $row->id;
        }
    }

    private function loadPatientCart($consultationId = null, array $cartIds = [])
    {
        $this->changingDeskLens = null;
        $this->visitReceiptUrl    = null;
        $this->visitReceiptNumber = null;
        if (!$this->patientId) return;

        $this->payments         = [];
        $this->newPaymentMethod = PaymentMethods::first(PaymentMethods::CLINIC);
        $this->newPaymentAmount = '';
        $this->discountValue    = 0;
        $this->resetDiscountApproval();

        // Fetch ANY pending items for this patient, regardless of who added them
        $items = Cart::with('product.category')
            ->where('patient_id', $this->patientId)
            ->where('purchased', false)
            ->when(!empty($cartIds), fn ($query) => $query->whereIn('id', $cartIds))
            ->when($consultationId, fn ($query) => $query->where('consultation_id', $consultationId))
            ->get();

        // A bill closed with "Didn't buy" that is opened again: the patient came back, so it is waiting again.
        $reopened = $items->where('status', Cart::STATUS_NOT_BOUGHT)->pluck('id')->all();
        if ($reopened !== []) {
            Cart::whereIn('id', $reopened)->update(['status' => 'pending', 'not_bought_at' => null, 'not_bought_by' => null, 'not_bought_reason' => null]);
            $items->each(function ($item) use ($reopened) {
                if (in_array($item->id, $reopened, true)) {
                    $item->status = 'pending';
                }
            });
        }

        $this->cart = [];
        if ($items->isNotEmpty()) {
            foreach ($items as $item) {
                // A doctor's line left at quantity 0 is not loaded: it would be sold as 0 and print on the receipt.
                if ($item->product && (int) $item->quantity > 0 && $item->product->canSupply((int) $item->quantity)) {
                    // A doctor's line is locked here; one the desk added (even on the visit) can be taken off.
                    $fromPrescription = !empty($item->consultation_id) && $item->consultation_id != 0
                        && PrescriptionLines::addedByPrescriber($item->dispensed_by)
                        // With the front desk choosing lenses, a lens line is the desk's to swap (even one added by an owner who also prescribes).
                        && !(\App\Support\Clinical\PrescribingRules::deskPricesLenses() && \App\Support\Clinical\PrescribingRules::isLens($item->product));
                    $categoryName     = strtolower($item->product->category->name ?? '');
                    $this->cart['cart_' . $item->id] = [
                        'product_id'       => $item->product_id,
                        'quantity'         => $item->quantity,
                        'frequency'        => $item->product->isDrugCategory() ? $item->frequency : null,
                        'duration_value'   => $item->product->isDrugCategory() ? $item->duration_value : null,
                        'duration_unit'    => $item->product->isDrugCategory() ? $item->duration_unit : null,
                        'eye'              => $item->product->isDrugCategory() ? $this->normalizeEye($item->eye) : null,
                        'instructions'     => $item->product->isDrugCategory() ? $item->instructions : null,
                        'taper'            => $item->product->isDrugCategory() && $item->taper,
                        'dosage_form'      => $item->product->isDrugCategory() ? $item->dosage_form : null,
                        'dose'             => $item->product->isDrugCategory() ? $item->dose : null,
                        'meal_timing'      => $item->product->isDrugCategory() ? $item->meal_timing : null,
                        'cart_id'          => $item->id,
                        'from_prescription' => $fromPrescription,
                        'is_frame'         => str_contains($categoryName, 'frame'),
                        // The lens the desk picked for the doctor's prescription: one pair, changed with "Change lens".
                        'desk_lens'        => !empty($item->consultation_id)
                            && \App\Support\Clinical\PrescribingRules::deskPricesLenses()
                            && \App\Support\Clinical\PrescribingRules::isLens($item->product),
                    ];
                }
            }
            $this->dispatch('notify', ...[
                'type'    => 'success',
                'message' => count($this->cart) . ' prescribed items loaded.'
            ]);
        }

        $this->hasPrescriptionCart = collect($this->cart)
            ->contains(fn ($item) => is_array($item) && ($item['from_prescription'] ?? false));

        // Store the consultation_id from any prescription item so cashier-added frames use it
        $prescriptionItem = $items->first(fn ($i) => !empty($i->consultation_id) && $i->consultation_id != 0);
        $this->prescriptionConsultationId = $prescriptionItem ? $prescriptionItem->consultation_id : null;
        // Glasses whose lens the desk chooses (Settings → Prescribing): the bill belongs to that visit even before any line is on it.
        if (!$this->prescriptionConsultationId && $this->patientId && $this->purchaseMode !== 'direct') {
            $this->prescriptionConsultationId = app(DeskLensRequests::class)
                ->forPatient((int) $this->patientId, $consultationId ? (int) $consultationId : null)?->consultation_id;
        }
        $this->visitClearanceUuid = $this->prescriptionConsultationId
            ? \App\Models\CashierPatientClearance::whereHas('consultation', fn ($query) => $query->whereKey($this->prescriptionConsultationId))->value('uuid')
            : null;

        $this->calculateTotal();
    }

    private function normalizeEye(?string $eye): ?string
    {
        if (!$eye) return null;
        return match(strtolower(trim($eye))) {
            'both eyes', 'ou', 'both'       => 'OU',
            'od (right eye)', 'od', 'right'  => 'OD',
            'os (left eye)',  'os', 'left'   => 'OS',
            default                          => null,
        };
    }

    private function loadCartFromDiscountSnapshot(array $snapshot): void
    {
        $this->cart = [];

        foreach ($snapshot as $item) {
            $productId = $item['product_id'] ?? null;

            if (!$productId) {
                continue;
            }

            $product = Product::with('category')->find($productId);

            if (!$product || !$product->canSupply()) {
                continue;
            }

            $quantity = max(1, min((int) ($item['quantity'] ?? 1), $product->maxSupply()));

            $this->cart[$productId] = [
                'product_id' => (int) $productId,
                'quantity' => $quantity,
                'frequency' => $product->isDrugCategory() ? ($item['frequency'] ?? null) : null,
                'duration_value' => $product->isDrugCategory() ? ($item['duration_value'] ?? null) : null,
                'duration_unit' => $product->isDrugCategory() ? ($item['duration_unit'] ?? null) : null,
                'eye' => $product->isDrugCategory() ? ($item['eye'] ?? null) : null,
                'cart_id' => null,
            ];

            $this->persistCart($productId);
        }

        $this->calculateTotal();
    }

    /* ===================== CHECKOUT ===================== */

    public function initiateCheckout()
    {
        if (empty($this->cart)) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Please add items to cart before checkout.',
            ]);
            return;
        }

        if ($this->purchaseMode === 'direct') {
            $this->validate([
                'directCustomerName' => 'nullable|string|max:150',
            ]);
            $this->directCustomerName = trim($this->directCustomerName);
        }

        if ($this->isPartPayment && !$this->patientId) {
            $this->isPartPayment = false;
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'Part payment is not available for Walk-ins or Direct Purchases. Select a registered patient first.',
            ]);
            return;
        }

        if ($this->isPartPayment && !$this->partPaymentAllowed) {
            $this->isPartPayment = false;
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'None of these items can be part-paid. The owner sets this per category under Categories.',
            ]);
            return;
        }

        if ($this->isPartPayment && $this->getTotalPaid() + 0.005 < (float) $this->minimumDueNow) {
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'At least ' . currency() . ' ' . number_format((float) $this->minimumDueNow, 2) . ' must be paid now. Items whose category does not allow part payment are paid in full; the rest need their minimum deposit.',
            ]);
            return;
        }

        if ($this->discountAmount > 0 && !$this->discountApproved) {
            $this->confirmSellWithoutPendingDiscount();
            return;
        }

        if (!$this->discountApproved && $pendingRequest = $this->findPendingDiscountRequestForCurrentCart()) {
            $this->confirmSellWithoutPendingDiscount($pendingRequest);
            return;
        }

        if (!$this->insuranceChoicesAreValid()) {
            return;
        }

        $amountPaid  = $this->getTotalPaid();
        $finalAmount = (float) ($this->amountDue ?? 0);

        if ($amountPaid <= 0 && $finalAmount > 0) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Please add at least one payment before checkout.',
            ]);
            return;
        }

        if (!$this->isPartPayment && $amountPaid < $finalAmount) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Total paid (' . currency() . ' ' . number_format($amountPaid, 2) . ') is less than total due (' . currency() . ' ' . number_format($finalAmount, 2) . ').',
            ]);
            return;
        }

        if ($this->isPartPayment && $amountPaid >= $finalAmount) {
            // Payments cover full amount — treat as full payment
            $this->isPartPayment = false;
        }

        $balance = max(0, $finalAmount - $amountPaid);

        $this->dispatch('show-checkout-confirmation', ...[
            'totalAmount'    => number_format($finalAmount, 2),
            'billTotal'      => number_format((float) $this->finalAmount, 2),
            'insurerName'    => $this->insurerAmount > 0 ? $this->insurerName : null,
            'insurerAmount'  => number_format((float) $this->insurerAmount, 2),
            'amountPaid'     => number_format($amountPaid, 2),
            'change'         => number_format($this->change, 2),
            'balance'        => number_format($balance, 2),
            'isPartPayment'  => $this->isPartPayment,
            'itemCount'      => count($this->cart),
            'discountAmount' => $this->discountAmount > 0 ? number_format($this->discountAmount, 2) : null,
        ]);
    }

    public function dismissReceipt()
    {
        $this->receiptData = null;
        $this->showReceipt = false;
    }

    public function checkout()
    {
        // Guard: prevent double-firing from Livewire listener + Alpine
        if ($this->checkoutProcessing) {
            Log::info('=== CHECKOUT already processing — duplicate call ignored ===');
            return;
        }
        $this->checkoutProcessing = true;
        $this->ensureCheckoutIdempotencyKey();

        Log::info('=== CHECKOUT METHOD CALLED ===');

        // Treat Livewire properties as untrusted input on every checkout.
        $this->calculateTotal();
        if (!$this->checkoutReferencesAreValid()) {
            $this->checkoutProcessing = false;
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'The selected patient or prescription cart is no longer valid. Reload the cart.',
            ]);
            return;
        }

        if (empty($this->cart)) {
            $this->checkoutProcessing = false;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Cart is empty']);
            return;
        }

        // A service the patient already paid at registration: the desk answers first (charge again or take it off).
        if ($repeats = $this->repeatServices()) {
            $this->checkoutProcessing = false;
            $names = Product::whereIn('id', collect($repeats)->keys()->map(fn ($key) => $this->getCartItemProductId($key, $this->cart[$key]))->all())->pluck('name')->implode(', ');
            $this->dispatch('notify', ...['type' => 'warning', 'message' => "{$names}: already paid at registration today. On the bill, choose Charge again or take it off."]);
            return;
        }

        if ($this->isPartPayment && !$this->patientId) {
            $this->checkoutProcessing = false;
            $this->isPartPayment = false;
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'Part payment requires a registered patient.',
            ]);
            return;
        }

        if ($this->isPartPayment && !$this->partPaymentAllowed) {
            $this->checkoutProcessing = false;
            $this->isPartPayment = false;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'None of these items can be part-paid.']);
            return;
        }
        if ($this->isPartPayment && (float) ($this->amountPaid ?? 0) + 0.005 < (float) $this->minimumDueNow) {
            $this->checkoutProcessing = false;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'At least ' . currency() . ' ' . number_format((float) $this->minimumDueNow, 2) . ' must be paid now.']);
            return;
        }

        if ($this->discountAmount > 0 && !$this->discountApproved) {
            $this->checkoutProcessing = false;
            $this->confirmSellWithoutPendingDiscount();
            return;
        }

        if (!$this->discountApproved && $pendingRequest = $this->findPendingDiscountRequestForCurrentCart()) {
            $this->checkoutProcessing = false;
            $this->confirmSellWithoutPendingDiscount($pendingRequest);
            return;
        }

        if ($this->discountAmount > 0 && $this->discountApproved) {
            $approvedRequest = DiscountApprovalRequest::where('id', $this->pendingDiscountApprovalId)
                ->where('cashier_id', Auth::id())
                ->where('status', DiscountApprovalRequest::STATUS_APPROVED)
                ->first();

            if (
                !$approvedRequest ||
                (int) $approvedRequest->approved_by !== (int) $this->discountApprovedById ||
                $approvedRequest->discount_type !== $this->discountType ||
                abs((float) $approvedRequest->discount_value - (float) $this->discountValue) > 0.009 ||
                abs((float) $approvedRequest->discount_amount - (float) $this->discountAmount) > 0.009 ||
                !$this->discountRequestCartIsStillOpen($approvedRequest) ||
                !$this->currentCartMatchesDiscountRequest($approvedRequest)
            ) {
                $this->checkoutProcessing = false;
                $this->resetDiscountApproval();

                $this->dispatch('notify', ...[
                    'type' => 'error',
                    'message' => 'Discount approval is no longer valid for this cart. Request approval again or remove the discount.',
                ]);
                return;
            }
        }

        if (!$this->insuranceChoicesAreValid()) {
            $this->checkoutProcessing = false;
            return;
        }

        foreach ($this->payments as $payment) {
            if (!PaymentMethods::isActive(PaymentMethods::CLINIC, $payment['method'] ?? null)) {
                $this->checkoutProcessing = false;
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'A payment uses a method this clinic no longer takes. Remove it and add it again.']);
                return;
            }
        }

        $amountPaid    = (float) ($this->amountPaid ?? 0);
        $isPartPayment = $this->isPartPayment;
        $finalAmount   = (float) ($this->finalAmount ?? 0); // the bill
        $amountDue     = (float) ($this->amountDue ?? 0);   // the patient's part of it
        $insurerAmount = (float) ($this->insurerAmount ?? 0);
        $insurer       = $insurerAmount > 0 ? $this->cartInsurer() : null;

        if (!$isPartPayment && $amountPaid < $amountDue) {
            $this->checkoutProcessing = false;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Insufficient payment']);
            return;
        }

        DB::beginTransaction();

        try {
            // Lock stock rows for the lifetime of this transaction. Concurrent
            // checkouts containing the same products must wait until this sale
            // commits or rolls back, then validate against the latest quantity.
            $products = Product::with('category')
                ->whereIn('id', $this->getCartProductIds())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Identical retries wait on the same stock rows. After the original
            // transaction commits, return its receipt instead of creating
            // another sale or decrementing inventory again.
            $existingSale = $this->findExistingIdempotentSale();

            if ($existingSale) {
                DB::commit();
                $this->checkoutProcessing = false;
                $this->rotateCheckoutIdempotencyKey();

                return redirect()->route('cashier.receipt.show', $existingSale->id);
            }

            $requiredQuantities = [];

            foreach ($this->cart as $cartKey => $cartItem) {
                $productId = $this->getCartItemProductId($cartKey, $cartItem);
                $qty = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;

                if (!$productId) {
                    throw new \Exception('Invalid cart item detected');
                }

                $requiredQuantities[$productId] = ($requiredQuantities[$productId] ?? 0) + $qty;
            }

            // Stock validation
            foreach ($requiredQuantities as $productId => $requiredQuantity) {
                if (!isset($products[$productId]) || !$products[$productId]->canSupply((int) $requiredQuantity)) {
                    $productName = isset($products[$productId]) ? $products[$productId]->name : 'Unknown';
                    throw new \Exception('Insufficient stock for ' . $productName);
                }
            }

            $availableOpenVisitSale = $this->findOpenVisitSale(true);
            $openVisitSale = $this->addToOpenVisitBill ? $availableOpenVisitSale : null;

            // The visit bill can't take these insured items (its claim was already
            // submitted, or it is billed to another insurer): put them on a bill of
            // their own with its own claim, and leave the visit bill as it is.
            $separateInsuredBill = false;
            if ($openVisitSale && $insurer) {
                $otherInsurer = $openVisitSale->insurer_id && (int) $openVisitSale->insurer_id !== (int) $insurer->id;
                if ($otherInsurer || $this->insuranceBilling()->claimIsLocked($openVisitSale)) {
                    $openVisitSale = null;
                    $separateInsuredBill = true;
                }
            }

            if ($availableOpenVisitSale && !$this->addToOpenVisitBill && !$separateInsuredBill) {
                $oldBill = $availableOpenVisitSale->only(['bill_status', 'bill_version', 'finalized_at']);
                $availableOpenVisitSale->update([
                    'bill_status'  => 'finalized',
                    'finalized_at' => now(),
                    'finalized_by' => Auth::id(),
                    'bill_version' => $availableOpenVisitSale->bill_version + 1,
                ]);
                AuditTrail::record('visit_bill.finalized_separately', "Visit bill {$availableOpenVisitSale->transaction_id} finalized before a separate sale", $availableOpenVisitSale, $oldBill, $availableOpenVisitSale->only(['bill_status', 'bill_version', 'finalized_at', 'finalized_by']), $this->patientId, true);
            }

            // Generate transaction ID using UUID for guaranteed uniqueness
            $transactionId = $openVisitSale?->transaction_id
                ?? now()->format('dmY') . '-' . strtoupper(Str::random(8));

            // Calculate profit
            $total_profit = 0;
            $lineTotals = [];
            foreach ($this->cart as $cartKey => $cartItem) {
                $productId = $this->getCartItemProductId($cartKey, $cartItem);

                if (isset($products[$productId])) {
                    $qty           = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
                    $unitPrice     = $this->lineUnitPrice($cartKey, $products[$productId]);
                    $total_profit += ($unitPrice - $products[$productId]->cost_price) * $qty;
                    $lineTotals[$cartKey] = round($qty * $unitPrice, 2);
                }
            }
            $lineInsurer = $this->allocateInsurerToLines($lineTotals);

            // For full payments cap amount_paid at the patient's part (excess is change, not revenue)
            $recordedAmountPaid = $isPartPayment ? $amountPaid : min($amountPaid, $amountDue);

            if ($openVisitSale) {
                $oldBill = $openVisitSale->only(['total_amount', 'amount_paid', 'payment_status', 'bill_status', 'bill_version', 'discount_amount', 'profit']);
                $combinedTotal = (float) $openVisitSale->total_amount + $finalAmount;
                $combinedPaid = (float) $openVisitSale->amount_paid + $recordedAmountPaid;
                $combinedInsurer = round((float) $openVisitSale->insurer_amount + $insurerAmount, 2);
                $paymentStatus = $combinedPaid >= round($combinedTotal - $combinedInsurer, 2)
                    ? 'paid'
                    : ($combinedPaid > 0 ? 'partial' : 'unpaid');
                $combinedDiscount = (float) $openVisitSale->discount_amount + $this->discountAmount;

                $openVisitSale->update([
                    'consultation_id'      => $openVisitSale->consultation_id ?: $this->prescriptionConsultationId,
                    'total_amount'         => $combinedTotal,
                    'amount_paid'          => $combinedPaid,
                    'insurer_id'           => $openVisitSale->insurer_id ?: $insurer?->id,
                    'insurer_amount'       => $combinedInsurer,
                    'payment_status'       => $paymentStatus,
                    'bill_status'          => $isPartPayment ? 'open' : 'finalized',
                    'finalized_at'         => $isPartPayment ? null : now(),
                    'finalized_by'         => $isPartPayment ? null : Auth::id(),
                    'bill_version'         => $openVisitSale->bill_version + 1,
                    'profit'               => (float) $openVisitSale->profit + ($isPartPayment ? 0 : max(0, $total_profit - $this->discountAmount)),
                    'idempotency_key'      => $this->checkoutIdempotencyKey,
                    'discount_type'        => $combinedDiscount > 0 ? 'fixed' : null,
                    'discount_value'       => $combinedDiscount > 0 ? $combinedDiscount : null,
                    'discount_amount'      => $combinedDiscount,
                    'discount_approved_by'=> $this->discountAmount > 0 ? $this->discountApprovedById : $openVisitSale->discount_approved_by,
                ]);
                $sale = $openVisitSale->fresh();
            } else {
                $paymentStatus = $isPartPayment ? 'partial' : 'paid';

                $sale = Sales::create([
                'business_line'  => 'clinic',
                'user_id'         => Auth::id(),
                'patient_id'      => $this->patientId,
                'customer_name'   => $this->purchaseMode === 'direct' && !$this->patientId
                    ? ($this->directCustomerName !== '' ? $this->directCustomerName : null)
                    : null,
                'consultation_id' => $this->prescriptionConsultationId,
                'insurer_id'      => $insurer?->id,
                'total_amount'    => $finalAmount,
                'amount_paid'     => $recordedAmountPaid,
                'insurer_amount'  => $insurerAmount,
                'payment_status'  => $paymentStatus,
                'bill_status'     => $isPartPayment ? 'open' : 'finalized',
                'finalized_at'    => $isPartPayment ? null : now(),
                'finalized_by'    => $isPartPayment ? null : Auth::id(),
                'expires_at'      => $isPartPayment ? now()->addDays(30) : null,
                'profit'          => $isPartPayment ? 0 : max(0, $total_profit - $this->discountAmount),
                'transaction_id'  => $transactionId,
                'idempotency_key' => $this->checkoutIdempotencyKey,
                'discount_type'        => $this->discountAmount > 0 ? $this->discountType      : null,
                'discount_value'       => $this->discountAmount > 0 ? $this->discountValue     : null,
                'discount_amount'      => $this->discountAmount,
                'discount_approved_by' => $this->discountAmount > 0 ? $this->discountApprovedById : null,
                ]);
            }

            if ($this->discountAmount > 0) {
                SaleAdjustment::create([
                    'sale_id' => $sale->id,
                    'type' => 'discount',
                    'amount' => $this->discountAmount,
                    'method' => $this->discountType,
                    'input_value' => $this->discountValue,
                    'approved_by' => $this->discountApprovedById,
                    'created_by' => Auth::id(),
                    'reason' => $openVisitSale ? 'Discount applied while appending to visit bill' : 'Checkout discount',
                ]);
            }

            // Log one PaymentTransaction per split-payment entry.
            // Cap each amount at the remaining balance so the total never exceeds
            // the sale amount — the excess the cashier entered is change returned
            // to the customer and must not be recorded as collected revenue.
            $remaining = $amountDue;
            foreach ($this->payments as $payment) {
                if ($remaining <= 0) break;
                $recordAmount = $isPartPayment
                    ? (float) $payment['amount']
                    : min((float) $payment['amount'], $remaining);
                \App\Models\PaymentTransaction::create([
                    'sale_id'        => $sale->id,
                    'amount'         => $recordAmount,
                    'payment_method' => $payment['method'],
                    'notes'          => $isPartPayment ? 'Initial deposit' : 'Paid at the till',
                    'collected_by'   => Auth::id(),
                ]);
                $remaining -= $recordAmount;
            }

            // Create sale items & decrement stock (stock reserved even for partial)
            foreach ($this->cart as $cartKey => $cartItem) {
                $productId = $this->getCartItemProductId($cartKey, $cartItem);
                $product   = $products[$productId];
                $qty       = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
                if ((int) $qty < 1) {
                    continue; // nothing sold on this line
                }
                $frequency = is_array($cartItem) ? ($cartItem['frequency'] ?? null) : null;
                $durationValue = is_array($cartItem) ? ($cartItem['duration_value'] ?? null) : null;
                $durationUnit = is_array($cartItem) ? ($cartItem['duration_unit'] ?? null) : null;
                $eye       = is_array($cartItem) ? ($cartItem['eye'] ?? null)       : null;
                $instructions = is_array($cartItem) ? \App\Support\Clinical\DrugInstructions::clean($cartItem['instructions'] ?? null) : null;
                $taper     = is_array($cartItem) && ($cartItem['taper'] ?? false);
                $course    = is_array($cartItem) ? array_intersect_key($cartItem, array_flip(['dosage_form', 'dose', 'meal_timing'])) : [];
                if (!$product->isDrugCategory()) {
                    $frequency = null;
                    $durationValue = null;
                    $durationUnit = null;
                    $eye = null;
                    $instructions = null;
                    $taper = false;
                    $course = [];
                }
                $cartId    = is_array($cartItem) ? ($cartItem['cart_id'] ?? null)  : null;

                SaleItem::create([
                    'sale_id'             => $sale->id,
                    'cart_id'             => $cartId,
                    'product_id'          => $productId,
                    'prescribed_quantity' => $isPartPayment ? $qty : 0,
                    'dispensed_quantity'  => $isPartPayment ? 0    : $qty,
                    'selling_price'       => $this->lineUnitPrice($cartKey, $product),
                    'subtotal'            => $lineTotals[$cartKey] ?? $qty * $this->lineUnitPrice($cartKey, $product),
                    'insurer_amount'      => $lineInsurer[$cartKey] ?? 0,
                    'list_price'          => $this->lineSplits[$cartKey]['list_price'] ?? (float) $product->selling_price,
                    'price_increase'      => $lineIncrease = (float) ($this->lineSplits[$cartKey]['increase'] ?? 0),
                    'price_increase_reason' => $lineIncrease > 0 && is_array($cartItem) ? ($cartItem['price_increase_reason'] ?? null) : null,
                    'price_raised_by'     => $lineIncrease > 0 ? Auth::id() : null,
                    'frequency'           => $frequency,
                    'duration_value'      => $durationValue,
                    'duration_unit'       => $durationUnit,
                    'eye'                 => $eye,
                    'instructions'        => $instructions,
                    'taper'               => $taper,
                    'dosage_form'         => $course['dosage_form'] ?? null,
                    'dose'                => $course['dose'] ?? null,
                    'meal_timing'         => $course['meal_timing'] ?? null,
                    'notes'               => $isPartPayment ? 'On Hold - Part Payment' : ($frequency ? 'Prescription Sale' : 'Direct POS Sale'),
                ]);

                // Keep a database-level guard in addition to the row lock so an
                // inventory write can never reduce quantity below zero.
                app(\App\Services\Inventory\BranchInventoryService::class)
                    ->decrease($product, (int) $qty);
            }

            // Mark the exact cart rows included in this checkout.
            // Prescription cart rows are created by doctors, so filtering by cashier user id
            // can leave them pending and allow stock to be deducted again on a later sale.
            if ($this->patientId) {
                $cartIds = collect($this->cart)
                    ->filter(fn ($cartItem) => is_array($cartItem) && !empty($cartItem['cart_id']))
                    ->pluck('cart_id')
                    ->unique()
                    ->values();

                $sold = [
                    'purchased'    => true,
                    'status'       => 'completed',
                    'is_dispensed' => !$isPartPayment,
                    'dispensed_at' => !$isPartPayment ? now() : null,
                    'dispensed_by' => Auth::id(),
                ];

                if ($cartIds->isNotEmpty()) {
                    Cart::whereIn('id', $cartIds)
                        ->where('patient_id', $this->patientId)
                        ->where('purchased', false)
                        ->update($sold);
                }

                // Rows this cashier saved for the products just sold (items reception added at the
                // till), in case a line lost its row id.
                Cart::where('patient_id', $this->patientId)
                    ->where('dispensed_by', Auth::id())
                    ->where('purchased', false)
                    ->whereIn('product_id', array_keys($requiredQuantities))
                    ->update($sold);
            }

            if ($this->discountAmount > 0 && $this->discountApprovedById) {
                if ($this->pendingDiscountApprovalId) {
                    DiscountApprovalRequest::where('id', $this->pendingDiscountApprovalId)
                        ->where('status', DiscountApprovalRequest::STATUS_APPROVED)
                        ->update(['status' => DiscountApprovalRequest::STATUS_USED]);
                }

                AuditTrail::record(
                    'discount.approved',
                    'Discount of ' . currency() . ' ' . number_format($this->discountAmount, 2) . ' approved by ' . $this->discountApprovedBy . ' for sale ' . $sale->transaction_id,
                    $sale,
                    [],
                    [
                        'discount_type'   => $this->discountType,
                        'discount_value'  => $this->discountValue,
                        'discount_amount' => $this->discountAmount,
                        'approved_by_id'  => $this->discountApprovedById,
                        'approved_by'     => $this->discountApprovedBy,
                    ],
                    $this->patientId
                );
            }

            AuditTrail::record(
                'payment.received',
                'Recorded ' . ($isPartPayment ? 'part payment' : 'full payment') . ' for sale ' . $sale->transaction_id,
                $sale,
                [],
                [
                    'total_amount' => $sale->total_amount,
                    'amount_paid' => $amountPaid,
                    'payment_status' => $paymentStatus,
                    'items' => count($this->cart),
                ],
                $this->patientId
            );

            if ($sale->insurer_id) {
                $this->insuranceBilling()->syncDraftClaim($sale);
            }

            if ($this->insuranceSplitChanged()) {
                $insurerLabel = $this->cartInsurer()?->name ?? 'Insurer';
                AuditTrail::record(
                    'insurance.split_adjusted',
                    ($this->billInsurer
                        ? 'Insurer share changed to ' . currency() . ' ' . number_format($insurerAmount, 2) . ' (rules: ' . currency() . ' ' . number_format((float) $this->computedInsurerAmount, 2) . ')'
                        : "{$insurerLabel} not billed")
                        . ' for sale ' . $sale->transaction_id . ': ' . trim((string) $this->insuranceReason),
                    $sale,
                    [],
                    ['bill_insurer' => (bool) $this->billInsurer, 'insurer_amount' => $insurerAmount, 'rules_amount' => (float) $this->computedInsurerAmount, 'reason' => trim((string) $this->insuranceReason)],
                    $this->patientId
                );
            }

            if ($openVisitSale) {
                AuditTrail::record(
                    'visit_bill.items_appended',
                    'Items and payments appended to visit bill ' . $sale->transaction_id,
                    $sale,
                    $oldBill,
                    array_merge($sale->only(['total_amount', 'amount_paid', 'payment_status', 'bill_status', 'bill_version', 'discount_amount', 'profit', 'finalized_by']), [
                        'appended_quantities' => $requiredQuantities,
                        'payment_count' => count($this->payments),
                    ]),
                    $this->patientId,
                    true
                );
            }

            if ($this->purchaseMode === 'direct' && !$this->patientId) {
                $directCustomer = $sale->customer_display_name;
                $cashierName = Auth::user()->name ?? 'Staff';

                AuditTrail::record(
                    'direct_purchase.completed',
                    'Direct purchase completed for ' . $directCustomer . ' by ' . $cashierName,
                    $sale,
                    [],
                    [
                        'purchase_type' => 'direct',
                        'customer_name' => $directCustomer,
                        'transaction_id' => $sale->transaction_id,
                        'total_amount' => $sale->total_amount,
                    ],
                    null,
                    true
                );
            }

            $visit = app(PatientVisits::class)->attach($sale);
            $visitMode = $visit && PatientVisits::enabled();

            DB::commit();

            // External delivery must happen only after the sale and stock changes
            // are durable. Delivery failures are logged and never reverse or
            // misreport an already committed checkout. With one receipt per visit,
            // the visit's SMS goes at closing time instead.
            if (!$visitMode) {
                $this->sendCommittedSaleReceipt($sale);
            }
            // The clinic's "Thank you for visiting" sign-off, if switched on (once per patient a day).
            try {
                app(\App\Services\Messaging\ThankYouSms::class)->afterSale($sale);
            } catch (\Throwable $e) {
                Log::warning('Thank-you SMS failed after checkout.', ['sale_id' => $sale->id, 'error' => $e->getMessage()]);
            }

            // Glasses paid for with frame and lens on the sale: the spectacle order is made now, not re-confirmed at Reception.
            app(\App\Services\Optical\InHouseSpectacleOrderService::class)->afterSale($sale);

            // Low-stock alerts — fire after commit so stock values are final in DB
            $lowStockThreshold = 5;
            foreach (array_keys($requiredQuantities) as $productId) {
                if (!isset($products[$productId]) || $products[$productId]->made_to_order) continue;
                $remaining = (int) Product::whereKey($productId)->value('quantity');
                if ($remaining >= 0 && $remaining <= $lowStockThreshold) {
                    $stockLabel = $remaining === 0 ? 'OUT OF STOCK' : $remaining . ' unit' . ($remaining === 1 ? '' : 's') . ' left';
                    \App\Services\NotificationService::sendToRoles(
                        ['Super Admin', 'Manager'],
                        'low_stock',
                        'Low Stock: ' . $products[$productId]->name,
                        $stockLabel . ' — restock soon.',
                        'fas fa-exclamation-triangle',
                        $remaining === 0 ? 'text-danger' : 'text-warning',
                        route('admin.inventory-alerts')
                    );
                }
            }

            Log::info('=== Sale completed. Sale ID: ' . $sale->id . ' ===');

            $saleData     = Sales::with(['items.product', 'patient', 'user', 'paymentTransactions'])->find($sale->id);
            $changeAmount = $this->change;
            $cumulativePaid = (float) $saleData->paymentTransactions->sum('amount');
            $receiptPayments = $saleData->paymentTransactions->map(fn ($payment) => [
                'method' => PaymentMethods::label($payment->payment_method, PaymentMethods::CLINIC),
                'amount' => (float) $payment->amount,
            ])->values()->toArray();

            // Fresh settings from DB
            $settings = Setting::getSettings();

            // Build receipt data array
            $this->lastSaleId = $saleData->id;
            $this->receiptData = [
                'sale_id'         => $saleData->id,
                'transaction_id'  => $saleData->transaction_id,
                'created_at'      => $saleData->created_at->format('M d, Y h:i A'),
                'gross_amount'    => (float) $saleData->items->sum('subtotal'),
                'discount_type'   => $saleData->discount_type,
                'discount_value'  => $saleData->discount_value,
                'discount_amount' => $saleData->discount_amount,
                'total_amount'    => $saleData->total_amount,
                'amount_paid'     => $cumulativePaid,
                'insurer_name'    => (float) $saleData->insurer_amount > 0 ? $saleData->insurer?->name : null,
                'insurer_amount'  => (float) $saleData->insurer_amount,
                'balance'         => max(0.0, round((float) $saleData->total_amount - (float) $saleData->insurer_amount - $cumulativePaid, 2)),
                'payments'        => $receiptPayments,
                'payment_status'  => $saleData->payment_status,
                'change'         => $isPartPayment ? 0 : $changeAmount,
                'served_by'      => $saleData->user->name ?? 'Staff',
                'clinic_name'    => ($settings && $settings->clinic_name)    ? $settings->clinic_name    : 'PHARMACY POS',
                'clinic_address' => ($settings && $settings->clinic_address) ? $settings->clinic_address : 'Medical Dispensary',
                'clinic_contact' => ($settings && $settings->clinic_contact) ? $settings->clinic_contact : '',
                'clinic_email'   => ($settings && $settings->clinic_email)   ? $settings->clinic_email   : '',
                'clinic_logo'    => $settings ? $settings->logoDataUri() : null,
                'patient'        => $saleData->patient ? [
                    'name'     => $saleData->patient->name,
                    'contact'  => $saleData->patient->contact  ?? 'N/A',
                    'pxnumber' => $saleData->patient->pxnumber ?? 'N/A',
                ] : null,
                'customer_name'  => $saleData->customer_display_name,
                'customer_phone' => $saleData->customer_phone,
                'items' => $saleData->items->reject->is_empty_line->values()->map(function ($item) {
                    return [
                        'name'          => $item->product->name ?? 'N/A',
                        'quantity'      => $item->dispensed_quantity,
                        'selling_price' => $item->selling_price,
                        'subtotal'      => $item->subtotal,
                    ];
                })->toArray(),
            ];

            if ($visitMode) {
                // No slip per payment: the visit receipt is printed when the patient leaves.
                $this->visitReceiptUrl    = route('cashier.visit-receipt.show', $visit);
                $this->visitReceiptNumber = $visit->visit_number;
            } else {
                $this->dispatch('receipt-data-ready', ...array_merge(
                    $this->receiptData,
                    ['printed_at' => now()->format('M d, Y h:i A')]
                ));

                $this->showReceipt = true;
            }

            $this->dispatch('pos-stock-changed');
            $this->dispatch('close-processing-modal');

            $this->dispatch('notify', ...[
                'type'    => 'success',
                'message' => $separateInsuredBill
                    ? 'These items went on a separate bill with a new claim to ' . ($insurer?->name ?? 'the insurer') . ' (the visit bill\'s claim was already sent or is with another insurer).'
                    : ($visitMode
                    ? "Payment recorded on visit {$visit->visit_number}. Print the visit receipt when the patient leaves."
                    : ($openVisitSale
                        ? 'Items added to the visit bill successfully!'
                        : 'Transaction completed successfully!')),
            ]);

            $this->cart             = [];
            $this->payments         = [];
            $this->newPaymentMethod = PaymentMethods::first(PaymentMethods::CLINIC);
            $this->newPaymentAmount = '';
            $this->amountPaid       = 0;
            $this->change           = 0;
            $this->totalAmount      = 0;
            $this->discountValue    = 0;
            $this->discountAmount   = 0;
            $this->finalAmount      = 0;
            $this->insurerAmount    = 0;
            $this->amountDue        = 0;
            $this->computedInsurerAmount = 0;
            $this->resetInsuranceChoices();
            $this->discountApproved     = false;
            $this->discountApprovedBy   = null;
            $this->discountApprovedById = null;
            $this->pendingDiscountApprovalId = null;
            $this->pendingDiscountApprovalStatus = null;
            $this->isPartPayment        = false;
            $this->hasFramesOrLenses    = false;
            $this->purchaseMode          = 'patient';
            $this->addToOpenVisitBill    = true;
            $this->directCustomerName    = '';
            $this->checkoutProcessing   = false;
            $this->rotateCheckoutIdempotencyKey();

        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            // The unique index is the final race-condition guard. If another
            // request committed this key first, return that sale rather than
            // reporting the duplicate insert as a failed checkout.
            try {
                if ($existingSale = $this->findExistingIdempotentSale()) {
                    $this->checkoutProcessing = false;
                    $this->rotateCheckoutIdempotencyKey();

                    return redirect()->route('cashier.receipt.show', $existingSale->id);
                }
            } catch (\Throwable $lookupError) {
                Log::warning('Unable to resolve checkout idempotency key after failure.', [
                    'error' => $lookupError->getMessage(),
                ]);
            }

            Log::error('Checkout failed: ' . $e->getMessage());

            $this->checkoutProcessing = false;

            $this->dispatch('close-processing-modal');
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Transaction failed: ' . $e->getMessage(),
            ]);
        }
    }

    /** The price charged per item on this line: the clinic's price, or the insurer's tariff. */
    private function lineUnitPrice($cartKey, Product $product): float
    {
        return (float) ($this->lineSplits[$cartKey]['unit_price'] ?? $product->selling_price);
    }

    private function insuranceChoicesAreValid(): bool
    {
        if (!$this->cartInsurer()) {
            return true;
        }

        if ($this->billInsurer && $this->insurerOverride !== '' && $this->insurerOverride !== null) {
            $override = is_numeric($this->insurerOverride) ? round((float) $this->insurerOverride, 2) : -1;
            if ($override < 0 || $override > round((float) $this->finalAmount, 2)) {
                $this->dispatch('notify', ...[
                    'type'    => 'error',
                    'message' => "The insurer's share must be between 0 and " . currency() . ' ' . number_format((float) $this->finalAmount, 2) . '.',
                ]);
                return false;
            }
        }

        if ($this->insuranceSplitChanged() && mb_strlen(trim((string) $this->insuranceReason)) < 5) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Give a reason for changing what the insurer pays.',
            ]);
            return false;
        }

        return true;
    }

    private function checkoutReferencesAreValid(): bool
    {
        if ($this->patientId && !Patient::whereKey($this->patientId)->exists()) {
            return false;
        }
        if ($this->prescriptionConsultationId) {
            if (!$this->patientId || !\App\Models\Consultations::whereKey($this->prescriptionConsultationId)
                ->where('patient_id', $this->patientId)->exists()) {
                return false;
            }
        }

        $persisted = collect($this->cart)->filter(fn ($item) => is_array($item) && !empty($item['cart_id']));
        if ($persisted->isEmpty()) {
            return true;
        }
        $rows = Cart::whereIn('id', $persisted->pluck('cart_id')->map(fn ($id) => (int) $id))
            ->where('purchased', false)->where('status', 'pending')
            ->when($this->patientId, fn ($q) => $q->where('patient_id', $this->patientId))
            ->when(!$this->patientId, fn ($q) => $q->whereNull('patient_id')->where('dispensed_by', Auth::id()))
            ->get()->keyBy('id');

        if ($rows->count() !== $persisted->count()) {
            return false;
        }
        return $persisted->every(function ($item) use ($rows) {
            $row = $rows->get((int) $item['cart_id']);
            return $row
                && (int) $row->product_id === (int) ($item['product_id'] ?? 0)
                && (!$this->prescriptionConsultationId || (int) $row->consultation_id === (int) $this->prescriptionConsultationId);
        });
    }

    private function ensureCheckoutIdempotencyKey(): void
    {
        if (
            !is_string($this->checkoutIdempotencyKey) ||
            !preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                $this->checkoutIdempotencyKey
            )
        ) {
            $this->rotateCheckoutIdempotencyKey();
        }
    }

    private function rotateCheckoutIdempotencyKey(): void
    {
        $this->checkoutIdempotencyKey = (string) Str::uuid();
    }

    private function findExistingIdempotentSale(): ?Sales
    {
        return Sales::where('idempotency_key', $this->checkoutIdempotencyKey)
            ->where('user_id', Auth::id())
            ->first();
    }

    private function sendCommittedSaleReceipt(Sales $sale): void
    {
        if ($sale->payment_status !== 'paid' || !$sale->patient_id) {
            return;
        }
        if (!\App\Support\Receipts\InsuredReceiptSms::allowedFor($sale)) {
            return; // owner turned off receipt SMS for insurance patients
        }

        try {
            $patient = Patient::find($sale->patient_id);

            if (!$patient) {
                Log::warning('Payment receipt delivery skipped: patient not found.', [
                    'sale_id' => $sale->id,
                    'patient_id' => $sale->patient_id,
                ]);
                return;
            }

            $clinic = Setting::getSettings()->clinic_name ?? 'the clinic';

            if ($patient->contact) {
                $message = SmsTemplate::render('payment_receipt', [
                    '[NAME]'   => $patient->name,
                    '[AMOUNT]' => number_format((float) $sale->total_amount, 2),
                    '[TXN_ID]' => $sale->transaction_id,
                    '[CLINIC]' => $clinic,
                ]);

                if ($message) {
                    (new SmsService())->send(
                        $patient->contact,
                        $message,
                        $patient->id,
                        'payment_receipt'
                    );
                }
            }
            // Patients hear from the clinic by SMS only; email is for the clinic owner.
        } catch (\Throwable $e) {
            Log::warning('Post-commit payment receipt delivery failed.', [
                'sale_id' => $sale->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /* ===================== RENDER ===================== */

    private function findOpenVisitSale(bool $lockForUpdate = false): ?Sales
    {
        if (!$this->patientId || $this->purchaseMode === 'direct' || !$this->prescriptionConsultationId || !$this->visitClearanceUuid) {
            return null;
        }

        $query = Sales::query()
            ->where('patient_id', $this->patientId)
            ->where('bill_status', 'open')
            ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('is_refunded', false)
            ->whereHas('clearance', fn ($clearance) => $clearance->where('uuid', $this->visitClearanceUuid))
            ->whereHas('clearance.consultation', fn ($consultation) =>
                $consultation->whereKey($this->prescriptionConsultationId)
            );

        $user = Auth::user();
        if (!\App\Support\Access\Access::allows($user, 'pos.all_open_sales')) {
            $query->where('user_id', $user?->id);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->latest('id')->first();
    }

    public function render()
    {
        // The product search and grid is its own component (PosProductGrid), so actions
        // here don't re-run the product queries.
        $clinicSettings = Setting::getSettings();

        $cartProducts = $this->fetchCartProducts();
        $linePrices   = $this->linePrices($cartProducts);

        $totalPaid       = $this->getTotalPaid();
        $discountBlocked = $this->discountAmount > 0 && !$this->discountApproved;
        $canCheckout     = $discountBlocked || ($totalPaid > 0 && (
            ($this->isPartPayment && $totalPaid < $this->amountDue) ||
            $totalPaid >= $this->amountDue
        )) || (!$discountBlocked && !empty($this->cart) && $this->amountDue <= 0);
        $pendingPrescriptionCartCount = Cart::where('purchased', false)
            ->where('status', 'pending')
            ->whereNotNull('consultation_id')
            ->where('consultation_id', '!=', 0)
            ->distinct()
            ->count('patient_id');
        $approvedDiscountCount = DiscountApprovalRequest::where('status', DiscountApprovalRequest::STATUS_APPROVED)
            ->where('cashier_id', Auth::id())
            ->count();
        $openVisitSale = $this->findOpenVisitSale();
        // The selected patient's latest clinical visit, so its receipt can be reprinted any time.
        $patientVisit = $this->patientId && PatientVisits::enabled()
            ? PatientVisit::where('patient_id', $this->patientId)->latest('id')->first()
            : null;

        $waitingQueue = $this->waitingQueue();
        $earlierQueue = $this->earlierQueue();
        $deskLensRequest = $this->deskLensRequest();
        $deskLensOptions = $this->deskLensOptions($deskLensRequest);
        // What the doctor asked for, shown on the lens line the desk picked.
        $deskLensRx = collect($this->cart)->contains(fn ($line) => is_array($line) && ($line['desk_lens'] ?? false))
            ? app(DeskLensRequests::class)->prescriptionFor($this->prescriptionConsultationId ? (int) $this->prescriptionConsultationId : null)
            : null;

        return view('livewire.pos-component', compact(
            'deskLensRequest', 'deskLensOptions', 'deskLensRx',
            'patientVisit',
            'clinicSettings',
            'cartProducts', 'linePrices', 'discountBlocked', 'canCheckout', 'totalPaid',
            'pendingPrescriptionCartCount', 'approvedDiscountCount', 'openVisitSale', 'waitingQueue', 'earlierQueue'
        ))->layout('layouts.clinic', ['menu' => 'reception']);
    }
}
