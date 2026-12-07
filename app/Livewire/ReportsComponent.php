<?php

namespace App\Livewire;

use App\Models\AuditTrail;
use App\Models\Insurer;
use App\Models\InsurerPayment;
use App\Models\SaleAdjustment;
use App\Models\PaymentTransaction;
use App\Models\RefundLog;
use App\Models\Sales;
use App\Models\SaleItem;
use App\Services\NotificationService;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Livewire\WithPagination;

class ReportsComponent extends Component
{
    use WithPagination;

    /* Filters */
    public $fromDate;
    public $toDate;
    /** Plans with Feature::SALES_REPORTS_MONTH but not Feature::SALES_REPORTS see this month only. */
    #[\Livewire\Attributes\Locked]
    public bool $monthOnly = false;
    public $searchQuery = '';
    /** '' the open branch, 'all', or a branch id: owners of more than one branch (App\Support\BranchView). */
    #[\Livewire\Attributes\Url(as: 'branch')]
    public string $branchView = '';
    public $perPage = 25;
    public $showRefunded = false;
    public string $refundMode = 'exclude'; // exclude | include | only (the 'trash' tab)
    public $activeTab = 'today'; // today, week, month, range, history, trash

    /* Analytics view */
    public $analyticsView = 'overview'; // overview, items, categories, transactions

    /* Chart */
    public $chartPeriod = 'daily';

    /* Payment status filter */
    public $paymentStatus = '';
    public $purchaseType = '';
    public $insuranceFilter = ''; // '' | insured | uninsured

    /* Refund */
    public $refundReason = '';
    public $refundingSale = null;

    /* View Items */
    public $viewingSale = null;

    /* Refund Details */
    public $viewingRefundSale = null;

    protected $paginationTheme = 'tailwind';

    protected $rules = [
        'refundReason' => 'required|string|min:10|max:500',
    ];

    /* ---------------- MOUNT ---------------- */

    public function mount()
    {
        $user = auth()->user();
        abort_unless(\App\Support\Access\Access::allows($user, 'reports.sales'), 403);
        $full = \App\Services\LicenseService::has(\App\Support\Feature::SALES_REPORTS);
        abort_unless($full || \App\Services\LicenseService::has(\App\Support\Feature::SALES_REPORTS_MONTH), 403);
        $this->monthOnly = !$full;
        AuditTrail::record('report.accessed', 'Accessed sales reports page');
        $this->setDateRangeForTab('today');
    }

    /* ---------------- TAB SWITCHING ---------------- */

    public function switchTab($tab)
    {
        $this->activeTab = $tab;
        $this->setDateRangeForTab($tab);
        $this->keepToThisMonth();
        $this->resetPage();

        $this->dispatchChart();
    }

    public function switchAnalyticsView($view)
    {
        $this->analyticsView = $view;
        if ($view === 'overview') {
            $this->dispatchChart();
        }
    }

    public function loadChart(): void
    {
        $this->dispatchChart();
    }

    protected function setDateRangeForTab($tab)
    {
        switch ($tab) {
            case 'today':
                $this->fromDate = now()->format('Y-m-d');
                $this->toDate   = now()->format('Y-m-d');
                break;

            case 'week':
                $this->fromDate = now()->startOfWeek()->format('Y-m-d');
                $this->toDate   = now()->endOfWeek()->format('Y-m-d');
                break;

            case 'month':
                $this->fromDate = now()->startOfMonth()->format('Y-m-d');
                $this->toDate   = now()->endOfMonth()->format('Y-m-d');
                break;

            case 'range':
                if (!$this->fromDate) {
                    $this->fromDate = now()->subDays(30)->format('Y-m-d');
                }
                if (!$this->toDate) {
                    $this->toDate = now()->format('Y-m-d');
                }
                break;

            case 'history':
                $this->fromDate = now()->subYear()->format('Y-m-d');
                $this->toDate   = now()->format('Y-m-d');
                break;

            case 'trash':
                $this->fromDate  = now()->subYears(5)->format('Y-m-d');
                $this->toDate    = now()->format('Y-m-d');
                $this->showRefunded = true;
                break;
        }
    }

    /** This month so far (the only period on month-only plans). */
    public function showThisMonth(): void
    {
        $this->fromDate = now()->startOfMonth()->format('Y-m-d');
        $this->toDate = now()->format('Y-m-d');
        $this->activeTab = 'range';
        $this->resetPage();
        $this->dispatchChart();
    }

    /** On month-only plans, dates outside this month are pulled back into it. */
    protected function keepToThisMonth(): void
    {
        if (!$this->monthOnly) return;
        $first = now()->startOfMonth()->format('Y-m-d');
        $today = now()->format('Y-m-d');
        $this->fromDate = min(max((string) $this->fromDate ?: $first, $first), $today);
        $this->toDate = max(min((string) $this->toDate ?: $today, $today), $this->fromDate);
    }

