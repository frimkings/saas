{{-- Raise price at the till (add-on): sale lines sold above their list price (App\Livewire\Admin\PriceIncreasesComponent). --}}
@php
    $money = fn ($amount) => currency().' '.number_format((float) $amount, 2);
    $payerOptions = ['' => 'Everyone', 'cash' => 'Cash patients', 'walkin' => 'Walk-ins'];
    foreach ($insurers as $id => $name) { $payerOptions['insurer:'.$id] = $name; }
    $filtered = $payer !== '' || $categoryId !== '' || $staffId !== '' || $includeRefunded;
@endphp
<div class="clinic-ui ui-page space-y-4" data-tour="price-increases">
    <style>
        .pi-filters{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;padding:12px 16px;border-bottom:1px solid var(--clinic-line)}
        .pi-filters .ui-field{margin:0}.pi-filters select.ui-input{min-width:160px}
        .pi-groups{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}
        .pi-group h2{font-size:13px;font-weight:700;margin-bottom:6px}
        .pi-group li{display:flex;justify-content:space-between;gap:8px;padding:4px 0;border-bottom:1px solid #f1f5f9;font-size:13px}
        .pi-group li b{white-space:nowrap}
    </style>

    <header class="ui-heading">
        <div>
            <p class="ui-muted">Clinic workspace / Finance</p>
            <h1>Price increases</h1>
            <p class="ui-muted">Items sold at the till above their list price: who raised them, by how much, and for whom. Sales, profit, receipts and insurer claims already use the price charged.</p>
        </div>
        <div class="ui-actions">
            <x-ui.button wire:click="exportCsv" :disabled="$lineCount === 0">Download CSV</x-ui.button>
            <x-ui.button :href="route('admin.category')">Categories</x-ui.button>
        </div>
    </header>

    <section class="ui-tiles" aria-label="Summary">
        <x-ui.stat-tile label="Extra charged" :value="$money($totalExtra)" :hint="'Above list prices'" />
        <x-ui.stat-tile label="Lines raised" :value="number_format($lineCount)" :hint="number_format($saleCount).' '.Str::plural('sale', $saleCount)" />
        <x-ui.stat-tile label="Categories allowed" :value="number_format($categories->count())" hint="Switched on under Categories" />
    </section>

    @if($lineCount > 0)
        <x-ui.panel aria-label="Totals" style="padding:14px 16px">
            <div class="pi-groups">
                @foreach(['By who paid' => $byPayer, 'By category' => $byCategory, 'By staff' => $byStaff] as $title => $rows)
                    <div class="pi-group">
                        <h2>{{ $title }}</h2>
                        <ul>
                            @foreach($rows as $row)
                                <li><span>{{ $row['label'] }} <span class="ui-muted text-xs">· {{ $row['lines'] }} {{ Str::plural('line', $row['lines']) }}</span></span><b>{{ $money($row['extra']) }}</b></li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </x-ui.panel>
    @endif

    <x-ui.panel style="padding:0">
        <h2 class="sr-only">Raised lines</h2>
        <div class="pi-filters">
            <x-date-range from="fromDate" to="toDate" presets="finance" label="Dates" />
            <x-ui.field label="Paid by" name="payer" :options="$payerOptions" wire:model.live="payer" />
            <x-ui.field label="Category" name="categoryId" :options="['' => 'All categories'] + $categories->all()" wire:model.live="categoryId" />
            <x-ui.field label="Raised by" name="staffId" :options="['' => 'All staff'] + $staff->all()" wire:model.live="staffId" />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="includeRefunded" class="rounded border-slate-300 text-teal-700"> Include refunded sales</label>
            @if($filtered)<x-ui.button wire:click="resetFilters">Reset filters</x-ui.button>@endif
            <span class="ui-muted text-xs" wire:loading role="status">Updating…</span>
        </div>
        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="sr-only">Sale lines sold above their list price in the selected filters.</caption>
                <thead><tr>
                    <th scope="col">Date</th><th scope="col">Patient</th><th scope="col">Paid by</th><th scope="col">Item</th>
                    <th scope="col" class="ui-number">Qty</th><th scope="col" class="ui-number">List</th><th scope="col" class="ui-number">Added</th>
                    <th scope="col" class="ui-number">Charged</th><th scope="col" class="ui-number">Extra</th><th scope="col">Raised by</th>
                </tr></thead>
                <tbody wire:loading.class="opacity-50">
                @forelse($lines as $item)
                    @php $qty = \App\Livewire\Admin\PriceIncreasesComponent::quantityOf($item); @endphp
                    <tr wire:key="price-increase-{{ $item->id }}">
                        <td class="whitespace-nowrap">{{ $item->sale?->created_at?->format('d M Y') }}<span class="block text-xs text-slate-500">{{ $item->sale?->transaction_id }}</span></td>
                        <td>{{ $item->sale?->patient?->name ?? ($item->sale?->customer_name ?: 'Walk-in') }}@if($item->sale?->is_refunded)<span class="block text-xs text-red-700">Refunded</span>@endif</td>
                        <td class="whitespace-nowrap">{{ \App\Livewire\Admin\PriceIncreasesComponent::payerOf($item) }}</td>
                        <td>{{ $item->product?->name ?? 'Item' }}<span class="block text-xs text-slate-500">{{ $item->product?->category?->name }}</span></td>
                        <td class="ui-number">{{ $qty }}</td>
                        <td class="ui-number whitespace-nowrap">{{ number_format((float) $item->list_price, 2) }}</td>
                        <td class="ui-number whitespace-nowrap text-amber-800">+{{ number_format((float) $item->price_increase, 2) }}</td>
                        <td class="ui-number whitespace-nowrap">{{ number_format((float) $item->selling_price, 2) }}</td>
                        <td class="ui-number whitespace-nowrap font-semibold">{{ $money((float) $item->price_increase * $qty) }}</td>
                        <td>{{ $item->raisedBy?->name ?? '—' }}@if($item->price_increase_reason)<span class="block text-xs text-slate-600">{{ $item->price_increase_reason }}</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="10"><div class="ui-empty">
                        @if($categories->isEmpty())
                            <h2>No category allows raised prices yet</h2>
                            <p class="ui-muted">Open a category under Categories and tick "Raise price at the till". Till staff can then add an amount to items in it.</p>
                            <x-ui.button :href="route('admin.category')">Open Categories</x-ui.button>
                        @else
                            <h2>No raised prices in these filters</h2><p class="ui-muted">Try other dates or clear the filters.</p>
                            @if($filtered)<x-ui.button wire:click="resetFilters">Reset filters</x-ui.button>@endif
                        @endif
                    </div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($lines->hasPages())
            <div class="ui-panel-heading" style="padding:10px 16px">
                <p class="ui-muted">{{ number_format($lines->total()) }} {{ Str::plural('line', $lines->total()) }}</p>
                <div class="ui-actions">
                    <x-ui.button wire:click="previousPage" :disabled="$lines->onFirstPage()" aria-label="Previous page">Previous</x-ui.button>
                    <span class="ui-muted">Page {{ $lines->currentPage() }} of {{ $lines->lastPage() }}</span>
                    <x-ui.button wire:click="nextPage" :disabled="!$lines->hasMorePages()" aria-label="Next page">Next</x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.panel>
</div>
