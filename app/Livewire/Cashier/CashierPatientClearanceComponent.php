<?php

namespace App\Livewire\Cashier;

use App\Models\AuditTrail;
use App\Models\CashierPatientClearance;
use App\Models\Category;
use App\Models\ClearanceRevokeLog;
use App\Models\Patient;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\Sales;
use App\Services\Insurance\InsuranceBilling;
use App\Services\Visits\PatientVisits;
use App\Support\PaymentMethods;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

class CashierPatientClearanceComponent extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    // --- Tab state ---
    public string $activeTab = 'pending'; // pending | cleared

    // --- Pending tab ---
    public string $searchTerm = '';

    // --- Cleared tab filters ---
    public string $dateFrom      = '';
    public string $dateTo        = '';
    public string $statusFilter  = '';
    public string $genderFilter  = '';
    public string $clearedSearch = '';

    // --- Vitals (BP, blood sugar, IOP) taken at check-in; shown only when the plan includes them ---
    public ?int $vitalsPatientId = null;
    public ?int $vitalsClearanceId = null;
    public ?int $vitalsRecordId = null;
    public string $vitalsPatientName = '';
    public $vBpSys = '';
    public $vBpDia = '';
    public $vSugar = '';
    public string $vSugarType = 'random';
    public string $vSugarUnit = 'mg/dL';
    public $vIopOd = '';
    public $vIopOs = '';

    // --- Compose clearance ---
    public $patientClearanceId   = null;
    public string $selectedServiceId = ''; // product ids separated by commas, OR 'unpaid'
    public string $patientName   = '';
    public array $clearancePayments = [];
    public float $outstandingBalance = 0.0;
    public array $insuranceSummary = [];
    // service id => ['price', 'insurer', 'patient'] for an insured patient
    public array $insuranceSplits = [];

    // --- Inline status update ---
    public ?int   $editingClearanceId     = null;
    public string $editingPaymentStatus   = '';

    // --- Revoke request ---
    public ?int   $requestingRevokeId     = null;
    public string $requestingRevokeName   = '';
    public string $revokeReason           = '';

    protected $rules = [
        'selectedServiceId' => 'required',
        'revokeReason'      => 'required|string|min:10|max:500',
    ];

    protected $messages = [
        'selectedServiceId.required' => 'Please select a service or choose Unpaid.',
        'revokeReason.required'      => 'Please provide a reason for the revoke request.',
        'revokeReason.min'           => 'Reason must be at least 10 characters.',
    ];

    protected $listeners = ['refreshComponent' => '$refresh'];

    public function mount(): void
    {
        $this->dateFrom = now()->toDateString();
        $this->dateTo   = now()->toDateString();
    }

    public function updatingSearchTerm(): void   { $this->resetPage(); }
    public function updatingClearedSearch(): void { $this->resetPage(); }
    public function updatingStatusFilter(): void  { $this->resetPage(); }
    public function updatingGenderFilter(): void  { $this->resetPage(); }
    public function updatingDateFrom(): void      { $this->resetPage(); }
    public function updatingDateTo(): void        { $this->resetPage(); }

    public function switchTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
    }

    public function hydrate(): void
    {
        if (!\App\Support\Access\Access::can('clearance.manage', 'pos.sell')) {
            redirect()->route('dashboard');
        }
    }

    // ---------------------------------------------------------------
    // ---------------------------------------------------------------
    // Vitals (BP, blood sugar, IOP) at check-in — reception or nurse.
    // ---------------------------------------------------------------
    private function vitalsEnabled(): bool
    {
        return \App\Services\LicenseService::has(\App\Support\Feature::VITALS);
    }

    /** Patient alerts dialog (allergies, chronic conditions…) opened from a patient row. */
    public ?int $alertsPatientId = null;
    public string $alertsPatientName = '';

    public function openAlerts(int $patientId): void
    {
        abort_unless(\App\Support\Clinical\PatientAlerts::enabled() && \App\Support\Clinical\PatientAlerts::canAdd(), 403);
        $patient = Patient::findOrFail($patientId);
        $this->alertsPatientId = $patient->id;
        $this->alertsPatientName = $patient->name;
    }

    public function closeAlerts(): void
    {
        $this->alertsPatientId = null;
        $this->alertsPatientName = '';
    }

    public function openVitals(int $patientId): void
    {
        abort_unless($this->vitalsEnabled(), 403);
        $patient = Patient::find($patientId);
        if (!$patient) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Patient not found!']);
            return;
        }

        $this->reset(['vitalsRecordId', 'vBpSys', 'vBpDia', 'vSugar', 'vIopOd', 'vIopOs']);
        $this->vSugarType = 'random';
        $this->vSugarUnit = 'mg/dL';
        $this->vitalsPatientId = $patient->id;
        $this->vitalsPatientName = $patient->name;
        $this->vitalsClearanceId = CashierPatientClearance::where('patient_id', $patient->id)
            ->where('clearance_date', now()->toDateString())->value('id');

        // If vitals were already taken for today's visit, edit them rather than add a second set.
        $existing = \App\Models\Vital::where('patient_id', $patient->id)
            ->whereDate('recorded_at', now()->toDateString())->latest('id')->first();
        if ($existing) {
            $this->vitalsRecordId = $existing->id;
            $this->vBpSys = $existing->bp_systolic;
            $this->vBpDia = $existing->bp_diastolic;
            $this->vSugar = $existing->blood_sugar !== null ? rtrim(rtrim(number_format((float) $existing->blood_sugar, 2), '0'), '.') : '';
            $this->vSugarType = $existing->blood_sugar_type ?: 'random';
            $this->vSugarUnit = $existing->blood_sugar_unit ?: 'mg/dL';
            $this->vIopOd = $existing->iop_od !== null ? rtrim(rtrim(number_format((float) $existing->iop_od, 1), '0'), '.') : '';
            $this->vIopOs = $existing->iop_os !== null ? rtrim(rtrim(number_format((float) $existing->iop_os, 1), '0'), '.') : '';
        }

        $this->resetErrorBag();
        $this->dispatch('show-vitals-form');
    }

    public function saveVitals(): void
    {
        abort_unless($this->vitalsEnabled(), 403);
        $patient = Patient::findOrFail($this->vitalsPatientId);
        $data = $this->validate([
            'vBpSys'    => ['nullable', 'integer', 'between:40,300'],
            'vBpDia'    => ['nullable', 'integer', 'between:20,200'],
            'vSugar'    => ['nullable', 'numeric', 'between:0,2000'],
            'vSugarType' => ['required', 'in:random,fasting'],
            'vSugarUnit' => ['required', 'in:mg/dL,mmol/L'],
            'vIopOd'    => ['nullable', 'numeric', 'between:0,80'],
            'vIopOs'    => ['nullable', 'numeric', 'between:0,80'],
        ], [], [
            'vBpSys' => 'systolic', 'vBpDia' => 'diastolic', 'vSugar' => 'blood sugar',
            'vIopOd' => 'IOP (right)', 'vIopOs' => 'IOP (left)',
        ]);
        // mg/dL is whole-number territory; mmol/L is single-digit. Guard the obvious unit mix-up.
        if (filled($data['vSugar']) && $data['vSugarUnit'] === 'mmol/L' && (float) $data['vSugar'] > 40) {
            $this->addError('vSugar', 'That looks like mg/dL. Switch the unit, or check the value.');
            return;
        }

        $values = [
            'bp_systolic'  => $data['vBpSys'] !== '' ? (int) $data['vBpSys'] : null,
            'bp_diastolic' => $data['vBpDia'] !== '' ? (int) $data['vBpDia'] : null,
            'blood_sugar'  => $data['vSugar'] !== '' ? (float) $data['vSugar'] : null,
            'blood_sugar_type' => $data['vSugarType'],
            'blood_sugar_unit' => $data['vSugarUnit'],
            'iop_od' => $data['vIopOd'] !== '' ? (float) $data['vIopOd'] : null,
            'iop_os' => $data['vIopOs'] !== '' ? (float) $data['vIopOs'] : null,
        ];
        if (collect($values)->only(['bp_systolic', 'bp_diastolic', 'blood_sugar', 'iop_od', 'iop_os'])->filter(fn ($v) => $v !== null)->isEmpty()) {
            $this->addError('vBpSys', 'Enter at least one reading.');
            return;
        }

        $vital = $this->vitalsRecordId ? \App\Models\Vital::findOrFail($this->vitalsRecordId) : new \App\Models\Vital();
        $vital->fill($values + [
            'patient_id'   => $patient->id,
            'clearance_id' => $this->vitalsClearanceId,
            'branch_id'    => app(\App\Support\Tenancy\TenantContext::class)->branchId(),
            'recorded_by'  => Auth::id(),
            'recorded_at'  => $vital->exists ? $vital->recorded_at : now(),
        ]);
        $vital->save();
        AuditTrail::record($this->vitalsRecordId ? 'vitals.updated' : 'vitals.recorded',
            ($this->vitalsRecordId ? 'Updated vitals for ' : 'Recorded vitals for ').$patient->name, $vital, [], [], $patient->id);

        $this->dispatch('hide-vitals-modal');
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Vitals saved for '.$patient->name.'.']);
    }

    // Pending: open clearance modal
    // ---------------------------------------------------------------
    public function openClearanceModal(int $patientId): void
    {
        $patient = Patient::find($patientId);

        if (!$patient) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Patient not found!']);
            return;
        }

        $existsToday = CashierPatientClearance::where('patient_id', $patientId)
            ->where('clearance_date', now()->toDateString())
            ->exists();

        if ($existsToday) {
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'This patient already has a clearance record today!',
            ]);
            return;
        }

        $this->resetValidation();
        $this->selectedServiceId  = '';
        $this->patientClearanceId = $patientId;
        $this->patientName        = $patient->name;
        $this->outstandingBalance = (float) Sales::where('patient_id', $patientId)
            ->where('created_at', '<', now()->startOfDay())
            ->where('is_refunded', false)
            ->selectRaw('COALESCE(SUM(' . Sales::PATIENT_BALANCE_SQL . '), 0) AS balance')
            ->value('balance');

        $billing = app(InsuranceBilling::class);
        $insurer = $billing->insurerFor($patient);
        $this->insuranceSummary = $patient->insurer_id ? [
            'insurer' => $insurer?->name ?? $patient->insurer?->name ?? 'Insurance',
            'active' => (bool) $insurer,
            'member_id' => $patient->insurance_member_id,
            'member_name' => $patient->insurance_member_name,
            'policy_number' => $patient->insurance_policy_number,
        ] : [];
        $this->insuranceSplits = $insurer
            ? $this->clearanceServices()->mapWithKeys(function (Product $service) use ($billing, $insurer) {
                $split = $billing->splitLine($insurer, $service);

                return [$service->id => [
                    'price'   => $split['unit_price'],
                    'insurer' => $split['insurer'],
                    'patient' => round($split['unit_price'] - $split['insurer'], 2),
                ]];
            })->all()
            : [];

        $this->dispatch('show-addClearanceModal-form');
    }

    public function createClearance(string $serviceValue = '', string $paymentsJson = '[]', string $insuranceJson = '{}'): void
    {
        if ($serviceValue !== '') {
            $this->selectedServiceId = $serviceValue;
        }

        $this->validate(['selectedServiceId' => 'required']);

        $patient = Patient::find($this->patientClearanceId);
        if (!$patient) {
            $this->addError('selectedServiceId', 'The selected patient is no longer available. Close this window and try again.');
            return;
        }

        $isUnpaid  = $this->selectedServiceId === 'unpaid';
        $services = collect();

        if (!$isUnpaid) {
            $ids = collect(explode(',', $this->selectedServiceId))->map(fn ($id) => (int) trim($id));
            $found = $this->clearanceServices($ids->all())->keyBy('id');
            if ($ids->duplicates()->isNotEmpty()) {
                $this->addError('selectedServiceId', 'Each service can be picked once.');
                return;
            }
            if ($ids->count() > self::MAX_SERVICES || $ids->contains(fn ($id) => !$found->has($id))) {
                $this->addError('selectedServiceId', 'Selected service is invalid.');
                return;
            }
            $services = $ids->map(fn ($id) => $found[$id]);
        }
        // The main service is the consultation when one was picked, else the first.
        $service = $services->first(fn ($s) => stripos($s->name, 'consult') !== false) ?? $services->first(fn ($s) => stripos($s->name, 'review') !== false) ?? $services->first();
        $serviceId = $service?->id;

        $decodedPayments = json_decode($paymentsJson, true);
        if (!is_array($decodedPayments)) {
            $this->addError('selectedServiceId', 'Payment details are invalid. Please re-enter them.');
            return;
        }

        $allowedMethods = PaymentMethods::keys(PaymentMethods::CLINIC);
        $payments = collect($decodedPayments)->map(function ($payment) use ($allowedMethods) {
            $method = strtolower(trim((string) ($payment['method'] ?? '')));
            $amount = round((float) ($payment['amount'] ?? 0), 2);

            return in_array($method, $allowedMethods, true) && $amount > 0
                ? ['method' => $method, 'amount' => $amount]
                : null;
        })->filter()->values()->all();

        // Insurance split: the insurer's share is billed to the insurer, the patient pays the rest now.
        $insurer = $isUnpaid ? null : app(InsuranceBilling::class)->insurerFor($patient);
        $insuranceInput = json_decode($insuranceJson, true);
        $insuranceInput = is_array($insuranceInput) ? $insuranceInput : [];
        $billInsurer = $insurer && ($insuranceInput['bill'] ?? true);
        $insuranceReason = trim((string) ($insuranceInput['reason'] ?? ''));
        $insurerAmount = 0.0;
        $splitAdjusted = false;

        if (!$isUnpaid) {
            // What the desk typed as the insurer's share of each service ('amount' alone: one service).
            $overrides = is_array($insuranceInput['amounts'] ?? null) ? $insuranceInput['amounts'] : [];
            if (!$overrides && $services->count() === 1) {
                $overrides = [$serviceId => $insuranceInput['amount'] ?? null];
            }

            $lines = [];
            foreach ($services as $item) {
                $price = round((float) $item->selling_price, 2);
                $share = 0.0;

                if ($billInsurer) {
                    $split = app(InsuranceBilling::class)->splitLine($insurer, $item);
                    $price = $split['unit_price'];
                    $share = $split['insurer'];
                    $override = $overrides[$item->id] ?? null;

                    if ($override !== null && $override !== '' && abs(round((float) $override, 2) - $share) > 0.005) {
                        $override = round((float) $override, 2);
                        if ($override < 0 || $override > $price) {
                            $this->addError('selectedServiceId', "The insurer's share of {$item->name} must be between 0 and " . currency() . ' ' . number_format($price, 2) . '.');
                            return;
                        }
                        $share = $override;
                        $splitAdjusted = true;
                    }
                }

                $lines[] = ['service' => $item, 'price' => $price, 'insurer' => $share];
            }
            $totalAmount = round(array_sum(array_column($lines, 'price')), 2);
            $insurerAmount = round(array_sum(array_column($lines, 'insurer')), 2);

            if ($insurer && (!$billInsurer || $splitAdjusted) && mb_strlen($insuranceReason) < 5) {
                $this->addError('selectedServiceId', 'Give a reason for changing what the insurer pays.');
                return;
            }

            $patientDue = round($totalAmount - $insurerAmount, 2);
            $amountPaid = round((float) collect($payments)->sum('amount'), 2);

            if (abs($amountPaid - $patientDue) > 0.005) {
                $this->addError(
                    'selectedServiceId',
                    "Payments must equal the patient's amount of " . currency() . ' ' . number_format($patientDue, 2) . '.'
                );
                return;
            }
        } elseif ($payments !== []) {
            $this->addError('selectedServiceId', 'An unpaid clearance cannot include payments.');
            return;
        }

        $paymentStatus = $isUnpaid ? 'Unpaid' : 'Paid';

        DB::beginTransaction();
        try {
            $existsToday = CashierPatientClearance::where('patient_id', $this->patientClearanceId)
                ->where('clearance_date', now()->toDateString())
                ->exists();

            if ($existsToday) {
                DB::rollBack();
                $this->dispatch('hide-addClearanceModal-modal');
                $this->dispatch('notify', ...[
                    'type'    => 'warning',
                    'message' => 'Clearance already exists for this patient today!',
                ]);
                return;
            }

            $existing = CashierPatientClearance::withTrashed()
                ->where('patient_id', $this->patientClearanceId)
                ->where('clearance_date', now()->toDateString())
                ->first();

            if ($existing) {
                $existing->restore();
                $existing->update([
                    'user_id'        => Auth::id(),
                    'service_id'     => $serviceId,
                    'payment_status' => $paymentStatus,
                    'doctor_status'  => false,
                    'sale_id'        => null,
                ]);
                $clearance = $existing;
                AuditTrail::record('clearance.restored', "Restored clearance for {$this->patientName} ({$paymentStatus})", $clearance, [], [], $this->patientClearanceId);
            } else {
                $clearance = CashierPatientClearance::create([
                    'patient_id'     => $this->patientClearanceId,
                    'user_id'        => Auth::id(),
                    'service_id'     => $serviceId,
                    'payment_status' => $paymentStatus,
                    'doctor_status'  => false,
                    'clearance_date' => now()->toDateString(),
                ]);
                AuditTrail::record('clearance.created', "Created clearance for {$this->patientName} ({$paymentStatus})", $clearance, [], [], $this->patientClearanceId);
            }

            // Record sale for paid clearances
            $receiptUrl = route('cashier.clearance-receipt', $clearance->id);
            $visit = null;
            if (!$isUnpaid && $serviceId) {
                $transactionId = now()->format('dmY') . '-' . strtoupper(Str::random(8));
                $amountPaid    = collect($payments)->sum('amount');
                $paymentStatus = 'paid';
                $profit        = max(0, $totalAmount - (float) $services->sum('cost_price'));

                $sale = Sales::create([
                    'business_line' => 'clinic',
                    'user_id'        => Auth::id(),
                    'patient_id'     => $this->patientClearanceId,
                    'insurer_id'     => $insurerAmount > 0 ? $insurer->id : null,
                    'transaction_id' => $transactionId,
                    'total_amount'   => $totalAmount,
                    'amount_paid'    => $amountPaid,
                    'insurer_amount' => $insurerAmount,
                    'payment_status' => $paymentStatus,
                    'bill_status'    => 'open',
                    'expires_at'     => now()->endOfDay(),
                    'profit'         => $profit,
                ]);

                foreach ($lines as $line) {
                    SaleItem::create([
                        'sale_id'             => $sale->id,
                        'product_id'          => $line['service']->id,
                        'prescribed_quantity' => 1,
                        'dispensed_quantity'  => 1,
                        'selling_price'       => $line['price'],
                        'subtotal'            => $line['price'],
                        'insurer_amount'      => $line['insurer'],
                        'notes'               => CashierPatientClearance::SERVICE_LINE,
                    ]);
                }

                $methodNames = [];
                foreach ($payments as $p) {
                    PaymentTransaction::create([
                        'sale_id'        => $sale->id,
                        'amount'         => $p['amount'],
                        'payment_method' => $p['method'],
                        'notes'          => 'Clearance payment',
                        'collected_by'   => Auth::id(),
                    ]);
                    $methodNames[] = ucfirst($p['method']) . ' ' . currency() . number_format($p['amount'], 2);
                }

                $clearance->update(['sale_id' => $sale->id]);

                AuditTrail::record(
                    'sale.created',
                    "Clearance sale: {$this->patientName} — " . $services->pluck('name')->implode(', ') . " (" . currency() . " {$totalAmount}) | " . implode(', ', $methodNames)
                        . ($insurerAmount > 0 ? " | {$insurer->name} pays " . currency() . ' ' . number_format($insurerAmount, 2) : ''),
                    $sale, [], [], $this->patientClearanceId
                );

                if ($insurer && (!$billInsurer || $splitAdjusted)) {
                    AuditTrail::record(
                        'insurance.split_adjusted',
                        ($billInsurer
                            ? 'Insurer share changed to ' . currency() . ' ' . number_format($insurerAmount, 2)
                            : "{$insurer->name} not billed") . " for sale {$transactionId}: {$insuranceReason}",
                        $sale, [], ['bill_insurer' => (bool) $billInsurer, 'insurer_amount' => $insurerAmount, 'reason' => $insuranceReason],
                        $this->patientClearanceId
                    );
                }

                app(InsuranceBilling::class)->syncDraftClaim($sale);
                $visit = app(PatientVisits::class)->attach($sale);

                $receiptUrl = route('cashier.receipt.show', $sale->id);
            }

            // Fresh-load relations for the event payload (created inside transaction)
            $clearance->load(['patient', 'service', 'sale.items.product']);

            $paymentLines = [];
            foreach ($payments as $p) {
                $paymentLines[] = [
                    'method' => PaymentMethods::label($p['method'], PaymentMethods::CLINIC),
                    'amount' => number_format((float) $p['amount'], 2),
                ];
            }

            DB::commit();

            $this->dispatch('hide-addClearanceModal-modal');

            if ($visit && PatientVisits::enabled()) {
                // One receipt per visit: no slip now; the visit receipt is printed when the patient leaves.
                $this->dispatch('notify', ...[
                    'type'    => 'success',
                    'message' => "Patient {$this->patientName} cleared. Payment recorded on visit {$visit->visit_number}.",
                ]);
            } else {
                $this->dispatch('notify', ...[
                    'type'    => 'success',
                    'message' => "Patient {$this->patientName} cleared successfully!",
                ]);
                $this->dispatch('show-clearance-receipt-modal', ...[
                    'patient'  => $clearance->patient->name ?? '',
                    'pxnumber' => $clearance->patient->pxnumber ?? '',
                    'txn'      => $clearance->sale?->transaction_id
                                    ?? 'CLR-' . str_pad($clearance->id, 6, '0', STR_PAD_LEFT),
                    'services' => $clearance->services()->map(fn ($line) => ['name' => $line['name'], 'amount' => number_format($line['amount'], 2)])->all()
                                    ?: [['name' => 'No specific service', 'amount' => '0.00']],
                    'amount'   => number_format((float) ($clearance->sale?->total_amount ?? $clearance->service?->selling_price ?? 0), 2),
                    'insurer'  => $insurerAmount > 0 ? $insurer->name : null,
                    'insurerAmount' => number_format($insurerAmount, 2),
                    'status'   => $clearance->payment_status,
                    'payments' => $paymentLines,
                    'printUrl' => $receiptUrl,
                ]);
            }

            $this->reset(['patientClearanceId', 'selectedServiceId', 'patientName', 'clearancePayments', 'insuranceSummary', 'insuranceSplits']);
            $this->resetPage();

            Log::info('Patient clearance created', [
                'clearance_id'   => $clearance->id,
                'patient_id'     => $clearance->patient_id,
                'user_id'        => Auth::id(),
                'service_id'     => $clearance->service_id,
                'payment_status' => $clearance->payment_status,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating patient clearance', [
                'error'      => $e->getMessage(),
                'patient_id' => $this->patientClearanceId,
                'user_id'    => Auth::id(),
            ]);
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'An error occurred while processing clearance. Please try again.',
            ]);
        }
    }

    public function closeModal(): void
    {
        $this->reset(['patientClearanceId', 'selectedServiceId', 'patientName', 'clearancePayments', 'outstandingBalance', 'insuranceSummary', 'insuranceSplits']);
        $this->resetValidation();
        $this->dispatch('hide-addClearanceModal-modal');
    }

    // ---------------------------------------------------------------
    // Cleared tab: inline status editing
    // ---------------------------------------------------------------
    public function startEditStatus(int $clearanceId): void
    {
        $clearance = CashierPatientClearance::find($clearanceId);
        if (!$clearance) return;

        $this->editingClearanceId   = $clearanceId;
        $this->editingPaymentStatus = $clearance->payment_status;
    }

    public function saveStatus(): void
    {
        $this->validate(['editingPaymentStatus' => 'required|in:Paid,Unpaid']);

        $clearance = CashierPatientClearance::find($this->editingClearanceId);
        if (!$clearance) return;

        $old = ['payment_status' => $clearance->payment_status];
        $clearance->update(['payment_status' => $this->editingPaymentStatus]);
        AuditTrail::record('clearance.status_updated', "Updated payment status to {$this->editingPaymentStatus} for clearance #{$clearance->id}", $clearance, $old, ['payment_status' => $this->editingPaymentStatus], $clearance->patient_id);

        $this->editingClearanceId   = null;
        $this->editingPaymentStatus = '';

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Payment status updated.']);
    }

    public function cancelEditStatus(): void
    {
        $this->editingClearanceId   = null;
        $this->editingPaymentStatus = '';
    }

    // ---------------------------------------------------------------
    // Cleared tab: revoke request workflow
    // ---------------------------------------------------------------
    public function openRevokeModal(int $clearanceId): void
    {
        $clearance = CashierPatientClearance::with('patient')->find($clearanceId);
        if (!$clearance) return;

        if ($clearance->consultation()->exists()) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Cannot request revoke — a consultation is already linked to this clearance.'.\App\Services\ClearanceRevoker::refundHint(),
            ]);
            return;
        }

        $alreadyPending = ClearanceRevokeLog::where('clearance_id', $clearanceId)
            ->where('status', ClearanceRevokeLog::STATUS_PENDING)
            ->exists();

        if ($alreadyPending) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'A revoke request for this clearance is already awaiting approval.',
            ]);
            return;
        }

        $this->requestingRevokeId   = $clearanceId;
        $this->requestingRevokeName = optional($clearance->patient)->name ?? 'Unknown';
        $this->revokeReason         = '';
        $this->resetErrorBag('revokeReason');
        $this->dispatch('show-revokeRequestModal');
    }

    public function submitRevokeRequest(): void
    {
        $this->validate(['revokeReason' => 'required|string|min:10|max:500']);

        $clearance = CashierPatientClearance::find($this->requestingRevokeId);
        if (!$clearance) {
            $this->cancelRevokeRequest();
            return;
        }

        if ($clearance->consultation()->exists()) {
            $this->dispatch('notify', ...[
                'type'    => 'error',
                'message' => 'Cannot request revoke — a consultation is already linked to this clearance.'.\App\Services\ClearanceRevoker::refundHint(),
            ]);
            $this->cancelRevokeRequest();
            return;
        }

        $revokeLog = ClearanceRevokeLog::create([
            'clearance_id' => $clearance->id,
            'status'       => ClearanceRevokeLog::STATUS_PENDING,
            'requested_by' => Auth::id(),
            'reason'       => $this->revokeReason,
            'requested_at' => now(),
        ]);

        AuditTrail::record('clearance.revoke_requested', "Revoke requested for clearance #{$clearance->id} ({$this->requestingRevokeName}): {$this->revokeReason}", $clearance, [], [], $clearance->patient_id);

        // Plans without approvals: the revoke, and the refund of its fee, happen at once.
        if (!\App\Services\LicenseService::has(\App\Support\Feature::APPROVALS)) {
            $result = app(\App\Services\ClearanceRevoker::class)->approve($revokeLog->fresh('clearance'), atOnce: true);
            $this->cancelRevokeRequest();
            $this->dispatch('notify', ...['type' => $result['ok'] ? 'success' : 'error', 'message' => $result['message']]);
            return;
        }

        NotificationService::sendToRoles(
            ['Manager', 'Super Admin'],
            'clearance_revoke_requested',
            'Clearance Revoke Request',
            Auth::user()->name . " requested revoke of clearance for {$this->requestingRevokeName}.",
            'fas fa-undo',
            'text-warning',
            route('admin.clearance-revoke-approvals'),
            null,
            Auth::id()
        );
        app(\App\Services\OwnerAlerts::class)->revokeRequested($revokeLog, (string) $this->requestingRevokeName);

        $name = $this->requestingRevokeName;
        $this->cancelRevokeRequest();
        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => "Revoke request for {$name} submitted. Awaiting manager approval.",
        ]);
    }

    public function cancelRevokeRequest(): void
    {
        $this->requestingRevokeId   = null;
        $this->requestingRevokeName = '';
        $this->revokeReason         = '';
        $this->resetErrorBag('revokeReason');
        $this->dispatch('hide-revokeRequestModal');
    }

    /** A clearance takes at most this many services. */
    private const MAX_SERVICES = 15;

    /** @param list<int>|null $ids only these */
    private function clearanceServices(?array $ids = null)
    {
        return Product::when($ids !== null, fn ($q) => $q->whereKey($ids))->whereHas('category', function ($q) {
            $q->where('name', 'like', '%service%')
              ->orWhere('type', 'service');
        })->orderBy('name')->get();
    }

    // ---------------------------------------------------------------
    // Render
    // ---------------------------------------------------------------
    public function render()
    {
        if (!\App\Support\Access\Access::can('clearance.manage', 'pos.sell')) {
            return redirect()->route('dashboard');
        }

        $today = now()->toDateString();

        // Stats (always based on today)
        $pendingCount   = Patient::whereDoesntHave('clearances', fn($q) => $q->where('clearance_date', $today))->count();
        $clearedToday   = CashierPatientClearance::where('clearance_date', $today)->count();
        $paidToday      = CashierPatientClearance::where('clearance_date', $today)->where('payment_status', 'Paid')->count();
        $unpaidToday    = CashierPatientClearance::where('clearance_date', $today)->where('payment_status', 'Unpaid')->count();

        // Pending tab
        $patients = Patient::query()
            ->when($this->searchTerm, function ($q) {
                $s = '%' . $this->searchTerm . '%';
                $q->where(fn($inner) => $inner
                    ->where('name', 'like', $s)
                    ->orWhere('pxnumber', 'like', $s)
                    ->orWhere('contact', 'like', $s)
                    ->orWhere('occupation', 'like', $s)
                );
            })
            ->whereDoesntHave('clearances', fn($q) => $q->where('clearance_date', $today))
            ->with('insurer:id,name,active')
            ->latest()
            ->paginate(10, ['*'], 'pending_page');

        // Cleared tab
        $from = $this->dateFrom ?: $today;
        $to   = $this->dateTo   ?: $today;
        if ($from > $to) $to = $from; // guard against inverted range

        $services = $this->clearanceServices();

        $clearances = CashierPatientClearance::with(['patient.insurer', 'patient.latestInsuranceClaim', 'user', 'service', 'sale.items.product', 'pendingRevokeLog',
                'consultation' => fn ($query) => $query->withCount('outsidePrescriptions'), 'consultation.refraction:id,consultation_id'])
            ->whereDateIndexed('clearance_date', '>=', $from)
            ->whereDateIndexed('clearance_date', '<=', $to)
            ->when($this->statusFilter, fn($q) => $q->where('payment_status', $this->statusFilter))
            ->when($this->genderFilter, fn($q) => $q->whereHas('patient', fn($p) => $p->where('gender', $this->genderFilter)))
            ->when($this->clearedSearch, fn($q) => $q->whereHas('patient', fn($p) =>
                $p->where('name', 'like', '%' . $this->clearedSearch . '%')
                  ->orWhere('pxnumber', 'like', '%' . $this->clearedSearch . '%')
            ))
            ->latest()
            ->paginate(10, ['*'], 'cleared_page');

        $reconciliation = PaymentTransaction::query()
            ->selectRaw('payment_method, COUNT(*) AS transaction_count, SUM(amount) AS total_amount')
            ->whereDateIndexed('created_at', $today)
            ->whereHas('sale', fn ($query) => $query->where('is_refunded', false))
            ->groupBy('payment_method')
            ->orderBy('payment_method')
            ->get();
        $reconciliationTotal = (float) $reconciliation->sum('total_amount');

        // Patients on this page who already have vitals today, so the button reads "edit" rather than "add".
        $vitalsEnabled = $this->vitalsEnabled();
        $vitalsDone = $vitalsEnabled
            ? \App\Models\Vital::whereIn('patient_id', $patients->pluck('id'))
                ->whereDate('recorded_at', $today)->pluck('patient_id')->all()
            : [];

        return view('livewire.cashier.cashier-patient-clearance-component', compact(
            'patients', 'clearances', 'services',
            'pendingCount', 'clearedToday', 'paidToday', 'unpaidToday',
            'reconciliation', 'reconciliationTotal'
        ) + ['alertsEnabled' => $alertsEnabled = \App\Support\Clinical\PatientAlerts::enabled(),
            'alertCounts' => $alertsEnabled ? \App\Models\PatientAlert::active()->whereIn('patient_id', $patients->pluck('id'))
                ->selectRaw("patient_id, COUNT(*) AS n, SUM(level = 'critical') AS critical")->groupBy('patient_id')->get()->keyBy('patient_id') : collect(),
            'alertsAtClearance' => $alertsEnabled && \App\Support\Clinical\PatientAlerts::frontDeskSees(),
        ] + ['visitReceipts' => PatientVisits::enabled(), 'waReceipts' => \App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled() && \App\Support\Access\Access::can('pos.sell'), 'vitalsEnabled' => $vitalsEnabled, 'vitalsDone' => $vitalsDone, 'canPrintRx' => \App\Support\Access\Access::can('rx.print')])->layout('layouts.clinic', ['menu' => 'reception']);
    }
}