    /** The period picker sets the dates; "today" keeps its own chart window, anything else is a custom range. */
    protected function syncTabWithDates(): void
    {
        if ($this->activeTab === 'trash') {
            return;
        }
        $today = now()->format('Y-m-d');
        $this->activeTab = ($this->fromDate === $today && $this->toDate === $today) ? 'today' : 'range';
    }

    /** The Refunds filter: leave refunds out, include them, or show refunded transactions only. */
    public function updatedRefundMode($mode): void
    {
        $mode = in_array($mode, ['exclude', 'include', 'only'], true) ? $mode : 'exclude';
        $this->refundMode = $mode;

        if ($mode === 'only') {
            $this->switchTab('trash');
            return;
        }

        $this->showRefunded = $mode === 'include';
        if ($this->activeTab === 'trash') {
            $this->switchTab('today');
            return;
        }
        $this->resetPage();
        $this->dispatchChart();
    }

    /* ---------------- UPDATED LISTENERS ---------------- */

    public function updatedFromDate()
    {
        if ($this->fromDate > $this->toDate) {
            $this->toDate = $this->fromDate;
        }
        $this->keepToThisMonth();
        $this->syncTabWithDates();
        $this->resetPage();
        $this->dispatchChart();
    }

    public function updatedToDate()
    {
        if ($this->toDate < $this->fromDate) {
            $this->fromDate = $this->toDate;
        }
        $this->keepToThisMonth();
        $this->syncTabWithDates();
        $this->resetPage();
        $this->dispatchChart();
    }

    public function updatedBranchView(): void
    {
        if (\App\Support\BranchView::ids($this->branchView) === null) $this->branchView = '';
        $this->resetPage();
        $this->dispatchChart();
    }

    public function updatedSearchQuery()
    {
        $this->resetPage();
    }

    public function updatedPerPage()
    {
        $this->resetPage();
    }

    public function updatedShowRefunded()
    {
        $this->resetPage();
        $this->dispatchChart();
    }

    public function updatedPaymentStatus()
    {
        $this->resetPage();
    }

    public function updatedInsuranceFilter()
    {
        if (!in_array($this->insuranceFilter, ['', 'insured', 'uninsured'], true)) {
            $this->insuranceFilter = '';
        }
        $this->resetPage();
        $this->dispatchChart();
    }

    public function updatedPurchaseType()
    {
        if (!in_array($this->purchaseType, ['', 'patient', 'direct'], true)) {
            $this->purchaseType = '';
        }
        $this->resetPage();
        $this->dispatchChart();
    }

    /* ---------------- BASE QUERY ---------------- */

    /** Every figure on the page starts here, so cards, chart and exports agree. Dates default to the picked period. */
    protected function salesBaseQuery($from = null, $to = null)
    {
        $from = $from ?? $this->fromDate . ' 00:00:00';
        $to   = $to   ?? $this->toDate   . ' 23:59:59';

        // Old balances from the previous software are not sales of their date; they have their own panel.
        return \App\Support\BranchView::apply(Sales::query(), $this->branchView)->where('business_line', 'clinic')->madeHere()
            ->when($this->activeTab === 'trash', function ($q) {
                $q->where('is_refunded', true);
            }, function ($q) {
                if (!$this->showRefunded) {
                    $q->where('is_refunded', false);
                }
            })
            ->whereBetween('created_at', [$from, $to])
            ->when($this->searchQuery, function ($q) {
                $q->where(function ($query) {
                    $query->where('transaction_id', 'like', '%' . $this->searchQuery . '%')
                          ->orWhere('customer_name', 'like', '%' . $this->searchQuery . '%')
                          ->orWhereHas('patient', fn ($p) =>
                              $p->where('name', 'like', '%' . $this->searchQuery . '%')
                          );
                });
            })
            ->when($this->purchaseType === 'patient', fn ($q) => $q->whereNotNull('patient_id'))
            ->when($this->purchaseType === 'direct', fn ($q) => $q->whereNull('patient_id'))
            ->when($this->paymentStatus, fn ($q) => $q->where('payment_status', $this->paymentStatus))
            ->when($this->insuranceFilter === 'insured', fn ($q) => $q->where('insurer_amount', '>', 0))
            ->when($this->insuranceFilter === 'uninsured', fn ($q) => $q->where('insurer_amount', '<=', 0));
    }

    protected function salesQuery()
    {
        return $this->salesBaseQuery()->with('items.product', 'patient', 'user');
    }

    private function constrainJoinedSales($query)
    {
        $query->where('sales.business_line', 'clinic');
        $context = app(\App\Support\Tenancy\TenantContext::class);
        if ($context->clinicId() !== null) {
            $query->where('sales.clinic_id', $context->clinicId());
        }
        if ($ids = \App\Support\BranchView::ids($this->branchView)) {
            $query->withoutGlobalScope('branch')->whereIn('sales.branch_id', $ids);
        } elseif ($context->branchId() !== null) {
            $query->where('sales.branch_id', $context->branchId());
        }

        return $query;
    }

