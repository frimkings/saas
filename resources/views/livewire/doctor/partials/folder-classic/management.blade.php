{{-- Classic patient folder: Management tab. --}}
    <div class="tab-content-wrapper">
        {{-- Compact Header --}}
        <div class="flex justify-between items-center mb-2">
            <div>
                <h6 class="mb-0 text-teal-700 font-semibold">
                    <i class="fas fa-clipboard-list"></i> Management
                </h6>
                @if($consultationID)
                    <small class="text-green-700" style="font-size: 11px;">
                        <i class="fas fa-check-circle"></i> Linked to Consultation #{{ $consultationID }}
                    </small>
                @else
                    <small class="text-slate-500" style="font-size: 11px;">
                        <i class="fas fa-info-circle"></i> Create or select a consultation to link prescription
                    </small>
                @endif
            </div>
            @if(count($productsList) > 0 && $consultationID)
                <button wire:click="clearPrescription" wire:confirm="Clear all prescription items?"
                    class="ui-button ui-button-sm ui-button-danger">
                    <i class="fas fa-trash"></i> Clear All
                </button>
            @endif
        </div>

        {{-- 2-COLUMN LAYOUT: Compact Search Left, List Right --}}
        <div class="flex flex-wrap -mx-2">
            {{-- LEFT COLUMN: Compact Search Bar (25%) --}}
            <div class="w-full md:w-3/12 px-2">
                {{-- The search results drop down outside the card: .ui-panel clips (overflow hidden), so let it overflow,
                     and lift the sticky card above the prescription table's sticky header beside it. --}}
                <div class="ui-panel sticky top-0" style="top: 10px; overflow: visible; z-index: 30;">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold" style="font-size: 13px;">
                            <i class="fas fa-search"></i> Quick Add Product
                        </h6>
                    </div>
                    <div class="p-5">
                        {{-- Product Search --}}
                        {{-- Owner switch (Settings → Prescribing): doctors may prescribe without seeing prices. --}}
                        @php $showPrices = \App\Support\Clinical\PrescribingRules::showPricesToMe(); @endphp
                        @if($alertWarning)
                            {{-- Patient alerts: this drug matches an allergy or resistance on the patient. --}}
                            <div class="pa-drug-warning" role="alert" data-tour="mg-alert-check">
                                <div><i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                                    <strong>{{ $alertWarning['name'] }}</strong> matches <strong>{{ implode(', ', $alertWarning['matches']) }}</strong>.</div>
                                <div class="flex w-full flex-wrap items-start gap-2">
                                    <input type="text" wire:model="alertOverrideReason" maxlength="255" aria-label="Reason to add it anyway"
                                        class="ui-input ui-input-sm flex-1 @error('alertOverrideReason') is-invalid @enderror" placeholder="Reason to add it anyway, e.g. tolerated in 2025">
                                    <button type="button" wire:click="confirmAlertOverride" class="ui-button ui-button-sm ui-button-secondary">Add anyway</button>
                                    <button type="button" wire:click="dismissAlertWarning" class="ui-button ui-button-sm ui-button-primary">Choose another</button>
                                </div>
                                @error('alertOverrideReason') <div class="ui-error w-full">{{ $message }}</div> @enderror
                            </div>
                        @endif
                        <div class="relative mb-2">
                            <input type="text" wire:model.live.debounce.400ms="productSearch" aria-label="Search drugs and items"
                                class="ui-input ui-input-sm" placeholder="Type product name..."
                                autocomplete="off">
                            <i class="fas fa-search absolute"
                                style="right: 10px; top: 8px; color: #999; font-size: 12px;"></i>

                            {{-- Search Results --}}
                            @if($productSearch && strlen($productSearch) >= 2)
                                <div class="search-results-dropdown">
                                    @if($searchResults->count() > 0)
                                        <ul>
                                            @foreach($searchResults as $product)
                                                <li class="list-group-item flex items-center justify-between gap-2 border-b border-slate-100 text-left last:border-b-0 hover:bg-teal-50"
                                                    wire:click="selectProduct({{ $product->id }})" style="cursor: pointer;">
                                                    <div class="min-w-0 leading-tight">
                                                        <span class="block truncate text-xs font-semibold text-slate-800" title="{{ $product->name }}">{{ $product->name }}</span>
                                                        <span class="text-[11px] {{ !$product->made_to_order && $product->quantity <= 0 ? 'text-red-600' : 'text-slate-500' }}">
                                                            Stock: {{ $product->made_to_order ? 'Made to order' : $product->quantity }}
                                                        </span>
                                                    </div>
                                                    @if($showPrices)
                                                    <span class="shrink-0 whitespace-nowrap text-xs font-semibold text-teal-700">
                                                        {{ currency() }} {{ number_format($product->selling_price, 2) }}
                                                    </span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @elseif(collect($outOfStockResults)->isEmpty())
                                        <div class="search-no-results">
                                            <p class="text-slate-500 mb-0 text-center py-2" style="font-size: 12px;">
                                                <i class="fas fa-search"></i> No products in stock
                                            </p>
                                        </div>
                                    @endif
                                    {{-- Not in stock: the patient buys it at a pharmacy (never billed here). --}}
                                    <ul>
                                        @foreach($outOfStockResults as $product)
                                            <li class="list-group-item flex items-center justify-between gap-2 border-b border-slate-100 text-left hover:bg-amber-50"
                                                wire:click="addOutsideDrug({{ $product->id }})" style="cursor: pointer;" wire:key="oos-{{ $product->id }}">
                                                <div class="min-w-0 leading-tight">
                                                    <span class="block truncate text-xs font-semibold text-slate-800" title="{{ $product->name }}">{{ $product->name }}</span>
                                                    <span class="text-[11px] text-red-600">Out of stock</span>
                                                </div>
                                                <span class="shrink-0 whitespace-nowrap text-[11px] font-semibold text-amber-800">Buy outside</span>
                                            </li>
                                        @endforeach
                                        <li class="list-group-item flex items-center gap-2 bg-slate-50 text-left hover:bg-amber-50"
                                            wire:click="addOutsideDrug" style="cursor: pointer;">
                                            <i class="fas fa-store text-amber-700" style="font-size: 11px;" aria-hidden="true"></i>
                                            <span class="min-w-0 text-xs leading-tight text-slate-700">Prescribe "<span class="font-semibold">{{ \Illuminate\Support\Str::limit($productSearch, 40) }}</span>" to buy at a pharmacy</span>
                                        </li>
                                    </ul>
                                </div>
                            @endif
                        </div>

                        {{-- Compact Hint --}}
                        <small class="text-slate-500 block text-center" style="font-size: 10px;">
                            <i class="fas fa-lightbulb text-amber-600"></i> Search &amp; click to add product. Not in stock? Prescribe it to buy at a pharmacy.
                        </small>
                    </div>
                </div>
            </div>

            {{-- RIGHT COLUMN: Products List with Eye & Frequency (75%) --}}
            <div class="w-full md:w-9/12 px-2">
                <div class="ui-panel">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold">
                            <i class="fas fa-list-alt"></i> Prescription Items
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-teal-100 text-teal-800 ml-2">{{ count($productsList) }}</span>
                        </h6>

                        @if(count($productsList) > 0)
                            <div>
                                @php
                                    $refundedCount  = collect($productsList)->filter(fn($i) => ($i['status'] ?? null) === 'refunded')->count();
                                    $dispensedCount = collect($productsList)->where('is_dispensed', true)->filter(fn($i) => ($i['status'] ?? null) !== 'refunded')->count();
                                    $heldCount = collect($productsList)->where('purchased', true)->where('is_dispensed', false)->filter(fn($i) => ($i['status'] ?? null) !== 'refunded')->count();
                                    $pendingCount = count($productsList) - $dispensedCount - $heldCount - $refundedCount;
                                    $missingData = $this->incompleteLines;
                                @endphp

                                <span class="inline-flex items-center rounded text-xs font-semibold bg-green-100 text-green-800 px-2 py-1">
                                    <i class="fas fa-check"></i> {{ $dispensedCount }} Dispensed
                                </span>
                                <span class="inline-flex items-center rounded text-xs font-semibold bg-amber-100 text-amber-800 px-2 py-1 ml-1">
                                    <i class="fas fa-clock"></i> {{ $pendingCount }} Pending
                                </span>
                                @if($heldCount > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-sky-100 text-sky-800 px-2 py-1 ml-1">
                                        <i class="fas fa-pause-circle"></i> {{ $heldCount }} On Hold
                                    </span>
                                @endif
                                @if($refundedCount > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-2 py-1 ml-1">
                                        <i class="fas fa-undo"></i> {{ $refundedCount }} Refunded
                                    </span>
                                @endif
                                @if($missingData > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-2 py-1 ml-1">
                                        <i class="fas fa-exclamation-triangle"></i> {{ $missingData }} Incomplete
                                    </span>
                                @endif

                                {{-- Refresh button --}}
                                <button wire:click="refreshPrescriptionStatus"
                                    class="ui-button ui-button-sm ui-button-secondary ml-1" title="Refresh status"
                                    wire:loading.attr="disabled">
                                    <span wire:loading.remove wire:target="refreshPrescriptionStatus">
                                        <i class="fas fa-sync-alt"></i>
                                    </span>
                                    <span wire:loading wire:target="refreshPrescriptionStatus">
                                        <i class="fas fa-spinner fa-spin"></i>
                                    </span>
                                </button>
                            </div>
                        @endif
                    </div>
                          <div class="">
                        @php $showPrices ??= \App\Support\Clinical\PrescribingRules::showPricesToMe(); @endphp
                        @if(count($productsList) > 0)
                            <div class="ui-table-wrap" style="max-height: 260px; overflow-y: auto;">
                                <table class="ui-table ui-table-sm mb-0" style="font-size: 12px;">
                                    <thead class="sticky top-0 z-20" style="top: 0; z-index: 10;">
                                        <tr>
                                            <th width="3%" class="py-1">#</th>
                                            <th width="26%" class="py-1">Product</th>
                                            <th width="6%" class="py-1">Qty</th>
                                            <th width="14%" class="py-1">Eye <small class="text-slate-500">(Drugs)</small></th>
                                            <th width="17%" class="py-1">Frequency <small class="text-slate-500">(Drugs)</small></th>
                                            <th width="15%" class="py-1">Duration <small class="text-slate-500">(Drugs)</small></th>
                                            @if($showPrices)
                                            <th width="10%" class="py-1">Price</th>
                                            <th width="16%" class="py-1">Total</th>
                                            @else
                                            <th width="16%" class="py-1">Status</th>
                                            @endif
                                            <th width="5%" class="py-1 text-center">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($productsList as $index => $item)
                                            @php
                                                $isDispensed = $item['is_dispensed'] ?? false;
                                                $isPurchased = $item['purchased'] ?? false;
                                                $isRefunded  = $item['is_refunded'] ?? false;
                                                // Another doctor's line: seen here, changed or removed only by them (lines the desk added are open to any doctor).
                                                $isOthers    = (bool) ($item['others_line'] ?? (filled($item['added_by'] ?? null) && (int) $item['added_by'] !== (int) auth()->id()));
                                                $isLocked    = $isDispensed || $isPurchased || $isRefunded || $isOthers;
                                                $isEditingFreq = $editingFrequencyIndex === $index;
                                                $categoryName = strtolower(trim($item['category_name'] ?? ''));
                                                $isDrug = ($item['is_drug'] ?? false) || in_array($categoryName, ['drug', 'drugs'], true);
                                                $lineForm = $isDrug ? \App\Support\Clinical\DrugCourse::form($item) : null;
                                                $eyeMode = \App\Enums\DosageForm::eyeMode($lineForm);
                                                $isSettled = $isDispensed || $isPurchased || $isRefunded;
                                                $billableLineTotal = $isSettled ? 0 : (float) ($item['total'] ?? 0);
                                            @endphp
                                            <tr class="prescription-row {{ $isLocked ? 'prescription-row--dispensed table-secondary' : '' }}">
                                                <td class="text-center py-1 px-1 align-middle">{{ $index + 1 }}</td>
                                                
                                                {{-- PRODUCT NAME --}}
                                                <td class="py-1 px-2 align-middle">
                                                    <strong class="{{ $isLocked ? 'text-slate-500' : '' }} block" style="font-size: 12px; line-height: 1.1;">{{ $item['name'] }}</strong>
                                                    @if($isDrug && ($item['taper'] ?? false))
                                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 font-bold bg-amber-100 text-amber-800" style="font-size: 9px; padding: 1px 4px;">TAPER</span>
                                                    @endif
                                                    @if($item['category_name'] ?? false)
                                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-50 text-slate-600 border border-slate-200" style="font-size: 9px; padding: 1px 4px;">{{ $item['category_name'] }}</span>
                                                    @endif
                                                </td>
                                                
                                                {{-- QUANTITY --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isLocked)
                                                        <input type="number"
                                                            wire:model.blur="productsList.{{ $index }}.quantity" aria-label="Quantity of {{ $item['name'] ?? 'item' }}"
                                                            wire:change="updateProductQuantity({{ $index }}, $event.target.value)"
                                                            class="ui-input ui-input-sm text-center" min="1"
                                                            style="width: 48px;">
                                                        @if($lineForm?->soldByStrip())
                                                            @php $units = \App\Support\Clinical\DrugCourse::units($item); @endphp
                                                            <small class="block leading-tight text-slate-500" style="font-size: 9px;">
                                                                strips
                                                                @if($units && !empty($item['pack_size']))
                                                                    · {{ $units }} {{ $lineForm->unitPlural() }}
                                                                @elseif(empty($item['pack_size']))
                                                                    <span class="block text-amber-700" title="Set {{ $lineForm->unitPlural() }} per strip on the Products page to have the strips worked out">strip size not set</span>
                                                                @endif
                                                            </small>
                                                        @endif
                                                    @else
                                                        <span class="inline-flex items-center rounded text-xs font-semibold bg-slate-100 text-slate-700 px-1 py-0.5" style="font-size: 10px;">
                                                            {{ $item['quantity'] }}
                                                        </span>
                                                    @endif
                                                </td>
                                                
                                                {{-- ⭐ EYE LATERALITY COLUMN --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif($eyeMode === 'none')
                                                        <small class="text-slate-600" style="font-size: 10px;">{{ $lineForm?->route() ?? 'Not for the eye' }}</small>
                                                    @elseif(!$isLocked)
                                                        <select class="ui-input ui-input-sm" style="min-width: 112px;"
                                                                wire:change="updateEye({{ $index }}, $event.target.value)" aria-label="Which eye for {{ $item['name'] ?? 'this drug' }}">
                                                            <option value="">{{ $eyeMode === 'optional' ? 'Not for the eye' : '-- Eye --' }}</option>
                                                            @foreach(\App\Enums\EyeLaterality::cases() as $eye)
                                                                <option value="{{ $eye->value }}" {{ ($item['eye'] ?? '') === $eye->value ? 'selected' : '' }}>
                                                                    {{ $eye->label() }}
                                                                </option>
                                                            @endforeach
                                                        </select>
                                                    @else
                                                        @if($item['eye'] ?? false)
                                                            @php
                                                                $eyeEnum = \App\Enums\EyeLaterality::tryFrom($item['eye']);
                                                            @endphp
                                                            @if($eyeEnum)
                                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $eyeEnum->badgeClass() }} px-1.5 py-0.5" style="font-size: 10px;">
                                                                    {{ $eyeEnum->abbreviation() }}
                                                                </span>
                                                            @else
                                                                <small class="text-slate-500" style="font-size: 10px;">{{ $item['eye'] }}</small>
                                                            @endif
                                                        @else
                                                            @if(!$isLocked)
                                                                <button type="button" 
                                                                        wire:click="editFrequency({{ $index }})"
                                                                        class="ui-button ui-button-sm ui-button-secondary py-0 px-1" style="font-size: 10px;">
                                                                    <i class="fas fa-eye"></i> Set
                                                                </button>
                                                            @else
                                                                <small class="text-slate-500 fst-italic" style="font-size: 10px;">N/A</small>
                                                            @endif
                                                        @endif
                                                    @endif
                                                </td>
                                                
                                                {{-- ⭐ FREQUENCY COLUMN --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif(!$isLocked)
                                                        <div class="flex items-center">
                                                            <select class="ui-input ui-input-sm mr-1" style="min-width: 110px;"
                                                                    wire:change="updateFrequency({{ $index }}, $event.target.value)" aria-label="How often to take {{ $item['name'] ?? 'this drug' }}">
                                                                <option value="">-- Select --</option>
                                                                @foreach(\App\Enums\ProductFrequency::options() as $value => $label)
                                                                    <option value="{{ $value }}" {{ ($item['frequency'] ?? '') === $value ? 'selected' : '' }}>
                                                                        {{ $label }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                            <button type="button" 
                                                                    wire:click="cancelFrequencyEdit"
                                                                    class="ui-button ui-button-sm ui-button-secondary py-0 px-1">
                                                                <i class="fas fa-times"></i>
                                                            </button>
                                                        </div>
                                                    @else
                                                        @if($item['frequency'] ?? false)
                                                            @php
                                                                $freqEnum = \App\Enums\ProductFrequency::tryFrom($item['frequency']);
                                                            @endphp
                                                            @if($freqEnum)
                                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $freqEnum->badgeClass() }} px-1.5 py-0.5" style="font-size: 10px;">
                                                                    {{ $freqEnum->abbreviation() }}
                                                                </span>
                                                            @else
                                                                <small class="text-slate-500" style="font-size: 10px;">{{ $item['frequency'] }}</small>
                                                            @endif
                                                        @else
                                                            @if(!$isLocked)
                                                                <button type="button" 
                                                                        wire:click="editFrequency({{ $index }})"
                                                                        class="ui-button ui-button-sm ui-button-secondary py-0 px-1" style="font-size: 10px;">
                                                                    <i class="fas fa-plus-circle"></i> Set
                                                                </button>
                                                            @else
                                                                <small class="text-slate-500 fst-italic" style="font-size: 10px;">Not set</small>
                                                            @endif
                                                        @endif
                                                    @endif
                                                </td>

                                                {{-- TREATMENT DURATION --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif($isLocked)
                                                        <small class="text-slate-500" style="font-size: 10px;">
                                                            {{ ($item['duration_unit'] ?? null) === 'until_finished'
                                                                ? 'Until finished'
                                                                : (($item['duration_value'] ?? null) ? $item['duration_value'].' '.($item['duration_unit'] ?? 'days') : 'Not set') }}
                                                        </small>
                                                    @else
                                                        <div class="flex items-center" style="gap: 3px;">
                                                            @if(($item['duration_unit'] ?? 'days') !== 'until_finished')
                                                                <input type="number" min="1"
                                                                    wire:model.blur="productsList.{{ $index }}.duration_value" aria-label="How long to take {{ $item['name'] ?? 'it' }}"
                                                                    class="ui-input ui-input-sm text-center"
                                                                    style="width: 48px;">
                                                            @endif
                                                            <select wire:model.live="productsList.{{ $index }}.duration_unit" aria-label="Duration unit"
                                                                class="ui-input ui-input-sm"
                                                                style="min-width: 84px;">
                                                                <option value="days">Days</option>
                                                                <option value="weeks">Weeks</option>
                                                                <option value="months">Months</option>
                                                                <option value="until_finished">Until finished</option>
                                                            </select>
                                                        </div>
                                                    @endif
                                                </td>
                                                
                                                @if($showPrices)
                                                <td class="py-1 px-1 align-middle"><small class="font-semibold" style="font-size: 11px;">{{ currency() }} {{ number_format($item['price'], 2) }}</small></td>
                                                @endif
                                                <td class="py-1 px-1 align-middle">
                                                    @if($isOthers && ! $isSettled)
                                                        @if($showPrices)<strong class="text-teal-700 font-semibold" style="font-size: 12px;">{{ currency() }} {{ number_format($billableLineTotal, 2) }}</strong>@endif
                                                        <small class="block text-slate-500" style="font-size: 9px;" title="Only the doctor who prescribed it can change or remove it">Another doctor's</small>
                                                    @elseif($isLocked)
                                                        @if($isRefunded)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-undo"></i> Refunded</span>
                                                        @elseif($isDispensed)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-green-100 text-green-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-check-circle"></i> Paid / Dispensed</span>
                                                        @elseif($isPurchased)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-sky-100 text-sky-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-pause-circle"></i> On Hold</span>
                                                        @endif
                                                        @if($showPrices)<small class="block text-slate-500" style="font-size: 9px;">({{ currency() }} {{ number_format($item['total'] ?? 0, 2) }})</small>@endif
                                                    @elseif($showPrices)
                                                        <strong class="text-teal-700 font-semibold" style="font-size: 12px;">{{ currency() }} {{ number_format($billableLineTotal, 2) }}</strong>
                                                    @else
                                                        <small class="text-slate-500" style="font-size: 10px;">To pay at the front desk</small>
                                                    @endif
                                                </td>
                                                
                                                {{-- ACTION --}}
                                                <td class="text-center py-1 px-1 align-middle">
                                                    @if(!$isLocked)
                                                        <button wire:click="removeProduct({{ $index }})"
                                                            class="ui-button ui-button-sm ui-button-danger py-0 px-1"
                                                            wire:confirm="Remove this product?" title="Remove item">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    @else
                                                        <i class="fas fa-lock text-slate-500" style="font-size: 11px;" title="{{ $isRefunded ? 'Refunded' : ($isDispensed ? 'Dispensed' : 'On hold') }}"></i>
                                                    @endif
                                                </td>
                                            </tr>
                                            @if($isDrug)
                                                @include('livewire.doctor.partials.drug-note-row', ['list' => 'products', 'index' => $index, 'line' => $item, 'locked' => $isLocked, 'colspan' => $showPrices ? 8 : 7])
                                            @endif
                                        @endforeach
                                    </tbody>
                                    @if($showPrices)
                                    <tfoot class="bg-slate-50 sticky-bottom" style="bottom: 0;">
                                        <tr>
                                            <th colspan="7" class="text-right py-1 align-middle" style="font-size: 11px;">New Prescription Total:</th>
                                            <th colspan="2" class="py-1 align-middle">
                                                <strong class="text-green-700 font-semibold" style="font-size: 13px;">
                                                    {{ currency() }} {{ number_format($this->calculateTotal(), 2) }}
                                                </strong>
                                            </th>
                                        </tr>
                                    </tfoot>
                                    @endif
                                </table>
                            </div>
                        @elseif(empty($outsideDrugs))
                            <div class="text-center py-4">
                                <i class="fas fa-prescription-bottle fa-2x text-slate-500 mb-2"></i>
                                <h6 class="text-slate-500 mb-1" style="font-size: 13px;">No prescription items yet</h6>
                                <p class="text-slate-500 mb-0" style="font-size: 11px;">Search for products on the left and click to add</p>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Drugs for the patient to buy at a pharmacy: not billed, not taken from stock (OutsidePrescription). --}}
                @if(count($outsideDrugs) > 0)
                    <div class="ui-panel mt-2">
                        <div class="ui-section-heading">
                            <h6 class="mb-0 font-semibold">
                                <i class="fas fa-store"></i> To buy at a pharmacy
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800 ml-2">{{ count($outsideDrugs) }}</span>
                            </h6>
                            <small class="text-slate-500">Printed on the prescription slip. Not billed here.</small>
                        </div>
                        <div class="ui-table-wrap">
                            <table class="ui-table ui-table-sm mb-0" style="font-size: 12px;">
                                <thead>
                                    <tr>
                                        <th width="3%" class="py-1">#</th>
                                        <th width="32%" class="py-1">Drug</th>
                                        <th width="18%" class="py-1">Eye</th>
                                        <th width="22%" class="py-1">Frequency</th>
                                        <th width="20%" class="py-1">Duration</th>
                                        <th width="5%" class="py-1 text-center"><span class="sr-only">Remove</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($outsideDrugs as $index => $drug)
                                        <tr wire:key="outside-drug-{{ $drug['id'] ?? 'new-' . $index }}-{{ $index }}">
                                            <td class="text-center py-1 px-1 align-middle">{{ $index + 1 }}</td>
                                            <td class="py-1 px-2 align-middle">
                                                <strong class="block" style="font-size: 12px; line-height: 1.1;">{{ $drug['name'] }}</strong>
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 font-semibold bg-amber-50 text-amber-800" style="font-size: 9px;">{{ $drug['product_id'] ? 'Out of stock' : 'Not stocked' }} · buy outside</span>
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                @php $outsideForm = \App\Support\Clinical\DrugCourse::form($drug); @endphp
                                                @if(\App\Enums\DosageForm::eyeMode($outsideForm) === 'none')
                                                    <small class="text-slate-600" style="font-size: 10px;">{{ $outsideForm->route() }}</small>
                                                @else
                                                <select wire:model="outsideDrugs.{{ $index }}.eye" class="ui-input ui-input-sm" style="min-width: 112px;" aria-label="Which eye for {{ $drug['name'] }}">
                                                    <option value="">Not for the eye</option>
                                                    @foreach(\App\Enums\EyeLaterality::cases() as $eye)
                                                        <option value="{{ $eye->value }}">{{ $eye->label() }}</option>
                                                    @endforeach
                                                </select>
                                                @endif
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                <select wire:model="outsideDrugs.{{ $index }}.frequency" class="ui-input ui-input-sm" style="min-width: 110px;" aria-label="How often to take {{ $drug['name'] }}">
                                                    <option value="">-- Select --</option>
                                                    @foreach(\App\Enums\ProductFrequency::options() as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                <div class="flex items-center" style="gap: 3px;">
                                                    @if(($drug['duration_unit'] ?? 'days') !== 'until_finished')
                                                        <input type="number" min="1" max="999" wire:model.blur="outsideDrugs.{{ $index }}.duration_value"
                                                            class="ui-input ui-input-sm text-center" style="width: 48px;" aria-label="How long to take {{ $drug['name'] }}">
                                                    @endif
                                                    <select wire:model.live="outsideDrugs.{{ $index }}.duration_unit" class="ui-input ui-input-sm" style="min-width: 84px;" aria-label="Duration unit">
                                                        <option value="days">Days</option>
                                                        <option value="weeks">Weeks</option>
                                                        <option value="months">Months</option>
                                                        <option value="until_finished">Until finished</option>
                                                    </select>
                                                </div>
                                            </td>
                                            <td class="text-center py-1 px-1 align-middle">
                                                @if(filled($drug['prescribed_by'] ?? null) && (int) $drug['prescribed_by'] !== (int) auth()->id())
                                                    <span class="text-xs text-slate-500" title="Only the doctor who prescribed it can remove it">Another doctor's</span>
                                                @else
                                                <button type="button" wire:click="removeOutsideDrug({{ $index }})" class="ui-button ui-button-sm ui-button-danger py-0 px-1" title="Remove {{ $drug['name'] }}" aria-label="Remove {{ $drug['name'] }}">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                                @endif
                                            </td>
                                        </tr>
                                        @include('livewire.doctor.partials.drug-note-row', ['list' => 'outside', 'index' => $index, 'line' => $drug, 'locked' => false, 'colspan' => 5])
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Compact Action Buttons --}}
                @if(count($productsList) > 0 || count($outsideDrugs) > 0)
                    <div class="mt-2 flex justify-between items-center gap-2 bg-white p-2 border border-slate-200 rounded-md shadow-xs">
                        <button wire:click="clearPrescription" wire:confirm="Clear all prescription items?"
                            class="ui-button ui-button-sm ui-button-danger font-semibold">
                            <i class="fas fa-trash mr-1"></i> Clear Unsaved Items
                        </button>
                        @if($consultationID && collect($outsideDrugs)->contains(fn ($d) => !empty($d['id'])))
                            <a href="{{ route('doctor.prescription.print', $consultationID) }}" target="_blank" rel="noopener"
                                class="ui-button ui-button-sm ui-button-secondary ml-auto">
                                <i class="fas fa-print mr-1"></i> Print slip
                            </a>
                        @endif
                        <button wire:click="savePrescription" class="ui-button ui-button-sm ui-button-primary px-6 font-semibold shadow-xs"
                            wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="savePrescription">
                                <i class="fas fa-paper-plane mr-1"></i> Save &amp; Send to Pharmacy / Cashier
                            </span>
                            <span wire:loading wire:target="savePrescription">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Saving...
                            </span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
        @include('livewire.doctor.partials.previous-medications')

        {{-- The rest of the plan (9 Dec 2026): moved here from the Consultation tab, so it stays open after the consultation locks. --}}
        <div class="mg-plan-grid">
            <div class="mg-plan-col">
                {{-- Management note: what the patient was told, printed on the visit card --}}
                <div class="ui-panel mb-4" data-tour="mg-note">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold"><i class="fas fa-comment-medical text-teal-700"></i> Management note</h6>
                        @if($consultationID && $this->managementNoteLocked)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700"><i class="fas fa-lock mr-1"></i> Locked</span>
                        @endif
                    </div>
                    <div class="p-5">
                        @if(! $consultationID)
                            <div class="text-sm text-slate-500">Save the consultation first: the note belongs to the visit.</div>
                        @elseif($this->managementNoteLocked)
                            {{-- Locked after 24 hours: the note stays as written; later advice is a signed, dated addendum (styled as the Clinical Notes addendum). --}}
                            <div class="clinical-notes-active">
                                <label class="font-semibold">
                                    Management Notes
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800 ml-2"><i class="fas fa-plus-circle"></i> Addendum</span>
                                </label>
                                @if($managementNote !== '')
                                    <div class="clinical-addendum-item clinical-addendum-item--original mb-2">
                                        <div class="clinical-addendum-item__meta"><span><i class="fas fa-file-medical"></i> Original note</span></div>
                                        <div class="clinical-addendum-item__note">{{ $managementNote }}</div>
                                    </div>
                                @endif
                                @if(($managementGroups = $this->groupedManagementAddenda)->isNotEmpty())
                                    <div class="clinical-addenda-list mb-4">
                                        @foreach($managementGroups as $addendumGroup)
                                            <div class="clinical-addendum-item" wire:key="mg-addendum-{{ $addendumGroup['addenda']->first()->id }}">
                                                <div class="clinical-addendum-item__meta">
                                                    <span><i class="fas fa-user-md"></i> {{ $addendumGroup['user']->name ?? 'Unknown user' }}</span>
                                                    <span>
                                                        {{ $addendumGroup['started_at']->format('d M Y h:i A') }}
                                                        @if($addendumGroup['started_at']->ne($addendumGroup['ended_at']))
                                                            &ndash; {{ $addendumGroup['ended_at']->format('d M Y h:i A') }}
                                                        @endif
                                                    </span>
                                                </div>
                                                <div class="clinical-addendum-group">
                                                    @foreach($addendumGroup['addenda'] as $addendum)
                                                        <div class="clinical-addendum-item__note">{{ $addendum->note }}</div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                <textarea wire:model="managementAddendum" aria-label="Management addendum" rows="5" maxlength="2000"
                                    class="ui-input clinical-notes-textarea @error('managementAddendum') is-invalid @enderror"
                                    placeholder="Add a signed addendum, advice change, or follow-up note..."></textarea>
                                @error('managementAddendum') <div class="ui-error">{{ $message }}</div> @enderror
                                <div class="flex items-center justify-between mt-1 gap-2">
                                    <small class="text-green-700">Stored separately with the author and timestamp; the original note cannot be overwritten.</small>
                                    <button type="button" wire:click="addManagementAddendum" wire:loading.attr="disabled" wire:target="addManagementAddendum" class="ui-button ui-button-sm ui-button-primary shrink-0">
                                        <i class="fas fa-plus-circle"></i> Add addendum
                                    </button>
                                </div>
                            </div>
                        @else
                            <textarea wire:model="managementNote" aria-label="Management note" rows="4" maxlength="2000"
                                class="ui-input @error('managementNote') is-invalid @enderror"
                                placeholder="What the patient was told, e.g. Advised lubricants four times a day, review in 3 months."></textarea>
                            @error('managementNote') <div class="ui-error">{{ $message }}</div> @enderror
                            <div class="flex items-center justify-between mt-2 gap-2">
                                <small class="text-slate-500">Printed on the visit card.</small>
                                <button type="button" wire:click="saveManagementNote" wire:loading.attr="disabled" wire:target="saveManagementNote" class="ui-button ui-button-sm ui-button-primary">
                                    <i class="fas fa-save"></i> Save note
                                </button>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Investigations and referral --}}
                <div data-tour="mg-referral">
                {{-- Diagnostic Scans add-on: order scans; they wait at the Scan Desk to be paid --}}
                @if(\App\Livewire\Scans\ConsultationScansComponent::allowed())
                    <livewire:scans.consultation-scans-component :patient-id="$patient->id" :consultation-id="$consultationID ? (int) $consultationID : null" :key="'consult-scans-'.$patient->id" />
                @endif


                    @if($canReferrals && $consultationID)
                        <div class="ui-panel mb-4">
                            <div class="ui-section-heading">
                                <h6 class="mb-0 font-semibold"><i class="fas fa-share-square text-teal-700"></i> Referral</h6>
                            </div>
                            <div class="p-5 flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm text-slate-500">A referral letter filled in from this visit: add where to and why.</span>
                                <a href="{{ route('doctor.referrals', ['consultation' => $consultationID]) }}" class="ui-button ui-button-sm ui-button-secondary">
                                    <i class="fas fa-paper-plane"></i> Write referral letter
                                </a>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Follow-up and recall --}}
            <div class="mg-plan-col" data-tour="mg-followup">
                @if($canAppointments)
                {{-- The patient's next booked appointment --}}
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold">
                            <i class="fas fa-calendar-check text-teal-700"></i> Upcoming Appointment
                        </h6>
                    </div>
                    <div class="p-5">
                        @if($upcomingAppointment)
                            <div class="flex justify-between items-start">
                                <div>
                                    <div class="font-semibold text-slate-900">{{ $upcomingAppointment->title }}</div>
                                    <div class="text-sm text-slate-500">
                                        {{ $upcomingAppointment->scheduled_at->format('M d, Y') }} at {{ $upcomingAppointment->scheduled_at->format('h:i A') }}
                                    </div>
                                    @if($upcomingAppointment->notes)
                                        <div class="text-sm text-slate-500 mt-2">{{ $upcomingAppointment->notes }}</div>
                                    @endif
                                </div>
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">{{ $upcomingAppointment->status }}</span>
                            </div>
                        @else
                            <div class="text-slate-500 text-sm">No upcoming appointment booked for this patient.</div>
                        @endif
                    </div>
                </div>
                @endif

                {{-- Next routine eye exam: the recall SMS goes out ahead of it (when the clinic switches it on) --}}
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold"><i class="fas fa-calendar-alt text-teal-700"></i> Next Routine Eye Exam</h6>
                        @if($patient->next_exam_due_on)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">Due {{ $patient->next_exam_due_on->format('d M Y') }}</span>
                        @endif
                    </div>
                    <div class="p-5">
                        <div class="flex flex-wrap items-center">
                            <input type="date" wire:model="nextExamDueOn" aria-label="Next examination due on" min="{{ today()->addDay()->toDateString() }}"
                                   class="ui-input ui-input-sm mr-2 mb-2 @error('nextExamDueOn') is-invalid @enderror" style="max-width:170px" aria-label="Next eye exam due">
                            <button type="button" wire:click="saveNextExamDue" class="ui-button ui-button-sm ui-button-primary mr-2 mb-2"><i class="fas fa-save"></i> Save</button>
                            <span class="text-sm text-slate-500 mr-2 mb-2">or in</span>
                            @foreach([6 => '6 months', 12 => '1 year', 24 => '2 years'] as $months => $label)
                                <button type="button" wire:click="setNextExamIn({{ $months }})" class="ui-button ui-button-sm ui-button-secondary mr-1 mb-2">{{ $label }}</button>
                            @endforeach
                            @if($patient->next_exam_due_on)
                                <button type="button" wire:click="clearNextExamDue" class="ui-button ui-button-sm ui-button-link text-red-700 mb-2">Clear</button>
                            @endif
                        </div>
                        @error('nextExamDueOn') <div class="text-red-700 text-sm">{{ $message }}</div> @enderror
                        <div class="text-sm text-slate-500">
                            @if($patient->next_exam_due_on && $patient->clinical_recall_sent_for?->equalTo($patient->next_exam_due_on))
                                <i class="fas fa-check text-green-700"></i> Recall text sent for this date.
                            @else
                                The patient is texted before this date if the clinic has "Eye Exam Due" switched on in SMS templates, unless they are already booked.
                            @endif
                        </div>
                    </div>
                </div>

                @if($canAppointments)
                <div class="border-t border-slate-200 pt-4" x-data="{showAppointment:@js($showAppointmentSection)}">
                    <div class="mb-2">
                        <button type="button" @click="showAppointment=!showAppointment" :class="showAppointment?'ui-button-secondary':'ui-button-secondary'" class="ui-button ui-button-sm w-full font-semibold shadow-sm ui-button-secondary">
                            <i class="fas" :class="showAppointment?'fa-minus-circle':'fa-calendar-plus'"></i><span x-text="showAppointment?'Hide Appointment Form':'Schedule Follow-up Appointment'"></span>
                        </button>
                    </div>

                        <template x-if="showAppointment"><div class="border border-slate-200 rounded-md p-4 bg-slate-50" style="animation:slideDown .3s ease-out;">
                                @include('components.appointment-quick-followup')
                        </div></template>
                </div>
                @endif
            </div>
        </div>

        {{-- End of the visit --}}
        @if($consultationID)
            <div class="mg-finish" data-tour="mg-finish">
                <span class="text-sm text-slate-600"><i class="fas fa-check-circle text-green-700"></i> Prescription, follow-up and note done?</span>
                <button type="button" wire:click="finishVisit" class="ui-button ui-button-sm ui-button-primary">
                    {{ ($canDocuments ?? false) ? 'Finish: Clinical Documents' : 'Finish visit' }} <i class="fas fa-arrow-right ml-1"></i>
                </button>
            </div>
        @endif
    </div>
