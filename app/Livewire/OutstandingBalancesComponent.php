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

        $result = DB::transaction(function () use ($saleId, $amount) {
            // A glasses order keeps its own paid amount: lock it first (same order as the optical
            // desk takes its payments) so both screens show the same balance afterwards.
            $lensOrder = LensOrder::withoutGlobalScope('branch')->where('sale_id', $saleId)
                ->whereNotIn('status', ['Quotation', 'Cancelled'])->lockForUpdate()->first();

            // Serialize collections for the same sale. Once this lock is
            // acquired, re-read and validate against the latest committed
            // amount_paid value before recording another payment.
            $sale = $this->sales(true)->with('items.product')
                ->whereKey($saleId)
                ->lockForUpdate()
                ->firstOrFail();

            $existingPayment = PaymentTransaction::withoutGlobalScope('branch')->where(
                    'idempotency_key',
                    $this->paymentIdempotencyKey
                )
                ->where('sale_id', $sale->id)
                ->first();

            if ($existingPayment) {
                return [
                    'sale_id' => $sale->id,
                    'fully_paid' => $sale->payment_status === 'paid',
                    'amount' => (float) $existingPayment->amount,
                    'duplicate' => true,
                ];
            }

            $oldAmountPaid = (float) $sale->amount_paid;
            $oldPaymentStatus = $sale->payment_status;
            $balance = $sale->remaining_balance; // the patient's part only; the insurer pays the rest

            if ($amount > $balance || $balance <= 0) {
                throw ValidationException::withMessages([
                    'collectAmount' => 'Amount exceeds remaining balance of '
                        . currency() . ' ' . number_format($balance, 2),
                ]);
            }

            PaymentTransaction::create([
                'sale_id' => $sale->id,
                'idempotency_key' => $this->paymentIdempotencyKey,
                'amount' => $amount,
                'payment_method' => $this->paymentMethod,
                'notes' => $this->paymentNotes ?: null,
                'collected_by' => Auth::id(),
            ]);

            $newAmountPaid = round($oldAmountPaid + $amount, 2);
            $fullyPaid = $newAmountPaid >= $sale->patient_share;

            // Only lines still on hold are released; lines already handed over (a bill the
            // insurer later refused, say) keep their quantity and price.
            $heldItems = $sale->items->filter(fn ($item) => (int) $item->prescribed_quantity > (int) $item->dispensed_quantity);

            $sale->update([
                'amount_paid' => $newAmountPaid,
                'payment_status' => $fullyPaid ? 'paid' : 'partial',
                'profit' => $fullyPaid && $heldItems->isNotEmpty() ? $this->recalculateProfit($sale) : $sale->profit,
            ]);

            if ($lensOrder) {
                $lensOrder->paid_amount = round((float) $lensOrder->paid_amount + $amount, 2);
                $lensOrder->save();
            }

            // Glasses bills have no clinic cart lines (their product ids are optical ones).
            if ($fullyPaid && ! $lensOrder) {
                foreach ($heldItems as $item) {
                    $item->update([
                        'dispensed_quantity' => $item->prescribed_quantity,
                        'subtotal' => (float) $item->subtotal > 0 ? $item->subtotal : round((int) $item->prescribed_quantity * (float) $item->selling_price, 2),
                    ]);
                }

                $cartIds = $sale->items->pluck('cart_id')->filter()->unique()->values();

                if ($cartIds->isNotEmpty()) {
                    Cart::withoutGlobalScope('branch')->whereIn('id', $cartIds)
                        ->where('is_dispensed', false)
                        ->update([
                            'purchased' => true,
                            'is_dispensed' => true,
                            'dispensed_at' => now(),
                            'dispensed_by' => Auth::id(),
                            'status' => 'completed',
                        ]);
                } elseif ($sale->patient_id) {
                    $productIds = $sale->items->pluck('product_id')->filter()->unique()->values();

                    Cart::withoutGlobalScope('branch')->where('patient_id', $sale->patient_id)
                        ->whereIn('product_id', $productIds)
                        ->where('purchased', true)
                        ->where('is_dispensed', false)
                        ->update([
                            'is_dispensed' => true,
                            'dispensed_at' => now(),
                            'dispensed_by' => Auth::id(),
                            'status' => 'completed',
                        ]);
                }
            }

            AuditTrail::record(
                $fullyPaid ? 'payment.completed' : 'payment.updated',
                ($fullyPaid ? 'Completed balance payment' : 'Collected part payment') . ' for sale ' . $sale->transaction_id,
                $sale,
                ['amount_paid' => $oldAmountPaid, 'payment_status' => $oldPaymentStatus],
                ['amount_paid' => $newAmountPaid, 'payment_status' => $fullyPaid ? 'paid' : 'partial', 'amount_collected' => $amount],
                $sale->patient_id
            );

            // Only when both are known: a single install (no branch context) has no other branch.
            $here = app(\App\Support\Tenancy\TenantContext::class)->branchId();
            $elsewhere = $here && $sale->branch_id && (int) $sale->branch_id !== (int) $here;
            if ($elsewhere) {
                AuditTrail::record('payment.other_branch', 'Took '.currency().' '.number_format($amount, 2).' here for sale '.$sale->transaction_id.' billed at '
                    .(\App\Models\Branch::withoutGlobalScopes()->whereKey($sale->branch_id)->value('name') ?? 'another branch'), $sale, [], ['amount' => $amount], $sale->patient_id);
            }

            if ($lensOrder) {
                // Special-order lenses are reported to the owner once the job is paid for.
                app(\App\Services\OpticalLensAvailabilityService::class)->reportSpecialOrder($lensOrder);
            }

            return [
                'sale_id' => $sale->id,
                'fully_paid' => $fullyPaid,
                'amount' => $amount,
                'duplicate' => false,
                'elsewhere' => $elsewhere,
                'optical' => $sale->business_line === 'optical',
            ];
        });

        $this->closeModal();
        $this->dispatch('notify', ...[
            'type' => $result['duplicate'] ? 'info' : 'success',
            'message' => 'Payment of ' . currency() . ' ' . number_format($result['amount'], 2)
                . ($result['duplicate'] ? ' was already recorded.' : ' recorded successfully.'),
        ]);

        // A bill of another branch: print its till receipt here (its visit receipt belongs to that branch).
        // A glasses bill has no visit receipt (that is the clinic's), so it prints its own till receipt.
        if ($result['fully_paid'] && (! empty($result['elsewhere']) || ! empty($result['optical']))) {
            $this->dispatch('print-released-receipt', ...['url' => route('cashier.receipt.show', $result['sale_id'])]);
        } elseif ($result['fully_paid']) {
            // With one receipt per visit, settling the balance prints the visit's final receipt.
            $this->dispatch('print-released-receipt', ...[
                'url' => PatientVisits::enabled()
                    ? route('cashier.visit-receipt.sale', $result['sale_id'])
                    : route('cashier.receipt.show', $result['sale_id']),
            ]);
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

    private function recalculateProfit(Sales $sale): float
    {
        $grossProfit = (float) $sale->items->sum(function ($item) {
            $cost = $item->unit_cost ?? $item->product->cost_price ?? 0; // cost when sold
            $quantity = max((int) $item->prescribed_quantity, (int) $item->dispensed_quantity);

            return ((float) $item->selling_price - (float) $cost) * $quantity;
        });
        // Insurer shortfalls the clinic wrote off already came off the bill.
        $writtenOff = (float) \App\Models\SaleAdjustment::where('sale_id', $sale->id)->where('type', 'insurance_write_off')->sum('amount');

        return max(0, $grossProfit - (float) $sale->discount_amount - $writtenOff);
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