    /* ---------------- SUMMARY ---------------- */

    public function getSummaryProperty()
    {
        return Cache::remember($this->summaryCacheKey(), now()->addMinutes(5), fn () =>
            $this->summaryFor($this->fromDate, $this->toDate) + ['computed_at' => now()->format('H:i')]);
    }

    /** The same figures for the period just before this one, for the "vs previous" line on each card. */
    public function getPreviousSummaryProperty(): ?array
    {
        $previous = $this->previousPeriod();
        if (!$previous) {
            return null;
        }

        return Cache::remember($this->summaryCacheKey('prev'), now()->addMinutes(5), fn () =>
            $this->summaryFor($previous[0], $previous[1]) + ['label' => $previous[2]]);
    }

    /** [from, to, label] for the period before the picked one; whole months compare with the month before. */
    public function previousPeriod(): ?array
    {
        if ($this->activeTab === 'trash' || !$this->fromDate || !$this->toDate) {
            return null;
        }
        $from = Carbon::parse($this->fromDate)->startOfDay();
        $to   = Carbon::parse($this->toDate)->startOfDay();
        $days = (int) $from->diffInDays($to) + 1;

        if ($from->isSameDay($from->copy()->startOfMonth()) && $to->isSameDay($to->copy()->endOfMonth())) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;
            $prevFrom = $from->copy()->subMonthsNoOverflow($months);
            $prevTo   = $from->copy()->subDay();
            $label = $months === 1 ? 'vs ' . $prevFrom->format('M') : 'vs previous ' . $months . ' months';
        } else {
            $prevTo   = $from->copy()->subDay();
            $prevFrom = $prevTo->copy()->subDays($days - 1);
            $label = match (true) {
                $days === 1 && $from->isToday() => 'vs yesterday',
                $days === 1 => 'vs day before',
                $days === 7 => 'vs previous week',
                default => 'vs previous ' . $days . ' days',
            };
        }

