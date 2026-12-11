<div class="clinic-ui ui-page">
    <div class="w-full">
        <div class="ui-heading">
            <div>
                <h1 class="flex flex-wrap items-center gap-2">Stock Receiving</h1>
                <p class="ui-muted">Record stock arriving from suppliers, by batch.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if($this->canImport)
                    <x-ui.menu label="Import / export">
                        <button type="button" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv" class="ui-menu-item" role="menuitem"><i class="fas fa-download" aria-hidden="true"></i>Export this list</button>
                        <button type="button" wire:click="$set('showImport', true)" class="ui-menu-item" role="menuitem"><i class="fas fa-file-import" aria-hidden="true"></i>Import deliveries</button>
                        <button type="button" wire:click="downloadTemplate" class="ui-menu-item" role="menuitem"><i class="fas fa-file-download" aria-hidden="true"></i>Download template</button>
                    </x-ui.menu>
                @endif
                <a href="{{ route('admin.product') }}" class="ui-button ui-button-secondary">
                    <i class="fas fa-boxes mr-1"></i> Products
                </a>
            </div>
        </div>

        <div class="ui-tiles ui-tiles--3 mb-5">
            <x-ui.stat-tile label="Receipts today" :value="number_format($receiptsToday)" icon="fa-clipboard-check" hint="Deliveries recorded" />
            <x-ui.stat-tile label="Units received today" :value="number_format($totalReceivedToday)" icon="fa-dolly" hint="Across all products" />
            <x-ui.stat-tile label="Last GRN reference" :value="$lastMovement->reference_no ?? 'None'" icon="fa-receipt" hint="Most recent receipt" />
        </div>

        <div class="flex flex-wrap -mx-2">
            <div class="w-full lg:w-4/12 px-2">
                <div class="ui-panel">
                    <div class="ui-section-heading">
                        <h3 class="font-semibold mb-0">
                            <i class="fas fa-plus-circle mr-1"></i> Receive New Stock
                        </h3>
                    </div>
                    <form wire:submit="receiveStock">
                        <div class="p-5">
                            <div class="mb-4">
                                <label for="stock-moveme-productsearch">Find Product</label>
                                <input id="stock-moveme-productsearch" type="text" class="ui-input" wire:model.live.debounce.300ms="productSearch" placeholder="Search product, batch or category...">
                            </div>

                            <div class="mb-4">
                                <label for="stock-moveme-productid">Product <span class="text-red-700">*</span></label>
                                <select id="stock-moveme-productid" class="ui-input @error('productId') is-invalid @enderror" wire:model.live="productId">
                                    <option value="">Select product...</option>
                                    @foreach($products as $product)
                                        <option value="{{ $product->id }}">
                                            {{ $product->name }} | {{ $product->category->name ?? 'No category' }} | Qty: {{ $product->quantity }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('productId') <span class="ui-error">{{ $message }}</span> @enderror
                            </div>

                            <div class="mb-4">
                                <label for="stock-moveme-supplier">Supplier</label>
                                <input id="stock-moveme-supplier" type="text" class="ui-input @error('supplier') is-invalid @enderror" wire:model="supplier" placeholder="Supplier name">
                                @error('supplier') <span class="ui-error">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex flex-wrap -mx-2">
                                <div class="mb-4 w-full md:w-6/12 px-2">
                                    <label for="stock-moveme-quantity">Quantity <span class="text-red-700">*</span></label>
                                    <input id="stock-moveme-quantity" type="number" min="1" class="ui-input @error('quantity') is-invalid @enderror" wire:model="quantity">
                                    @error('quantity') <span class="ui-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="mb-4 w-full md:w-6/12 px-2">
                                    <label for="stock-moveme-costprice">Cost Price</label>
                                    <input id="stock-moveme-costprice" type="number" min="0" step="0.01" class="ui-input @error('costPrice') is-invalid @enderror" wire:model.live.debounce.500ms="costPrice">
                                    @error('costPrice') <span class="ui-error">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            @if($selected)
                                @php
                                    $sell = (float) $selected->selling_price;
                                    $oldCost = (float) $selected->cost_price;
                                    $newCost = is_numeric($costPrice) ? (float) $costPrice : $oldCost;
                                    $priceNow = is_numeric($newSellingPrice) && (float) $newSellingPrice > 0 ? (float) $newSellingPrice : $sell;
                                    $marginOf = fn ($price, $cost) => $cost > 0 ? round(($price - $cost) / $cost * 100, 1) : null;
                                    $oldMargin = $marginOf($sell, $oldCost);
                                    $newMargin = $marginOf($priceNow, $newCost);
                                    $costChanged = abs($newCost - $oldCost) >= 0.005;
                                    $loss = $newCost >= $priceNow;
                                @endphp
                                <div class="mb-4 rounded-lg border px-3 py-2 text-sm {{ $loss ? 'border-red-200 bg-red-50 text-red-900' : ($costChanged && $newCost > $oldCost ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-slate-200 bg-slate-50 text-slate-700') }}">
                                    <div>Selling price <strong>{{ currency() }} {{ number_format($sell, 2) }}</strong>
                                        @if($oldMargin !== null) · margin {{ $oldMargin }}%@endif</div>
                                    @if($costChanged || $priceNow !== $sell)
                                        <div>With this delivery: cost {{ currency() }} {{ number_format($newCost, 2) }}
                                            @if($newMargin !== null) · margin <strong>{{ $newMargin }}%</strong>@endif</div>
                                    @endif
                                    @if($loss)
                                        <div class="font-semibold">The cost is at or above the selling price: every sale loses money.</div>
                                    @elseif($costChanged && $newCost > $oldCost)
                                        <div>The cost went up. Set a new selling price below if the clinic's price should follow.</div>
                                    @endif
                                </div>
                                @if($this->canSetPrice)
                                    <div class="mb-4">
                                        <label for="stock-moveme-newprice">New selling price <span class="text-slate-500 font-normal">(optional)</span></label>
                                        <input id="stock-moveme-newprice" type="number" min="0" step="0.01" class="ui-input @error('newSellingPrice') is-invalid @enderror"
                                               wire:model.live.debounce.500ms="newSellingPrice" placeholder="Leave empty to keep {{ number_format($sell, 2) }}">
                                        @error('newSellingPrice') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                @endif
                            @endif

                            @if($selected?->tracksBatchExpiry())
                            <div class="mb-4">
                                <label for="stock-moveme-batchnumber">Batch Number <span class="text-red-700">*</span></label>
                                <input id="stock-moveme-batchnumber" type="text" class="ui-input @error('batchNumber') is-invalid @enderror" wire:model="batchNumber" placeholder="As printed on the pack">
                                @error('batchNumber') <span class="ui-error">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex flex-wrap -mx-2">
                                <div class="mb-4 w-full md:w-6/12 px-2">
                                    <label for="stock-moveme-manufacturedate">Manufacture Date <span class="text-red-700">*</span></label>
                                    <input id="stock-moveme-manufacturedate" type="date" class="ui-input @error('manufactureDate') is-invalid @enderror" wire:model="manufactureDate">
                                    @error('manufactureDate') <span class="ui-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="mb-4 w-full md:w-6/12 px-2">
                                    <label for="stock-moveme-expirydate">Expiry Date <span class="text-red-700">*</span></label>
                                    <input id="stock-moveme-expirydate" type="date" class="ui-input @error('expiryDate') is-invalid @enderror" wire:model="expiryDate">
                                    @error('expiryDate') <span class="ui-error">{{ $message }}</span> @enderror
                                </div>
                            </div>
                            @elseif($selected)
                                <p class="mb-4 text-xs text-slate-500">No batch number or dates for {{ $selected->category->name ?? 'this category' }}.</p>
                            @endif

                            <div class="mb-0">
                                <label for="stock-moveme-notes">Notes</label>
                                <textarea id="stock-moveme-notes" class="ui-input @error('notes') is-invalid @enderror" rows="3" wire:model="notes" placeholder="Invoice number, delivery note, condition of goods..."></textarea>
                                @error('notes') <span class="ui-error">{{ $message }}</span> @enderror
                            </div>
                        </div>
                        <div class="border-t border-slate-200 px-4 py-2 bg-white flex justify-between">
                            <button type="button" class="ui-button ui-button-secondary border border-slate-200" wire:click="resetReceiveForm">
                                <i class="fas fa-undo mr-1"></i> Reset
                            </button>
                            <button type="submit" class="ui-button ui-button-primary">
                                <span wire:loading.remove wire:target="receiveStock">
                                    <i class="fas fa-save mr-1"></i> Save GRN
                                </span>
                                <span wire:loading wire:target="receiveStock">
                                    <i class="fas fa-spinner fa-spin mr-1"></i> Saving...
                                </span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="w-full lg:w-8/12 px-2">
                <div class="ui-panel">
                    <div class="ui-section-heading">
                        <div class="flex flex-wrap -mx-2 items-end">
                            <div class="w-full md:w-5/12 px-2 mb-2">
                                <label for="stock-moveme-search" class="text-sm text-slate-500 font-semibold">Search Movements</label>
                                <input id="stock-moveme-search" type="text" class="ui-input" wire:model.live.debounce.400ms="search" placeholder="Reference, product, supplier, batch...">
                            </div>
                            <div class="w-full md:w-4/12 px-2 mb-2"><label class="text-sm text-slate-500 font-semibold block">Date</label><x-date-range from="fromDate" to="toDate" presets="activity" clearable /></div>
                            <div class="w-full md:w-1/12 px-2 mb-2">
                                <button class="ui-button ui-button-secondary border border-slate-200 w-full" wire:click="$set('search','')" title="Clear search">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="ui-table-wrap">
                        <table class="ui-table mb-0">
                            <thead class="">
                                <tr>
                                    <th>Reference</th>
                                    <th>Product</th>
                                    <th>Supplier</th>
                                    <th class="text-center">Qty</th>
                                    <th class="text-center">Balance</th>
                                    <th class="text-right">Cost</th>
                                    <th>Expiry</th>
                                    <th>Received By</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($movements as $movement)
                                    @php
                                        $isReversal = $movement->movement_type === 'reversed';
                                        $reversedQty = $movement->reversedQuantity();
                                        $canReverse = $this->canSetPrice && $movement->movement_type === 'received' && str_starts_with((string) $movement->reference_no, 'GRN-') && $reversedQty < (int) $movement->quantity;
                                    @endphp
                                    <tr wire:key="movement-{{ $movement->id }}" class="{{ $isReversal ? 'bg-red-50/60' : '' }}">
                                        <td>
                                            <strong>{{ $movement->reference_no }}</strong><br>
                                            <small class="text-slate-500">{{ $movement->created_at->format('M d, Y h:i A') }}</small>
                                        </td>
                                        <td>
                                            <strong>{{ $movement->product->name ?? 'Deleted product' }}</strong><br>
                                            <small class="text-slate-500">
                                                {{ $movement->product->category->name ?? 'No category' }}
                                                @if($movement->batch_number)
                                                    | Batch: {{ $movement->batch_number }}
                                                @endif
                                            </small>
                                        </td>
                                        <td>{{ $movement->supplier ?: 'N/A' }}</td>
                                        <td class="text-center">
                                            @if($movement->quantity < 0)
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-red-100 text-red-800">{{ number_format($movement->quantity) }}</span>
                                            @else
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-green-100 text-green-800">+{{ number_format($movement->quantity) }}</span>
                                            @endif
                                            @if($reversedQty > 0)
                                                <small class="block text-red-700">{{ $reversedQty >= (int) $movement->quantity ? 'Reversed' : $reversedQty.' reversed' }}</small>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            <small class="text-slate-500">{{ number_format($movement->quantity_before) }}</small>
                                            <i class="fas fa-arrow-right mx-1 text-slate-500"></i>
                                            <strong>{{ number_format($movement->quantity_after) }}</strong>
                                        </td>
                                        <td class="text-right">
                                            {{ $movement->cost_price !== null ? currency() . ' ' . number_format($movement->cost_price, 2) : 'N/A' }}
                                        </td>
                                        <td>{{ optional($movement->expiry_date)->format('M d, Y') ?: 'N/A' }}</td>
                                        <td>
                                            {{ $movement->user->name ?? 'System' }}
                                            @if($isReversal)
                                                <br><small class="text-red-700">Reverses {{ $movement->reverses->reference_no ?? 'a delivery' }}</small>
                                            @endif
                                            @if($movement->selling_price_after !== null)
                                                <br><small class="text-slate-500">Price {{ number_format($movement->selling_price_before, 2) }} → {{ number_format($movement->selling_price_after, 2) }}</small>
                                            @endif
                                            @if($movement->notes)
                                                <br><small class="text-slate-500">{{ \Illuminate\Support\Str::limit($movement->notes, 45) }}</small>
                                            @endif
                                        </td>
                                        <td class="text-right">
                                            @if($canReverse)
                                                <button type="button" class="ui-button ui-button-sm ui-button-secondary" wire:click="openReverse({{ $movement->id }})" title="Take this delivery back out of stock">
                                                    <i class="fas fa-undo mr-1"></i>Reverse
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="9" class="text-center text-slate-500 py-12">
                                            <i class="fas fa-clipboard-list fa-2x mb-2 block"></i>
                                            No stock movements found.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="border-t border-slate-200 px-4 py-2 bg-white">
                        {{ $movements->links() }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($reversing)
        @php [$revUnits, $revNote] = $reversible; @endphp
        <dialog wire:ignore.self class="ui-dialog" aria-labelledby="reverse-title" x-data x-init="$el.showModal()" x-on:cancel.prevent="$wire.cancelReverse()">
            <header class="ui-panel-heading"><h2 id="reverse-title">Reverse {{ $reversing->reference_no }}</h2>
                <x-ui.button x-on:click="$wire.cancelReverse()" aria-label="Close dialog">Close</x-ui.button></header>
            <div class="p-5 space-y-3 text-sm">
                <p><strong>{{ $reversing->product->name ?? 'Product' }}</strong>: {{ number_format($reversing->quantity) }} received
                    {{ $reversing->created_at->format('d M Y H:i') }}@if($reversing->batch_number), batch {{ $reversing->batch_number }}@endif.</p>
                @if($revUnits > 0)
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900">
                        <strong>{{ number_format($revUnits) }}</strong> unit(s) will be taken back out of stock. The delivery stays in the list, marked as reversed.
                        @if($revNote)<br>{{ $revNote }}@endif
                        @if($reversing->selling_price_after !== null)<br>The selling price goes back to {{ number_format($reversing->selling_price_before, 2) }} if nothing changed it since.@endif
                    </p>
                    <div>
                        <label for="reverse-reason">Why <span class="text-red-700">*</span></label>
                        <select id="reverse-reason" class="ui-input @error('reverseReason') is-invalid @enderror" wire:model.live="reverseReason">
                            <option value="">Choose a reason…</option>
                            @foreach(\App\Livewire\Admin\StockMovementComponent::REVERSE_REASONS as $why)
                                <option value="{{ $why }}">{{ $why }}</option>
                            @endforeach
                        </select>
                        @error('reverseReason') <span class="ui-error">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="reverse-note">Note {{ $reverseReason === 'Other' ? '*' : '(optional)' }}</label>
                        <input id="reverse-note" type="text" class="ui-input @error('reverseNote') is-invalid @enderror" wire:model="reverseNote" maxlength="300" placeholder="e.g. typed 100 instead of 10">
                        @error('reverseNote') <span class="ui-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="ui-button ui-button-secondary" wire:click="cancelReverse">Cancel</button>
                        <button type="button" class="ui-button ui-button-danger" wire:click="confirmReverse" wire:loading.attr="disabled" wire:target="confirmReverse">
                            <i class="fas fa-undo mr-1"></i>Reverse {{ number_format($revUnits) }} unit(s)
                        </button>
                    </div>
                @else
                    <p class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">{{ $revNote }}</p>
                    <div class="flex justify-end"><button type="button" class="ui-button ui-button-secondary" wire:click="cancelReverse">Close</button></div>
                @endif
            </div>
        </dialog>
    @endif

    @if($showImport)
        <x-ui.modal title="Import deliveries" state="showImport" size="wide">
            <div class="p-5 space-y-3 text-sm">
                <p class="text-slate-600">
                    One row per delivery line. Columns: <code>product</code> (its exact name), <code>quantity</code>, <code>cost_price</code>,
                    <code>batch_number</code>, <code>manufacture_date</code>, <code>expiry_date</code>, <code>supplier</code> and, optionally,
                    <code>new_selling_price</code>. Drugs need the batch and both dates; other products leave them empty. Dates as <code>YYYY-MM-DD</code>.
                    Nothing is saved until you check the rows and confirm.
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="file" accept=".csv,text/csv" wire:model="importFile" class="text-sm" data-max-kb="{{ \App\Support\UploadLimits::CLINIC_KB }}">
                    <button type="button" class="ui-button ui-button-secondary" wire:click="previewImport" wire:loading.attr="disabled" wire:target="importFile,previewImport">
                        <i class="fas fa-search mr-1"></i>Check the file
                    </button>
                    <button type="button" class="ui-button ui-button-secondary" wire:click="downloadTemplate"><i class="fas fa-file-download mr-1"></i>Template</button>
                </div>
                @error('importFile') <div class="ui-error">{{ $message }}</div> @enderror

                @if($importRows)
                    @php $bad = collect($importRows)->filter(fn ($r) => $r['problems'])->count(); @endphp
                    <div class="rounded-lg border px-3 py-2 {{ $bad ? 'border-red-200 bg-red-50 text-red-900' : 'border-green-200 bg-green-50 text-green-900' }}">
                        {{ count($importRows) }} row(s) checked.
                        {{ $bad ? $bad.' need fixing: correct the file and check it again. Nothing has been received.' : 'All can be received.' }}
                    </div>
                    <div class="ui-table-wrap max-h-80 overflow-y-auto">
                        <table class="ui-table text-xs">
                            <thead><tr><th>Line</th><th>Product</th><th class="text-right">Qty</th><th class="text-right">Cost</th><th>Batch</th><th>Made</th><th>Expires</th><th class="text-right">New price</th><th>Check</th></tr></thead>
                            <tbody>
                                @foreach($importRows as $row)
                                    <tr wire:key="import-{{ $row['line'] }}" class="{{ $row['problems'] ? 'bg-red-50' : '' }}">
                                        <td>{{ $row['line'] }}</td>
                                        <td>{{ $row['name'] }}</td>
                                        <td class="text-right">{{ $row['quantity'] }}</td>
                                        <td class="text-right">{{ $row['cost_price'] }}</td>
                                        <td>{{ $row['tracked'] ? $row['batch_number'] : '—' }}</td>
                                        <td>{{ $row['tracked'] ? $row['manufacture_date'] : '—' }}</td>
                                        <td>{{ $row['tracked'] ? $row['expiry_date'] : '—' }}</td>
                                        <td class="text-right">{{ $row['new_selling_price'] }}</td>
                                        <td>{!! $row['problems'] ? '<span class="text-red-700">'.e(implode(' ', $row['problems'])).'</span>' : '<span class="text-green-700">OK</span>' !!}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ui-button ui-button-secondary" wire:click="clearImport">Cancel</button>
                        <button type="button" class="ui-button ui-button-primary" wire:click="confirmImport" wire:loading.attr="disabled" wire:target="confirmImport" @disabled($bad)>
                            <i class="fas fa-save mr-1"></i>Receive {{ count($importRows) }} row(s)
                        </button>
                    </div>
                @endif
            </div>
        </x-ui.modal>
    @endif
</div>
