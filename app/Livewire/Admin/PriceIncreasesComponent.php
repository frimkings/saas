<?php

namespace App\Livewire\Admin;

use App\Models\Insurer;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Raise price at the till (add-on): every clinic sale line sold above its list price, who raised it and
 * why, with totals by payer (cash, walk-in, each insurer), category and staff. The sale lines keep the
 * list price and the amount added per item (sale_items.list_price / price_increase), so nothing here
 * is worked out from today's product prices.
 */
class PriceIncreasesComponent extends Component
{
    use WithPagination;

    public string $fromDate = '';
    public string $toDate = '';
    /** '' all, 'cash', 'walkin', or 'insurer:{id}' */
    public string $payer = '';
    public string $categoryId = '';
    public string $staffId = '';
    public bool $includeRefunded = false;

    public function mount(): void
    {
        $this->fromDate = now()->startOfMonth()->toDateString();
        $this->toDate = now()->toDateString();
    }

    public function updated($property): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['payer', 'categoryId', 'staffId', 'includeRefunded']);
        $this->mount();
        $this->resetPage();
    }

    /** Raised lines of clinic sales in the filters. */
    private function linesQuery(): Builder
    {
        $from = ($this->fromDate ?: '2000-01-01') . ' 00:00:00';
        $to = ($this->toDate ?: now()->toDateString()) . ' 23:59:59';

        return SaleItem::query()
            ->where('sale_items.price_increase', '>', 0)
            ->whereHas('sale', function (Builder $sale) use ($from, $to) {
                $sale->where('business_line', 'clinic')
                    ->whereBetween('created_at', [$from, $to])
                    ->when(! $this->includeRefunded, fn ($q) => $q->where('is_refunded', false))
                    ->when($this->payer === 'cash', fn ($q) => $q->whereNotNull('patient_id')->where(fn ($w) => $w->whereNull('insurer_id')->orWhere('insurer_amount', '<=', 0)))
                    ->when($this->payer === 'walkin', fn ($q) => $q->whereNull('patient_id'))
                    ->when(str_starts_with($this->payer, 'insurer:'), fn ($q) => $q->where('insurer_id', (int) substr($this->payer, 8))->where('insurer_amount', '>', 0));
            })
            ->when($this->categoryId !== '', fn ($q) => $q->whereHas('product', fn ($p) => $p->where('category_id', (int) $this->categoryId)))
            ->when($this->staffId !== '', fn ($q) => $q->where('price_raised_by', (int) $this->staffId));
    }

    /** Items sold on a line (a part-paid line keeps its quantity as prescribed until collected). */
    public static function quantityOf(SaleItem $item): int
    {
        return max((int) $item->dispensed_quantity, (int) $item->prescribed_quantity, 1);
    }

    /** Cash, Walk-in, or the insurer's name, for one sale. */
    public static function payerOf(SaleItem $item): string
    {
        $sale = $item->sale;
        if (! $sale?->patient_id) {
            return 'Walk-in';
        }

        return $sale->insurer_id && (float) $sale->insurer_amount > 0 ? ($sale->insurer?->name ?? 'Insurer') : 'Cash';
    }

    private function allLines(): Collection
    {
        return $this->linesQuery()
            ->with(['sale.patient', 'sale.insurer', 'product.category', 'raisedBy'])
            ->orderByDesc('sale_items.id')
            ->limit(20000)
            ->get();
    }

    private static function extraOf(SaleItem $item): float
    {
        return round((float) $item->price_increase * self::quantityOf($item), 2);
    }

    /** @return Collection<int, array{label: string, lines: int, extra: float}> */
    private static function groupTotals(Collection $lines, callable $key): Collection
    {
        return $lines->groupBy($key)->map(fn ($group, $label) => [
            'label' => (string) $label,
            'lines' => $group->count(),
            'extra' => round($group->sum(fn ($item) => self::extraOf($item)), 2),
        ])->sortByDesc('extra')->values();
    }

    public function exportCsv()
    {
        $lines = $this->allLines();
        $filename = 'price-increases-' . $this->fromDate . '-to-' . $this->toDate . '.csv';

        return Response::streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            \App\Support\Csv::put($out, ['Date', 'Receipt', 'Patient', 'Paid by', 'Product', 'Category', 'Quantity', 'List price', 'Added per item', 'Price charged', 'Extra on the line', 'Raised by', 'Reason', 'Refunded']);
            foreach ($lines as $item) {
                \App\Support\Csv::put($out, [
                    $item->sale?->created_at?->format('Y-m-d H:i'),
                    $item->sale?->transaction_id,
                    $item->sale?->patient?->name ?? ($item->sale?->customer_name ?: 'Walk-in'),
                    self::payerOf($item),
                    $item->product?->name,
                    $item->product?->category?->name,
                    self::quantityOf($item),
                    number_format((float) $item->list_price, 2, '.', ''),
                    number_format((float) $item->price_increase, 2, '.', ''),
                    number_format((float) $item->selling_price, 2, '.', ''),
                    number_format(self::extraOf($item), 2, '.', ''),
                    $item->raisedBy?->name,
                    $item->price_increase_reason,
                    $item->sale?->is_refunded ? 'Yes' : 'No',
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        $all = $this->allLines();
        $lines = $this->linesQuery()
            ->with(['sale.patient', 'sale.insurer', 'product.category', 'raisedBy'])
            ->orderByDesc('sale_items.id')
            ->paginate(25);

        $staffIds = SaleItem::query()->where('price_increase', '>', 0)->whereNotNull('price_raised_by')->distinct()->pluck('price_raised_by');

        return view('livewire.admin.price-increases-component', [
            'lines' => $lines,
            'totalExtra' => round($all->sum(fn ($item) => self::extraOf($item)), 2),
            'lineCount' => $all->count(),
            'saleCount' => $all->pluck('sale_id')->unique()->count(),
            'byPayer' => self::groupTotals($all, fn ($item) => self::payerOf($item)),
            'byCategory' => self::groupTotals($all, fn ($item) => $item->product?->category?->name ?? 'No category'),
            'byStaff' => self::groupTotals($all, fn ($item) => $item->raisedBy?->name ?? 'Unknown'),
            'insurers' => Insurer::query()->orderBy('name')->pluck('name', 'id'),
            'categories' => \App\Models\Category::query()->where('price_increase', true)->orderBy('name')->pluck('name', 'id'),
            'staff' => User::query()->whereIn('id', $staffIds)->orderBy('name')->pluck('name', 'id'),
        ])->layout('layouts.admin.admin-layout');
    }
}