        return [$prevFrom->format('Y-m-d'), $prevTo->format('Y-m-d'), $label];
    }

    protected function summaryFor(string $from, string $to): array
    {
        $base = fn () => $this->salesBaseQuery($from . ' 00:00:00', $to . ' 23:59:59');

        // Bills count at what was charged; insurer shortfalls written off are a cost, as in the income statement.
        $agg = $base()
            ->selectRaw('
                COUNT(*) as count,
                COALESCE(SUM(' . Sales::BILLED_SQL . '), 0) as total_sales,
                COALESCE(SUM(profit), 0)       as profit,
                COALESCE(AVG(' . Sales::BILLED_SQL . '), 0) as avg_transaction
            ')
            ->first();

        $costOfSales = $this->constrainJoinedSales(SaleItem::join('sales', 'sale_items.sale_id', '=', 'sales.id'))
            ->join('products', function ($join) {
                $join->on('sale_items.product_id', '=', 'products.id')
                    ->on('sale_items.clinic_id', '=', 'products.clinic_id');
            })
            ->whereIn('sale_items.sale_id', $base()->select('sales.id'))
            ->whereNull('sale_items.deleted_at')
            ->whereNull('sales.deleted_at')
            ->sum(DB::raw('sale_items.dispensed_quantity * COALESCE(sale_items.unit_cost, products.cost_price, 0)'));

        $count      = (int) $agg->count;
        $totalSales = (float) $agg->total_sales;
        $cost       = (float) $costOfSales;
        $gross      = $totalSales - $cost;

        return [
            'count'           => $count,
            'total_sales'     => $totalSales,
            'cost_of_sales'   => $cost,
            'gross_profit'    => $gross,
            'profit'          => (float) $agg->profit,
            'avg_transaction' => (float) $agg->avg_transaction,
            'margin'          => $totalSales > 0 ? ($gross / $totalSales) * 100 : 0,
        ];
    }

    /* ---------------- INSURANCE ---------------- */

    /**
     * Insurer figures for the period, or null for a clinic that has never used insurance.
     * Billed: what the bills in view first asked of insurers (Net Revenue already includes it),
     * including what they later did not pay; moved to patients is the part of that the patients now owe.
     * Received / written off: insurer payments and shortfalls written off in the dates.
     * Owed now: what insurers still owe on every insured bill, whatever its date.
     */
    public function getInsuranceSummaryProperty(): ?array
    {
        $billed = round((float) $this->salesBaseQuery()->sum(DB::raw(Sales::INSURER_BILLED_SQL)), 2);
        if ($billed <= 0 && !Insurer::exists()) {
            return null;
        }

        $range = [$this->fromDate . ' 00:00:00', $this->toDate . ' 23:59:59'];

        return [
            'billed'     => $billed,
            'patient'    => round((float) $this->summary['total_sales'] - $billed, 2),
            'toPatients' => round((float) $this->salesBaseQuery()->sum(DB::raw(Sales::MOVED_TO_PATIENT_SQL)), 2),
            'received'   => round((float) InsurerPayment::whereBetween('paid_on', [$this->fromDate, $this->toDate])->sum('amount'), 2),
            'writtenOff' => round((float) SaleAdjustment::where('type', 'insurance_write_off')->whereBetween('created_at', $range)->sum('amount'), 2),
            'owedNow'    => round((float) \App\Support\BranchView::apply(Sales::query(), $this->branchView)->awaitingInsurer()->sum(DB::raw(Sales::INSURER_OWED_SQL))
                + \App\Support\OldBalances::insurerOwed(\App\Support\BranchView::apply(\App\Models\InsuranceClaim::query(), $this->branchView)), 2),
            // Of that, invoices brought in from the previous software (no Nexus bill behind them).
            'owedOld'    => \App\Support\OldBalances::insurerOwed(\App\Support\BranchView::apply(\App\Models\InsuranceClaim::query(), $this->branchView)),
        ];
    }

    /* ---------------- OLD BALANCES COLLECTED ---------------- */

    /**
     * Balances brought in from the previous software that were paid in the picked dates (4 Dec 2026). Their
     * bills keep the old invoice date, so they are not in this period's sales list or Net Revenue; the money
     * is, here and in the cash reports, on the day it was taken. Null when nothing was collected and none is owed.
     */
    public function getOldBalancesProperty(): ?array
    {
        if ($this->activeTab === 'trash' || $this->purchaseType === 'direct') {
            return null;
        }
        $anyBranch = \App\Support\BranchView::ids($this->branchView) !== null;
        $onOldBalance = function ($q) use ($anyBranch) {
            if ($anyBranch) $q->withoutGlobalScope('branch');
            $q->oldBalances()->where('business_line', 'clinic');
        };

        $payments = \App\Support\BranchView::apply(PaymentTransaction::query(), $this->branchView)
            ->whereBetween('created_at', [$this->fromDate . ' 00:00:00', $this->toDate . ' 23:59:59'])
            ->whereHas('sale', $onOldBalance)
            ->with(['sale' => fn ($q) => $q->withoutGlobalScope('branch')->select('id', 'transaction_id', 'patient_id', 'total_amount', 'amount_paid', 'insurer_amount', 'payment_status', 'created_at'),
                'sale.patient:id,name,pxnumber', 'collectedBy:id,name'])
            ->orderByDesc('created_at')
            ->get();

        $owed = \App\Support\OldBalances::owed(\App\Support\BranchView::apply(Sales::query(), $this->branchView)->where('business_line', 'clinic'));

        if ($payments->isEmpty() && $owed <= 0) {
            return null;
        }

        return [
            'collected' => round((float) $payments->sum('amount'), 2),
            'count'     => $payments->count(),
            'payments'  => $payments,
            'owedNow'   => $owed,
        ];
    }

    /* ---------------- SALES BY ITEM ---------------- */

    public function getSalesByItemsProperty()
    {
        return $this->constrainJoinedSales(SaleItem::select(
                'sale_items.product_id',
                DB::raw('SUM(sale_items.dispensed_quantity) as qty_sold'),
                DB::raw('SUM(sale_items.subtotal) as revenue'),
                DB::raw('SUM(sale_items.dispensed_quantity * COALESCE(sale_items.unit_cost, products.cost_price, 0)) as cost_of_sales')
            )
            ->join('products', function ($join) {
                $join->on('sale_items.product_id', '=', 'products.id')
                    ->on('sale_items.clinic_id', '=', 'products.clinic_id');
            })
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id'))
            ->when($this->activeTab === 'trash', function ($q) {
                $q->where('sales.is_refunded', true);
            }, function ($q) {
                if (!$this->showRefunded) {
                    $q->where('sales.is_refunded', false);
                }
            })
            ->whereBetween('sales.created_at', [
                $this->fromDate . ' 00:00:00',
                $this->toDate   . ' 23:59:59',
            ])
            ->when($this->purchaseType === 'patient', fn ($q) => $q->whereNotNull('sales.patient_id'))
            ->when($this->purchaseType === 'direct', fn ($q) => $q->whereNull('sales.patient_id'))
            ->when($this->searchQuery, function ($q) {
                $q->where('products.name', 'like', '%' . $this->searchQuery . '%');
            })
            ->whereNull('sale_items.deleted_at')
            ->whereNull('sales.deleted_at')
            ->groupBy('sale_items.product_id')
            ->with('product')
            ->orderByDesc('revenue')
            ->get()
            ->map(function ($item) {
                $item->gross_profit = $item->revenue - $item->cost_of_sales;
                $item->margin       = $item->revenue > 0
                    ? ($item->gross_profit / $item->revenue) * 100
                    : 0;
                return $item;
            });
    }

    /* ---------------- SALES BY CATEGORY ---------------- */

    public function getSalesByCategoryProperty()
    {
        return $this->constrainJoinedSales(SaleItem::select(
                'categories.id as category_id',
                'categories.name as category_name',
                DB::raw('SUM(sale_items.dispensed_quantity) as qty_sold'),
                DB::raw('SUM(sale_items.subtotal) as revenue'),
                DB::raw('SUM(sale_items.dispensed_quantity * COALESCE(sale_items.unit_cost, products.cost_price, 0)) as cost_of_sales'),
                DB::raw('COUNT(DISTINCT sale_items.sale_id) as transaction_count')
            )
            ->join('products', function ($join) {
                $join->on('sale_items.product_id', '=', 'products.id')
                    ->on('sale_items.clinic_id', '=', 'products.clinic_id');
            })
            ->join('categories', function ($join) {
                $join->on('products.category_id', '=', 'categories.id')
                    ->on('products.clinic_id', '=', 'categories.clinic_id');
            })
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id'))
            ->when($this->activeTab === 'trash', function ($q) {
                $q->where('sales.is_refunded', true);
            }, function ($q) {
                if (!$this->showRefunded) {
                    $q->where('sales.is_refunded', false);
                }
            })
            ->whereBetween('sales.created_at', [
                $this->fromDate . ' 00:00:00',
                $this->toDate   . ' 23:59:59',
            ])
            ->when($this->purchaseType === 'patient', fn ($q) => $q->whereNotNull('sales.patient_id'))
            ->when($this->purchaseType === 'direct', fn ($q) => $q->whereNull('sales.patient_id'))
            ->whereNull('sale_items.deleted_at')
            ->whereNull('sales.deleted_at')
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(function ($item) {
                $item->gross_profit = $item->revenue - $item->cost_of_sales;
                $item->margin       = $item->revenue > 0
                    ? ($item->gross_profit / $item->revenue) * 100
                    : 0;
                return $item;
            });
    }

    /* ---------------- PAYMENT METHODS ---------------- */

    public function getPaymentMethodsProperty()
    {
        $anyBranch = \App\Support\BranchView::ids($this->branchView) !== null;

        return \App\Support\BranchView::apply(PaymentTransaction::query(), $this->branchView)->whereBetween('created_at', [
            $this->fromDate . ' 00:00:00',
            $this->toDate   . ' 23:59:59',
        ])
        ->whereHas('sale', function ($q) use ($anyBranch) {
            if ($anyBranch) $q->withoutGlobalScope('branch');
            $q->when($this->purchaseType === 'patient', fn ($sale) => $sale->whereNotNull('patient_id'))
              ->when($this->purchaseType === 'direct', fn ($sale) => $sale->whereNull('patient_id'));
        })
        ->selectRaw('payment_method, SUM(amount) as total, COUNT(*) as cnt')
        ->groupBy('payment_method')
        ->orderByDesc('total')
        ->get()
        ->map(function ($p) {
            $p->label = \App\Support\PaymentMethods::label($p->payment_method);
            $p->color = \App\Support\PaymentMethods::color($p->payment_method);
            return $p;
        })
        ->when($this->purchaseType !== 'direct', function ($methods) {
            // Money in from insurers for patients' bills, alongside what patients paid at the tills.
            $insurers = \App\Support\BranchView::apply(InsurerPayment::query(), $this->branchView)->whereBetween('paid_on', [$this->fromDate, $this->toDate])
                ->selectRaw('COALESCE(SUM(amount), 0) as total, COUNT(*) as cnt')->first();
            if ((float) $insurers->total <= 0) {
                return $methods;
            }

            return $methods->push((object) [
                'payment_method' => 'insurer',
                'label'          => 'Insurer payments',
                'color'          => '#0d6efd',
                'total'          => (float) $insurers->total,
                'cnt'            => (int) $insurers->cnt,
            ])->sortByDesc('total')->values();
        });
    }

    /* ---------------- TOP PRODUCTS ---------------- */

    public function topProducts($limit = 5)
    {
        $anyBranch = \App\Support\BranchView::ids($this->branchView) !== null;

        return \App\Support\BranchView::apply(SaleItem::query(), $this->branchView)->select(
                'product_id',
                DB::raw('SUM(dispensed_quantity) as qty_sold'),
                DB::raw('SUM(subtotal) as revenue')
            )
            ->whereHas('sale', function ($q) use ($anyBranch) {
                if ($anyBranch) $q->withoutGlobalScope('branch');
                if ($this->activeTab === 'trash') {
                    $q->where('is_refunded', true);
                } else {
                    if (!$this->showRefunded) {
                        $q->where('is_refunded', false);
                    }
                }
                $q->whereBetween('created_at', [
                    $this->fromDate . ' 00:00:00',
                    $this->toDate   . ' 23:59:59',
                ]);
                $q->when($this->purchaseType === 'patient', fn ($sale) => $sale->whereNotNull('patient_id'))
                  ->when($this->purchaseType === 'direct', fn ($sale) => $sale->whereNull('patient_id'));
            })
            ->groupBy('product_id')
            ->with('product')
            ->orderByDesc('qty_sold')
            ->limit($limit)
            ->get();
    }

    /* ---------------- RESET / REFRESH ---------------- */

    public function resetFilters()
    {
        $this->searchQuery   = '';
        $this->showRefunded  = false;
        $this->refundMode    = $this->activeTab === 'trash' ? 'only' : 'exclude';
        $this->paymentStatus = '';
        $this->purchaseType  = '';
        $this->insuranceFilter = '';
        $this->perPage       = 25;
        $this->setDateRangeForTab($this->activeTab);
        $this->keepToThisMonth();
        $this->resetPage();

        $this->dispatchChart();

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => 'Filters reset successfully!',
        ]);
    }

    /** Summary figures are kept for 5 minutes; Refresh drops them so a sale just made shows at once. */
    protected function filterFingerprint(): string
    {
        return $this->activeTab . '|' . $this->fromDate . '|' . $this->toDate . '|' . ($this->showRefunded ? '1' : '0') . '|' .
            $this->paymentStatus . '|' . $this->purchaseType . '|' . $this->insuranceFilter . '|' . $this->searchQuery . '|' . $this->branchView;
    }

    protected function summaryCacheKey(string $which = 'current'): string
    {
        return \App\Support\Tenancy\TenantCache::key('reports_summary_' . $which . '_' . md5(auth()->id() . '|' . $this->filterFingerprint()), true);
    }

    protected function chartCacheKey(): string
    {
        return \App\Support\Tenancy\TenantCache::key('reports_chart_' . md5($this->chartPeriod . '|' . $this->filterFingerprint()), true);
    }

    public function refreshData()
    {
        Cache::forget($this->summaryCacheKey());
        Cache::forget($this->summaryCacheKey('prev'));
        Cache::forget($this->chartCacheKey());
        $this->resetPage();
        $this->dispatchChart();

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => 'Data refreshed successfully!',
        ]);
    }

    /* ---------------- CSV EXPORT ---------------- */

    public function exportCsv()
    {
        $filename = 'sales-report-' . $this->fromDate . '-to-' . $this->toDate . '.csv';
        $query    = $this->salesBaseQuery()->with(['patient:id,name', 'insurer:id,name']);

        return response()->streamDownload(function () use ($query) {
            $f = fopen('php://output', 'w');
            \App\Support\Csv::put($f, ['Transaction ID', 'Customer', 'Purchase Type', 'Date', 'Time', 'Total Amount', 'Insurer', 'Insurer Share', 'Patient Share', 'Amount Paid', 'Patient Balance', 'Payment Status', 'Profit']);
            $query->chunkById(500, function ($chunk) use ($f) {
                foreach ($chunk as $sale) {
                    \App\Support\Csv::put($f, [
                        $sale->transaction_id,
                        $sale->customer_display_name,
                        $sale->patient_id ? 'Patient Purchase' : 'Direct Purchase',
                        $sale->created_at->format('Y-m-d'),
                        $sale->created_at->format('H:i:s'),
                        $sale->total_amount,
                        (float) $sale->insurer_amount > 0 ? ($sale->insurer?->name ?? 'Insurer') : '',
                        $sale->insurer_amount,
                        number_format($sale->patient_share, 2, '.', ''),
                        $sale->amount_paid,
                        number_format($sale->remaining_balance, 2, '.', ''),
                        $sale->payment_status,
                        $sale->profit,
                    ]);
                }
            });
            fclose($f);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /* ---------------- CHART ENGINE ---------------- */

    public function updatedChartPeriod()
    {
        if (!in_array($this->chartPeriod, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            $this->chartPeriod = 'daily';
        }
        $this->dispatchChart();
    }

    protected function buildChartPayload(): array
    {
        if (!in_array($this->chartPeriod, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            $this->chartPeriod = 'daily';
        }

        $cacheKey = $this->chartCacheKey();

        return Cache::remember($cacheKey, now()->addMinutes(5), function () {

        // "Today" is the default tab — use a natural window per period so the chart always has meaningful data.
        // Any other tab explicitly narrows the chart to that tab's date range.
        if ($this->activeTab === 'today') {
            [$start, $end] = match ($this->chartPeriod) {
                'weekly'  => [Carbon::now()->startOfMonth()->startOfDay(),            Carbon::now()->endOfMonth()->endOfDay()],
                'monthly' => [Carbon::now()->startOfYear()->startOfDay(),             Carbon::now()->endOfYear()->endOfDay()],
                'yearly'  => [Carbon::now()->subYears(4)->startOfYear()->startOfDay(), Carbon::now()->endOfYear()->endOfDay()],
                default   => [Carbon::now()->startOfWeek(Carbon::MONDAY)->startOfDay(), Carbon::now()->endOfWeek(Carbon::SUNDAY)->endOfDay()],
            };
        } else {
            $start = Carbon::parse($this->fromDate)->startOfDay();
            $end   = Carbon::parse($this->toDate)->endOfDay();
        }
        // Month-only plans: the chart's wider views (this year, five years) stop at this month too.
        if ($this->monthOnly) {
            $start = $start->max(Carbon::now()->startOfMonth());
            $end   = $end->min(Carbon::now()->endOfDay())->max($start);
        }

        // Auto-downgrade daily chart for wide ranges — prevents thousands of loop iterations
        if ($this->chartPeriod === 'daily' && $start->diffInDays($end) > 90) {
            $this->chartPeriod = 'monthly';
        }

        $labels = $revenue = $profit = [];

        if ($this->chartPeriod === 'daily') {
            $rows = $this->salesBaseQuery($start, $end)
                ->select(DB::raw('DATE(created_at) as period'), DB::raw('SUM(' . Sales::BILLED_SQL . ') as revenue'), DB::raw('SUM(profit) as profit'))
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period');

            $useDayNames = $start->copy()->diffInDays($end) <= 6;

            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                $key = $day->format('Y-m-d');
                $labels[]  = $useDayNames ? $day->format('D') : $day->format('M j');
                $revenue[] = (float) ($rows[$key]->revenue ?? 0);
                $profit[]  = (float) ($rows[$key]->profit  ?? 0);
            }

        } elseif ($this->chartPeriod === 'weekly') {
            $rows = $this->salesBaseQuery($start, $end)
                ->select(DB::raw('YEARWEEK(created_at, 3) as period'), DB::raw('SUM(' . Sales::BILLED_SQL . ') as revenue'), DB::raw('SUM(profit) as profit'))
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period');

            $weekNum = 1;
            $current = $start->copy()->startOfWeek(Carbon::MONDAY);
            while ($current->lte($end)) {
                $key = (int) $current->format('oW'); // ISO YYYYWW — matches YEARWEEK(date, 3)
                $labels[]  = 'Week ' . $weekNum++;
                $revenue[] = (float) ($rows[$key]->revenue ?? 0);
                $profit[]  = (float) ($rows[$key]->profit  ?? 0);
                $current->addWeek();
            }

        } elseif ($this->chartPeriod === 'monthly') {
            $rows = $this->salesBaseQuery($start, $end)
                ->select(DB::raw("DATE_FORMAT(created_at,'%Y-%m') as period"), DB::raw('SUM(' . Sales::BILLED_SQL . ') as revenue'), DB::raw('SUM(profit) as profit'))
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period');

            $current = $start->copy()->startOfMonth();
            while ($current->lte($end)) {
                $key = $current->format('Y-m');
                $labels[]  = $current->format('M Y');
                $revenue[] = (float) ($rows[$key]->revenue ?? 0);
                $profit[]  = (float) ($rows[$key]->profit  ?? 0);
                $current->addMonth();
            }

        } else {
            // yearly
            $rows = $this->salesBaseQuery($start, $end)
                ->select(DB::raw('YEAR(created_at) as period'), DB::raw('SUM(' . Sales::BILLED_SQL . ') as revenue'), DB::raw('SUM(profit) as profit'))
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period');

            $current = $start->copy()->startOfYear();
            while ($current->lte($end)) {
                $key = $current->year;
                $labels[]  = (string) $key;
                $revenue[] = (float) ($rows[$key]->revenue ?? 0);
                $profit[]  = (float) ($rows[$key]->profit  ?? 0);
                $current->addYear();
            }
        }

        return compact('labels', 'revenue', 'profit');
        }); // end Cache::remember
    }

    protected function dispatchChart(): void
    {
        $this->dispatch('update-chart', ...$this->buildChartPayload());
    }


    /* ---------------- VIEW ITEMS MODAL ---------------- */

    public function showItemsModal($saleId)
    {
        $this->viewingSale = \App\Support\BranchView::apply(Sales::query(), $this->branchView)->where('business_line', 'clinic')->with('items.product')->findOrFail($saleId);
        $this->dispatch('show-itemsModal-form');
    }

    public function closeItemsModal()
    {
        $this->viewingSale = null;
        $this->dispatch('hide-itemsModal-modal');
    }

    /* ---------------- REFUND (INITIATION) ---------------- */

    public function showRefundModal($saleId)
    {
        $sale = Sales::where('business_line', 'clinic')->with('items.product')->findOrFail($saleId);
        $alreadyPending = RefundLog::where('sale_id', $saleId)
            ->whereIn('status', [RefundLog::STATUS_PENDING, RefundLog::STATUS_APPROVED])
            ->exists();

        if ($alreadyPending) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'A refund request for this sale is already awaiting approval.',
            ]);
            return;
        }

        // A consultation fee is earned once the doctor saves a consultation; other items stay refundable.
        if ($sale->refundableItems()->isEmpty()) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => $sale->lockedConsultationFeeItemIds() !== [] ? Sales::CONSULTATION_FEE_LOCKED : 'Nothing on this sale can still be refunded.',
            ]);
            return;
        }

        // Today's consultation fee is an open visit bill until the end of the day.
        if (!$sale->finalizeForRefund()) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => 'This bill still has a balance owing. Settle it under Outstanding Balances before requesting a refund.',
            ]);
            return;
        }

        $this->refundingSale = $sale;
        $this->refundReason  = '';
        $this->resetErrorBag();
        $this->dispatch('show-refundModal-form');
    }

    public function cancelRefund()
    {
        $this->refundingSale = null;
        $this->refundReason  = '';
        $this->resetErrorBag();
        $this->dispatch('hide-refundModal-modal');
    }

    public function processRefund()
    {
        $this->validate();

        $sale = Sales::where('business_line', 'clinic')->with('items')->findOrFail($this->refundingSale->id);
        $refundable = $sale->refundableItems();
        if ($refundable->isEmpty()) {
            $this->dispatch('notify', ...[
                'type'    => 'warning',
                'message' => $sale->lockedConsultationFeeItemIds() !== [] ? Sales::CONSULTATION_FEE_LOCKED : 'Nothing on this sale can still be refunded.',
            ]);
            return;
        }

        $refund = \DB::transaction(fn () => RefundLog::create([
            'sale_id'      => $sale->id,
            'sale_item_ids'=> $refundable->pluck('id')->values()->all(),
            'status'       => RefundLog::STATUS_PENDING,
            'initiated_by' => auth()->id(),
            'reason'       => $this->refundReason,
            'initiated_at' => now(),
        ]));

        // Plans without approvals: the refund is carried out at once, as on Sales Records.
        if (!\App\Services\LicenseService::has(\App\Support\Feature::APPROVALS)) {
            $processor = app(\App\Services\Finance\RefundProcessor::class);
            try {
                $processor->approve($refund);
                $done = $processor->process($refund->fresh('sale'));
                $message = ['type' => 'success', 'message' => "Refund {$done->refund_number} done for #{$sale->transaction_id}. Eligible stock was restored."];
            } catch (\RuntimeException $e) {
                $refund->update(['status' => RefundLog::STATUS_PENDING, 'approved_by' => null, 'approved_at' => null]);
                $message = ['type' => 'error', 'message' => $e->getMessage().' The request is waiting under Approvals.'];
            }
            $this->refundingSale = null;
            $this->refundReason  = '';
            $this->resetErrorBag();
            $this->dispatch('hide-refundModal-modal');
            $this->dispatch('notify', ...$message);
            $this->resetPage();
            return;
        }

        NotificationService::sendToRoles(
            ['Manager', 'Super Admin'],
            'refund_requested',
            'Refund Request Submitted',
            auth()->user()->name . " requested a refund for transaction #{$sale->transaction_id}.",
            'fas fa-undo',
            'text-warning',
            route('admin.refund-approvals'),
            null,
            auth()->id()
        );

        $transactionId       = $sale->transaction_id;
        $this->refundingSale = null;
        $this->refundReason  = '';
        $this->resetErrorBag();

        $this->dispatch('hide-refundModal-modal');
        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => "Refund request for #{$transactionId} submitted. Awaiting manager approval.",
        ]);

        $this->resetPage();
    }

    /* ---------------- REFUND DETAILS ---------------- */

    public function showRefundDetailsModal($saleId)
    {
        $this->viewingRefundSale = Sales::where('business_line', 'clinic')->with('refundedBy')->findOrFail($saleId);
        $this->dispatch('show-refundDetailsModal-form');
    }

    public function closeRefundDetailsModal()
    {
        $this->viewingRefundSale = null;
        $this->dispatch('hide-refundDetailsModal-modal');
    }

    public function getRefundLogProperty(): ?RefundLog
    {
        return $this->viewingRefundSale
            ? RefundLog::where('sale_id', $this->viewingRefundSale->id)->latest()->first()
            : null;
    }

    /* ---------------- RENDER ---------------- */

    public function render()
    {
        return view('livewire.reports-component', [
            'sales'           => $this->salesQuery()->latest()->paginate($this->perPage),
            'summary'         => $this->summary,
            'previous'        => $this->previousSummary,
            'insurance'       => $this->insuranceSummary,
            'oldBalances'     => $this->oldBalances,
            'salesByItems'    => $this->analyticsView === 'items'      ? $this->salesByItems    : collect(),
            'salesByCategory' => $this->analyticsView === 'categories' ? $this->salesByCategory : collect(),
            'paymentMethods'  => $this->analyticsView === 'payments'   ? $this->paymentMethods  : collect(),
            'chartPayload'    => $this->buildChartPayload(),
            'branchOptions'   => \App\Support\BranchView::canPick() ? \App\Support\BranchView::options() : [],
            'currentBranchId' => app(\App\Support\Tenancy\TenantContext::class)->branchId(),
        ])->layout('layouts.admin.admin-layout');
    }
}
