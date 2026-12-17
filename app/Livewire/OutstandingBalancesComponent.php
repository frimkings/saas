<?php

namespace App\Livewire;

use App\Models\PaymentTransaction;
use App\Models\AuditTrail;
use App\Models\Cart;
use App\Models\LensOrder;
use App\Models\Sales;
use App\Services\Visits\PatientVisits;
use App\Support\PaymentMethods;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

class OutstandingBalancesComponent extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    public $searchQuery = '';
    /** 21 Nov 2026: a patient can pay a bill from any branch here. The bill stays at its branch; the cash is this branch's. */
    public bool $allBranches = false;
    public $perPage = 15;

    public $showModal = false;
    public $selectedSaleId = null;
    public $collectAmount = '';
    public $paymentMethod = 'cash';
    public $paymentNotes = '';
    public $paymentIdempotencyKey;

    // Payment history modal
    public $showHistoryModal = false;
    public $historyForSaleId = null;

    protected function rules(): array
    {
        return [
            'collectAmount' => 'required|numeric|min:0.01',
            'paymentMethod' => ['required', \Illuminate\Validation\Rule::in(PaymentMethods::keys(PaymentMethods::CLINIC))],
        ];
    }

    public function mount()
    {
        abort_unless(\App\Support\Access\Access::allows(auth()->user(), 'balances.view'), 403);
        $this->rotatePaymentIdempotencyKey();
    }

    /** Bills of this branch, or of every branch of the clinic when "All branches" is on (payments always: any branch). */
    private function sales(bool $anyBranch = false)
    {
        return $anyBranch || $this->allBranches ? Sales::withoutGlobalScope('branch') : Sales::query();
    }

    public function updatedAllBranches(): void
    {
        $this->resetPage();
    }

    /** Whether the clinic has more than one branch (the switch shows only then). */
    public function getHasBranchesProperty(): bool
    {
        $clinicId = app(\App\Support\Tenancy\TenantContext::class)->clinicId();

        return $clinicId && \App\Models\Branch::withoutGlobalScopes()->where('clinic_id', $clinicId)->where('is_active', true)->count() > 1;
    }

    public function getBalancesProperty()
    {
        return $this->sales()->with(['patient', 'user', 'items.product', 'branch:id,name'])
            ->where('payment_status', 'partial')
            ->when($this->searchQuery, fn ($q) =>
                $q->where(fn ($s) =>
                    $s->where('transaction_id', 'like', '%' . $this->searchQuery . '%')
                        ->orWhereHas('patient', fn ($p) =>
                            $p->where('name', 'like', '%' . $this->searchQuery . '%')
                                ->orWhere('pxnumber', 'like', '%' . $this->searchQuery . '%')
                        )
                )
            )
            ->latest()
            ->paginate($this->perPage);
    }

    public function getSelectedSaleProperty()
    {
        if (!$this->selectedSaleId) {
            return null;
        }

        return $this->sales(true)->with(['patient', 'items.product', 'paymentTransactions.collectedBy', 'branch:id,name'])
            ->find($this->selectedSaleId);
    }

    public function getHistoryForSaleProperty()
    {
        if (!$this->historyForSaleId) {
            return null;
        }

        return $this->sales(true)->with(['patient', 'paymentTransactions.collectedBy', 'paymentTransactions.branch:id,name'])
            ->find($this->historyForSaleId);
    }

    public function openHistory(int $saleId): void
    {
        $this->historyForSaleId = $saleId;
        $this->showHistoryModal = true;
    }

    public function closeHistoryModal(): void
    {
        $this->showHistoryModal = false;
        $this->historyForSaleId = null;
    }

    public function switchToCollectFromHistory(): void
    {
        $id = $this->historyForSaleId;
        $this->closeHistoryModal();
        $this->openCollect($id);
    }

    public function openCollect($saleId): void
    {
        $sale = $this->sales(true)->where('payment_status', 'partial')->findOrFail($saleId);
        $balance = $sale->remaining_balance;

        $this->selectedSaleId = $sale->id;
        $this->collectAmount = number_format($balance, 2, '.', '');
        $this->paymentMethod = PaymentMethods::first(PaymentMethods::CLINIC);
        $this->paymentNotes = '';
        $this->rotatePaymentIdempotencyKey();
        $this->resetErrorBag();
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->selectedSaleId = null;
        $this->collectAmount = '';
        $this->paymentNotes = '';
        $this->rotatePaymentIdempotencyKey();
        $this->resetErrorBag();
    }

    public function collectPayment(): void
    {
        $this->validate();

        $amount = (float) $this->collectAmount;
        $saleId = (int) $this->selectedSaleId;
        $this->ensurePaymentIdempotencyKey();

        $result = app(\App\Services\Finance\BalanceCollectionService::class)->collect($saleId, $amount, (string) $this->paymentMethod, $this->paymentNotes ?: null, (string) $this->paymentIdempotencyKey);

        $this->closeModal();
        $this->dispatch('notify', ...[
            'type' => $result['duplicate'] ? 'info' : 'success',
            'message' => 'Payment of ' . currency() . ' ' . number_format($result['amount'], 2)
                . ($result['duplicate'] ? ' was already recorded.' : ' recorded successfully.'),
        ]);

        if ($url = \App\Services\Finance\BalanceCollectionService::receiptUrl($result)) {
            $this->dispatch('print-released-receipt', ...['url' => $url]);
        }
    }

    private function ensurePaymentIdempotencyKey(): void
    {
        if (
            !is_string($this->paymentIdempotencyKey) ||
            !preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                $this->paymentIdempotencyKey
            )
        ) {
            $this->rotatePaymentIdempotencyKey();
        }
    }

    private function rotatePaymentIdempotencyKey(): void
    {
        $this->paymentIdempotencyKey = (string) Str::uuid();
    }

    public function updatedSearchQuery(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $summary = $this->sales()->where('payment_status', 'partial')
            ->selectRaw('COUNT(*) as held_orders')
            ->selectRaw('COALESCE(SUM(' . Sales::PATIENT_BALANCE_SQL . '), 0) as total_balance')
            ->selectRaw('COALESCE(SUM(amount_paid), 0) as deposits_collected')
            ->first();

        return view('livewire.outstanding-balances', [
            'balances'       => $this->balances,
            'selectedSale'   => $this->selectedSale,
            'historyForSale' => $this->historyForSale,
            'hasBranches' => $this->hasBranches,
            'currentBranchId' => app(\App\Support\Tenancy\TenantContext::class)->branchId(),
            'heldOrders' => (int) ($summary->held_orders ?? 0),
            'totalBalance' => (float) ($summary->total_balance ?? 0),
            'depositsCollected' => (float) ($summary->deposits_collected ?? 0),
        ])->layout('layouts.clinic', ['menu' => 'reception']);
    }
}
