<div class="clinic-ui ui-page">
@include('livewire.optical.partials.order-ui')
<div>
    <x-ui.page-header title="Products" description="Drugs, drops and everything else you charge for, with prices, batches and stock.">
        @if($hasLegacyMedications)<x-ui.button :href="route('admin.legacy-medication-names')"><i class="fas fa-link" aria-hidden="true"></i>Previous software names</x-ui.button>@endif
        <x-ui.button wire:click="toggleLensCatalog" aria-pressed="{{ $showLensCatalog ? 'true' : 'false' }}"><i class="fas fa-glasses" aria-hidden="true"></i>Lens catalog</x-ui.button>
        @if(\App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT))
        <x-ui.menu label="Import / export">
            <button type="button" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv" class="ui-menu-item" role="menuitem"><i class="fas fa-download" aria-hidden="true"></i>{{ count($selectedProductIds) ? 'Export '.count($selectedProductIds).' selected' : 'Export CSV' }}</button>
            <button type="button" wire:click="$toggle('showImportPanel')" class="ui-menu-item" role="menuitem"><i class="fas fa-file-import" aria-hidden="true"></i>Import CSV</button>
            <button type="button" wire:click="downloadTemplate" class="ui-menu-item" role="menuitem"><i class="fas fa-file-download" aria-hidden="true"></i>Download template</button>
        </x-ui.menu>
        @endif
        @if(!$showForm)
            <x-ui.button variant="primary" wire:click="showAddForm"><i class="fas fa-plus" aria-hidden="true"></i>Add product</x-ui.button>
        @endif
    </x-ui.page-header>

    <div class="content">
        <div class="w-full">

            @if($showLensCatalog)
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h3 class="font-semibold"><i class="fa fa-glasses mr-2"></i>Lens Catalog</h3>
                        <div class="ml-auto flex items-center gap-1">
                            <button type="button" class="ui-button ui-button-secondary" wire:click="addCommonLensTypes" title="Single vision, bifocal and progressive in the usual coatings; only the ones you do not have yet"><i class="fas fa-plus" aria-hidden="true"></i> Add common lens types</button>
                            <button type="button" class="ui-button ui-button-secondary" wire:click="toggleLensCatalog"><i class="fas fa-times"></i></button>
                        </div>
                    </div>
                    <div class="p-5">
                        <form wire:submit="saveLensOption" class="flex flex-wrap -mx-2 items-end mb-6">
                            <div class="w-full md:w-4/12 px-2">
                                <div class="mb-4 md:mb-0">
                                    <label for="products-lensstate-family">Lens Family <span class="text-red-700">*</span></label>
                                    <select id="products-lensstate-family" wire:model="lensState.family" class="ui-input @error('family') is-invalid @enderror">
                                        <option value="">Select family...</option>
                                        @foreach(\App\Models\LensOption::FAMILIES as $family)
                                            <option value="{{ $family }}">{{ $family }}</option>
                                        @endforeach
                                    </select>
                                    @error('family') <div class="ui-error">{{ $message }}</div> @enderror
                                </div>
                            </div>
                            <div class="w-full md:w-5/12 px-2">
                                <div class="mb-4 md:mb-0">
                                    <label for="products-lensstate-display-name">Display Name <span class="text-red-700">*</span></label>
                                    <input id="products-lensstate-display-name" type="text" wire:model="lensState.display_name"
                                           class="ui-input @error('display_name') is-invalid @enderror"
                                           placeholder="e.g. SV Blue Block">
                                    @error('display_name') <div class="ui-error">{{ $message }}</div> @enderror
                                </div>
                            </div>
                            <div class="w-full md:w-3/12 px-2">
                                <button type="submit" class="ui-button ui-button-primary">
                                    <i class="fa fa-save mr-1"></i>{{ $editingLensOption ? 'Update' : 'Add' }} Option
                                </button>
                                @if($editingLensOption)
                                    <button type="button" wire:click="cancelLensOption" class="ui-button ui-button-secondary">Cancel</button>
                                @endif
                            </div>
                        </form>

                        <div class="flex flex-wrap -mx-2">
                            @foreach(\App\Models\LensOption::FAMILIES as $family)
                                <div class="w-full lg:w-4/12 px-2 mb-4">
                                    <div class="ui-panel h-full mb-0">
                                        <div class="ui-section-heading"><strong>{{ $family }}</strong></div>
                                        <div class="overflow-hidden rounded-md border border-slate-200 bg-white">
                                            @forelse($lensOptions->where('family', $family) as $lensOption)
                                                <div class="list-group-item block w-full border-b border-slate-100 px-3 text-left flex justify-between items-center py-2">
                                                    <span>{{ $lensOption->display_name }}</span>
                                                    <div class="inline-flex flex-wrap gap-1">
                                                        <button type="button" wire:click="editLensOption({{ $lensOption->id }})" class="ui-button ui-button-secondary" title="Edit">
                                                            <i class="fa fa-edit"></i>
                                                        </button>
                                                        <button type="button" wire:click="deleteLensOption({{ $lensOption->id }})"
                                                                wire:confirm="Remove this lens option? Existing refraction records will remain unchanged."
                                                                class="ui-button ui-button-danger" title="Delete">
                                                            <i class="fa fa-trash"></i>
                                                        </button>
                                                    </div>
                                                </div>
                                            @empty
                                                <div class="list-group-item block w-full border-b border-slate-100 px-3 py-2 text-left text-slate-500">No options configured.</div>
                                            @endforelse
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <small class="text-slate-500">Changes affect future selections only. Existing refraction values remain stored in the current lensType field.</small>
                    </div>
                </div>
            @endif

            @if($showImportPanel)
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h3 class="font-semibold">
                            <i class="fa fa-file-import mr-2"></i>Import Products from CSV
                        </h3>
                        <div class="ml-auto flex items-center gap-1">
                            <button type="button" class="ui-button ui-button-secondary" wire:click="clearImport">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                    </div>
                    <div class="p-5">
                        @if($importResults)
                            <div class="ui-tiles ui-tiles--auto">
                                <div>
                                    <div class="ui-tile ui-tile--good"><span class="ui-tile__label"><i class="fas fa-check-circle" aria-hidden="true"></i>Imported</span><span class="ui-tile__value">{{ $importResults['imported'] }}</span></div>
                                </div>
                                <div>
                                    <div class="ui-tile ui-tile--neutral"><span class="ui-tile__label"><i class="fas fa-forward" aria-hidden="true"></i>Skipped</span><span class="ui-tile__value">{{ $importResults['skipped'] }}</span></div>
                                </div>
                                <div>
                                    <div class="ui-tile ui-tile--danger"><span class="ui-tile__label"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i>Errors</span><span class="ui-tile__value">{{ count($importResults['errors']) }}</span></div>
                                </div>
                            </div>
                            @if(count($importResults['errors']) > 0)
                                <div class="rounded-lg border px-3 py-2 text-sm border-amber-200 bg-amber-50 text-amber-900">
                                    <strong>Rows needing attention:</strong>
                                    <ul class="mb-0 mt-2">
                                        @foreach($importResults['errors'] as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            <button class="ui-button ui-button-primary ui-button-sm" wire:click="clearImport">
                                <i class="fa fa-check mr-1"></i>Done
                            </button>
                        @else
                            <div class="flex flex-wrap -mx-2">
                                <div class="w-full md:w-7/12 px-2">
                                    <p class="text-slate-500 mb-2">
                                        Required columns: <code>name</code>, <code>category</code>,
                                        <code>quantity</code>, <code>cost_price</code>, <code>selling_price</code>.
                                        Drugs (and categories set to keep them) also need <code>batch_number</code>,
                                        <code>manufacture_date</code> and <code>expiry_date</code>; other rows leave them empty.
                                    </p>
                                    <p class="text-slate-500 mb-0">
                                        Category may be the category name or ID. Dates should be <code>YYYY-MM-DD</code>.
                                        Existing product names or batch numbers are skipped with row errors.
                                    </p>
                                </div>
                                <div class="w-full md:w-5/12 px-2">
                                    <div class="block">
                                        <input type="file" data-max-kb="{{ \App\Support\UploadLimits::CLINIC_KB }}"
                                               class="block w-full text-sm @error('importFile') is-invalid @enderror"
                                               id="productImportFile"
                                               accept=".csv,text/csv,text/plain"
                                               wire:model.live="importFile">
                                        <label class="hidden" for="productImportFile">
                                            {{ $importFile ? $importFile->getClientOriginalName() : 'Choose CSV file' }}
                                        </label>
                                        @error('importFile') <span class="ui-error block">{{ $message }}</span> @enderror
                                    </div>
                                    <div class="mt-4 flex" style="gap:.5rem;">
                                        <button class="ui-button ui-button-primary"
                                                wire:click="importCsv"
                                                wire:loading.attr="disabled"
                                                wire:target="importCsv,importFile"
                                                {{ !$importFile ? 'disabled' : '' }}>
                                            <span wire:loading.remove wire:target="importCsv">
                                                <i class="fa fa-upload mr-1"></i>Run Import
                                            </span>
                                            <span wire:loading wire:target="importCsv">
                                                <i class="fa fa-spinner fa-spin mr-1"></i>Importing...
                                            </span>
                                        </button>
                                        <button class="ui-button ui-button-secondary" wire:click="downloadTemplate">
                                            <i class="fa fa-file-download mr-1"></i>Template
                                        </button>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Inline Add/Edit Form --}}
            @if($showForm)
                <div class="oo-overlay" wire:click="cancelForm" aria-hidden="true"></div>
                <aside class="oo-drawer" style="width:min(720px,100vw)" role="dialog" aria-modal="true" aria-labelledby="product-form-title" tabindex="-1"
                       x-data x-init="$el.focus()" x-on:keydown.escape.window="$wire.cancelForm()">
                    <header class="oo-drawer-head">
                        <div>
                            <h2 id="product-form-title">{{ $editingProduct ? 'Edit '.$editingProduct->name : 'Add a product' }}</h2>
                            @if($editingProduct)
                                @php $epExpired = ! $editingProduct->made_to_order && $editingProduct->expiry_date?->startOfDay()->lt(today()); @endphp
                                <div class="flex flex-wrap items-center gap-2 text-xs ui-muted">
                                    <span class="oo-badge oo-b-teal">{{ $editingProduct->category->name ?? 'No category' }}</span>
                                    @if($editingProduct->made_to_order)<span class="oo-badge oo-b-grey">{{ $this->isService ? 'Not stocked' : 'Made to order' }}</span>
                                    @elseif($epExpired)<span class="oo-badge oo-b-red">Expired</span>
                                    @elseif((int) $editingProduct->quantity <= 0)<span class="oo-badge oo-b-red">Out of stock</span>
                                    @else<span class="oo-badge oo-b-green">{{ $editingProduct->quantity }} in stock</span>@endif
                                    @if($editingProduct->refundable_after_consultation)<span class="oo-badge oo-b-amber">Refundable after consultation</span>@endif
                                    <span>Part payment: {{ $editingProduct->category?->part_payment ? ((int) $editingProduct->category->part_payment_min_percent > 0 ? 'on, '.$editingProduct->category->part_payment_min_percent.'% now' : 'on') : 'off' }} (set on the category)</span>
                                </div>
                            @endif
                        </div>
                        <button type="button" class="oo-x" wire:click="cancelForm" aria-label="Close">&times;</button>
                    </header>

                    <form wire:submit="{{ $editingProduct ? 'updateProduct' : 'createProduct' }}" class="flex min-h-0 flex-1 flex-col">
                        <style>
                            /* One two-column grid for every field, in this order: Name | Category, (drug Form | Pack),
                               Cost | Selling, Margin | Batch, then the stock block beside the two dates. */
                            .pf-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:16px}
                            .pf-form .flex.flex-wrap.-mx-2{display:contents}
                            .pf-form .flex.flex-wrap.-mx-2>div{width:auto;max-width:none;padding:0}
                            .pf-form .px-2{order:50}
                            .pf-form>div:not(.flex){grid-column:1/-1}
                            .pf-form label{display:block;margin-bottom:4px}
                            .pf-form .px-2:has([id$="-name"]){order:1}
                            .pf-form .px-2:has([id$="-category-id"]){order:2}
                            .pf-form .px-2:has([id$="-dosage-form"]){order:3}
                            .pf-form .px-2:has([id$="-pack-size"]){order:4}
                            .pf-form .px-2:has([id$="-cost-price"]){order:5}
                            .pf-form .px-2:has([id$="-selling-price"]){order:6}
                            .pf-form .px-2:has([id$="-profit-margin"]){order:7}
                            .pf-form .px-2:has([id$="-batch-number"]){order:8}
                            .pf-form .px-2:has(#made-to-order){order:9;grid-row:span 2}
                            .pf-form .px-2:has([id$="-manufacture-date"]){order:10}
                            .pf-form .px-2:has([id$="-expiry-date"]){order:11}
                            .pf-form .pf-full{grid-column:1/-1;order:12}
                            @media(max-width:520px){.pf-form{grid-template-columns:1fr}.pf-form .px-2:has(#made-to-order){grid-row:auto}}
                        </style>
                        <div class="flex-1 overflow-y-auto">
                        <div class="p-5 pf-form">
                            <div class="flex flex-wrap -mx-2">
                                <div class="w-full md:w-4/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-name">Name <span class="text-red-700">*</span></label>
                                        <input id="products-state-name" type="text" wire:model.blur="state.name"
                                               class="ui-input @error('name') is-invalid @enderror"
                                               placeholder="Product name">
                                        @error('name') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                @if($this->tracksBatchExpiry)
                                <div class="w-full md:w-4/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-batch-number">Batch Number <span class="text-red-700">*</span></label>
                                        <input id="products-state-batch-number" type="text" wire:model="state.batch_number"
                                               class="ui-input @error('batch_number') is-invalid @enderror"
                                               placeholder="e.g., BTH001">
                                        @error('batch_number') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>
                                @endif

                                <div class="w-full md:w-4/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-category-id">Clinic Category</label>
                                        <select id="products-state-category-id" wire:model.live="state.category_id"
                                                class="ui-input @error('category_id') is-invalid @enderror">
                                            <option value="">-- Select clinic category --</option>
                                            @foreach($categories as $cat)
                                                <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                            @endforeach
                                        </select>
                                        @if(! empty($state['category_id']))
                                            <small class="text-slate-500">{{ $this->tracksBatchExpiry ? 'Needs a batch number and manufacture and expiry dates.' : 'No batch number or dates for this category.' }}</small>
                                        @endif
                                        @error('category_id') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>
                            </div>

                            @if($this->isDrug)
                                {{-- Drug form (24 Nov 2026): decides what the doctor's prescription line asks for. --}}
                                <div class="flex flex-wrap -mx-2">
                                    <div class="w-full md:w-4/12 px-2">
                                        <div class="mb-4">
                                            <label for="products-state-dosage-form">Form</label>
                                            <select id="products-state-dosage-form" wire:model.live="state.dosage_form" class="ui-input @error('dosage_form') is-invalid @enderror">
                                                <option value="">Not set</option>
                                                @foreach(\App\Enums\DosageForm::options() as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <small class="text-slate-500">Drops and ointments ask which eye; tablets ask the dose and meal timing instead.</small>
                                            @error('dosage_form') <span class="ui-error">{{ $message }}</span> @enderror
                                        </div>
                                    </div>
                                    @if($this->soldByStrip)
                                        <div class="w-full md:w-4/12 px-2">
                                            <div class="mb-4">
                                                <label for="products-state-pack-size">{{ ($state['dosage_form'] ?? '') === 'capsule' ? 'Capsules' : 'Tablets' }} per strip</label>
                                                <input id="products-state-pack-size" type="number" min="1" max="1000" wire:model="state.pack_size"
                                                       class="ui-input @error('pack_size') is-invalid @enderror" placeholder="e.g. 10">
                                                <small class="text-slate-500">Stock, price and quantity are per strip. The prescription works out how many strips a course needs.</small>
                                                @error('pack_size') <span class="ui-error">{{ $message }}</span> @enderror
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            <div class="flex flex-wrap -mx-2">
                                <div class="w-full md:w-3/12 px-2 {{ $this->isService ? 'pf-full' : '' }}">
                                    <div class="mb-4">
                                        @if($this->isService)
                                            <span class="block">Quantity</span>
                                            <p class="block w-full py-2 text-slate-500">A service is not stocked: no batch, quantity or expiry needed.</p>
                                            <div class="mt-2 rounded-lg border border-slate-200 p-3" data-tour="product-service-refund">
                                                @if($this->canSetServiceRefunds)
                                                    <div class="flex items-center gap-2">
                                                        <input type="checkbox" class="rounded border-slate-300 text-teal-700" id="refund-after-consultation" wire:model="state.refundable_after_consultation">
                                                        <label class="font-semibold" for="refund-after-consultation">Refundable after the doctor has seen the patient</label>
                                                    </div>
                                                    <small class="mt-1 block text-xs text-slate-500">
                                                        Off: once the doctor saves a consultation, this fee is locked and can't be refunded. On: it can still be refunded on Sales Records,
                                                        with the usual approval, and each refund is recorded for you. To allow it for every service at once, use Settings &rarr; Receipts &amp; Payments.
                                                    </small>
                                                @else
                                                    <span class="text-sm">Refund after the doctor has seen the patient: <strong>{{ !empty($state['refundable_after_consultation']) ? 'allowed' : 'not allowed' }}</strong></span>
                                                    <small class="mt-1 block text-xs text-slate-500">The owner sets this.</small>
                                                @endif
                                            </div>
                                        @else
                                        @if(empty($state['made_to_order']))
                                            <label for="products-state-quantity">Quantity <span class="text-red-700">*</span></label>
                                            <input id="products-state-quantity" type="number" min="0" wire:model="state.quantity"
                                                   class="ui-input @error('quantity') is-invalid @enderror"
                                                   placeholder="0">
                                            @error('quantity') <span class="ui-error">{{ $message }}</span> @enderror
                                        @else
                                            <span class="block">Quantity</span>
                                            <p class="block w-full py-2 text-slate-500">Not counted</p>
                                        @endif
                                        <div class="flex items-center gap-2 mt-1">
                                            <input type="checkbox" class="rounded border-slate-300 text-teal-700" id="made-to-order" wire:model.live="state.made_to_order">
                                            <label class="" for="made-to-order">Made to order (not stocked)</label>
                                        </div>
                                        <small class="mt-1 block text-xs text-slate-500">For lenses ordered per job from a lab. Sold and billed at these prices, never counted in stock.</small>
                                        @if(!empty($state['made_to_order']) && $editingProduct && !$editingProduct->made_to_order && $editingProduct->quantity > 0)
                                            <small class="mt-1 block text-xs text-amber-600">Saving clears the current quantity of {{ $editingProduct->quantity }}. The old number is kept in the audit trail.</small>
                                        @endif
                                        @if(empty($state['made_to_order']))
                                            {{-- Low stock from this quantity down, at this branch. --}}
                                            <label for="products-state-reorder-level" class="mt-2 block">Reorder at</label>
                                            <input id="products-state-reorder-level" type="number" min="0" wire:model="state.reorder_level"
                                                   class="ui-input @error('reorder_level') is-invalid @enderror" placeholder="10">
                                            @error('reorder_level') <span class="ui-error">{{ $message }}</span> @enderror
                                        @endif
                                        @endif
                                    </div>
                                </div>

                                <div class="w-full md:w-3/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-cost-price">Cost Price @unless($this->isService)<span class="text-red-700">*</span>@endunless</label>
                                        <input id="products-state-cost-price" type="number" step="0.01" min="0" wire:model.blur="state.cost_price"
                                               class="ui-input @error('cost_price') is-invalid @enderror"
                                               placeholder="0.00">
                                        @error('cost_price') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                <div class="w-full md:w-3/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-selling-price">Selling Price <span class="text-red-700">*</span></label>
                                        <input id="products-state-selling-price" type="number" step="0.01" min="0" wire:model.blur="state.selling_price"
                                               class="ui-input @error('selling_price') is-invalid @enderror"
                                               placeholder="0.00">
                                        @error('selling_price') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                <div class="w-full md:w-3/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-profit-margin">Profit Margin</label>
                                        <div class="flex items-stretch">
                                            <input id="products-state-profit-margin" type="number" step="0.01" min="0"
                                                   wire:model.blur="state.profit_margin"
                                                   class="ui-input"
                                                   placeholder="e.g. 20">
                                            <div class="flex">
                                                <span class="flex items-center border border-slate-300 bg-slate-50 px-2 text-sm text-slate-600">%</span>
                                            </div>
                                        </div>
                                        <small class="text-slate-500">Updates selling price when cost price is set.</small>
                                    </div>
                                </div>
                            </div>

                            @if($this->tracksBatchExpiry)
                            <div class="flex flex-wrap -mx-2">
                                <div class="w-full md:w-6/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-manufacture-date">Manufacture Date <span class="text-red-700">*</span></label>
                                        <input id="products-state-manufacture-date" type="date" wire:model="state.manufacture_date"
                                               class="ui-input @error('manufacture_date') is-invalid @enderror">
                                        @error('manufacture_date') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                <div class="w-full md:w-6/12 px-2">
                                    <div class="mb-4">
                                        <label for="products-state-expiry-date">Expiry Date <span class="text-red-700">*</span></label>
                                        <input id="products-state-expiry-date" type="date" wire:model="state.expiry_date"
                                               class="ui-input @error('expiry_date') is-invalid @enderror">
                                        @error('expiry_date') <span class="ui-error">{{ $message }}</span> @enderror
                                    </div>
                                </div>
                            </div>
                            @endif
                        </div>

                        </div>
                        <footer class="oo-drawer-foot">
                            @if($editingProduct)<button type="button" class="oo-btn danger" style="margin-right:auto" wire:click="confirmDelete({{ $editingProduct->id }})">Delete</button>@endif
                            <button type="button" wire:click="cancelForm" class="oo-btn">Cancel</button>
                            <button type="submit" class="oo-btn primary" wire:loading.attr="disabled" wire:target="createProduct,updateProduct">
                                {{ $editingProduct ? 'Save changes' : 'Add product' }}
                            </button>
                        </footer>
                    </form>
                </aside>
            @endif


            {{-- Tabs Card --}}
            <div class="ui-panel">
                <div class="ui-section-heading !p-0 !border-b-0">
                    <ul class="flex flex-wrap border-b border-slate-200" role="tablist">
                        <li class="">
                            <a class="block px-3 py-2 {{ $activeTab === 'all' ? 'active' : '' }}"
                               wire:click.prevent="$set('activeTab', 'all')"
                               href="#" role="tab">
                                <i class="fa fa-boxes mr-1"></i>
                                All Products
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-teal-100 text-teal-800 ml-2">{{ $stats['total'] }}</span>
                            </a>
                        </li>
                        <li class="">
                            <a class="block px-3 py-2 {{ $activeTab === 'low-stock' ? 'active' : '' }}"
                               wire:click.prevent="$set('activeTab', 'low-stock')"
                               href="#" role="tab">
                                <i class="fa fa-exclamation-triangle mr-1"></i>
                                Low Stock
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800 ml-2">{{ $stats['low_stock'] }}</span>
                            </a>
                        </li>
                        <li class="">
                            <a class="block px-3 py-2 {{ $activeTab === 'expiring' ? 'active' : '' }}"
                               wire:click.prevent="$set('activeTab', 'expiring')"
                               href="#" role="tab">
                                <i class="fa fa-clock mr-1"></i>
                                Expiring Soon (4 Months)
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800 ml-2">{{ $stats['expiring'] }}</span>
                            </a>
                        </li>
                        <li class="">
                            <a class="block px-3 py-2 {{ $activeTab === 'expired' ? 'active' : '' }}"
                               wire:click.prevent="$set('activeTab', 'expired')"
                               href="#" role="tab">
                                <i class="fa fa-times-circle mr-1"></i>
                                Expired
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-red-100 text-red-800 ml-2">{{ $stats['expired'] }}</span>
                            </a>
                        </li>
                        @if($stats['missing_batch'] > 0 || $activeTab === 'missing-batch')
                            <li class="">
                                <a class="block px-3 py-2 {{ $activeTab === 'missing-batch' ? 'active' : '' }}"
                                   wire:click.prevent="$set('activeTab', 'missing-batch')"
                                   href="#" role="tab" title="Drugs (and categories set to keep them) with no batch number, manufacture date or expiry date">
                                    <i class="fa fa-barcode mr-1"></i>
                                    Missing batch/expiry
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800 ml-2">{{ $stats['missing_batch'] }}</span>
                                </a>
                            </li>
                        @endif
                        @if($stats['no_form'] > 0 || $activeTab === 'no-form')
                            <li class="">
                                <a class="block px-3 py-2 {{ $activeTab === 'no-form' ? 'active' : '' }}"
                                   wire:click.prevent="$set('activeTab', 'no-form')"
                                   href="#" role="tab" title="Drugs whose form (drops, tablet...) is not set">
                                    <i class="fa fa-pills mr-1"></i>
                                    Drugs with no form
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700 ml-2">{{ $stats['no_form'] }}</span>
                                </a>
                            </li>
                        @endif
                    </ul>
                </div>

                <div class="p-5">
                    @if(count($selectedProductIds) > 0)
                        <div class="rounded-lg border px-3 py-2 text-sm border-sky-200 bg-sky-50 text-sky-900 flex items-center justify-between">
                            <div>
                                <i class="fa fa-check-square mr-1"></i>
                                <strong>{{ count($selectedProductIds) }}</strong> product(s) selected
                                @if($products->total() > 1 && count($selectedProductIds) < $products->total())
                                    <span class="text-sky-700">· ticks on other pages are kept ·</span>
                                    <button type="button" class="font-semibold text-sky-800 underline" wire:click="selectAllMatching">Select all {{ $products->total() }}</button>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-1">
                                @if($activeTab === 'no-form')
                                    <select class="ui-input ui-input-sm !w-44" aria-label="Set the form of the selected drugs"
                                            x-on:change="if ($event.target.value) { $wire.setFormForSelected($event.target.value); $event.target.value = '' }">
                                        <option value="">Set form to…</option>
                                        @foreach(\App\Enums\DosageForm::options() as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                @if(\App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT))
                                    <button type="button" class="ui-button ui-button-sm ui-button-secondary" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv">
                                        <i class="fas fa-download mr-1"></i>Export selected
                                    </button>
                                @endif
                                <button class="ui-button ui-button-sm ui-button-danger"
                                        wire:click="deleteSelected"
                                        wire:confirm="Delete the {{ count($selectedProductIds) }} selected product(s), including any ticked on other pages? This cannot be undone.">
                                    <i class="fa fa-trash mr-1"></i>Delete Selected
                                </button>
                                <button class="ui-button ui-button-sm ui-button-secondary" wire:click="clearSelection">
                                    Clear
                                </button>
                            </div>
                        </div>
                    @endif

                    {{-- Search Form --}}
                    <div class="mb-4 grid gap-3 sm:grid-cols-[2fr_1fr]">
                        <div>
                            <label for="products-search" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Search</label>
                            <div class="relative">
                                <i class="fas fa-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true"></i>
                                <input id="products-search" type="search" wire:model.live.debounce.500ms="searchTerm" class="ui-input !pl-9"
                                       placeholder="Name or batch number{{ $searchByCategory ? '' : ', or a category' }}">
                            </div>
                        </div>
                        <div>
                            <label for="products-category" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Category</label>
                            <select id="products-category" wire:model.live="selectedCategoryFilter" class="ui-input">
                                <option value="">All categories</option>
                                @foreach($categories as $cat)
                                    <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    {{-- Products Table --}}
                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <thead class="">
                                <tr>
                                    <th style="width: 42px;" class="text-center">
                                        <input type="checkbox"
                                               class="product-row-check"
                                               wire:model.live="selectAllPage"
                                               title="Select all visible products" aria-label="Select all products on this page">
                                    </th>
                                    <th class="w-12">#</th>
                                    <th>Name</th>
                                    <th>Category</th>
                                    <th>Batch</th>
                                    <th class="ui-number">Qty</th>
                                    <th class="ui-number">Cost</th>
                                    <th class="ui-number">Price</th>
                                    <th class="hidden whitespace-nowrap lg:table-cell">Made</th>
                                    <th class="whitespace-nowrap">Expires</th>
                                    <th class="text-center">Status</th>
                                    <th class="text-center" style="width: 100px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody wire:loading.class="text-muted">
                                @forelse ($products as $product)
                                    @php
                                        // Frames, lenses and services keep no expiry; drugs missing one are shown as Missing.
                                        $expiryDate = $product->made_to_order ? null : $product->expiry_date?->copy()->startOfDay();
                                        $today = \Carbon\Carbon::today();
                                        $isExpired = $expiryDate && $expiryDate->lt($today);
                                        $daysToExpiry = $expiryDate ? ($isExpired ? 0 : $today->diffInDays($expiryDate)) : null;
                                        $isExpiringSoon = $expiryDate && !$isExpired && $daysToExpiry <= 120;
                                        $tracked = $product->tracksBatchExpiry();
                                        $missingMark = '<span class="text-xs font-semibold text-amber-700">Missing</span>';
                                        $isLowStock = !$product->made_to_order && $product->quantity < 10;
                                    @endphp
                                    <tr wire:key="product-{{ $product->id }}" wire:click="editProduct({{ $product->id }})"
                                        class="cursor-pointer {{ $viewProductId === $product->id ? 'bg-teal-50' : ($isExpired ? 'bg-red-50' : ($isExpiringSoon ? 'bg-amber-50' : 'hover:bg-slate-50')) }}">
                                        <td class="text-center" onclick="event.stopPropagation()">
                                            <input type="checkbox"
                                                   class="product-row-check"
                                                   value="{{ $product->id }}"
                                                   wire:model.live="selectedProductIds" aria-label="Select {{ $product->name }}">
                                        </td>
                                        <td>{{ $loop->iteration + ($products->currentPage() - 1) * $products->perPage() }}</td>
                                        <td>
                                            <strong class="block min-w-[10rem]">{{ $product->name }}</strong>
                                            @if($product->dosage_form)
                                                <small class="text-slate-500">{{ $product->dosage_form->label() }}@if($product->pack_size) · {{ $product->pack_size }} per strip @endif</small>
                                            @elseif($activeTab === 'no-form')
                                                <small class="text-amber-700">Form not set</small>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="inline-flex items-center whitespace-nowrap rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">{{ $product->category->name ?? 'N/A' }}</span>
                                        </td>
                                        <td>
                                            @if(filled($product->batch_number))<code class="whitespace-nowrap">{{ $product->batch_number }}</code>
                                            @elseif($tracked){!! $missingMark !!}@else<span class="text-slate-400">—</span>@endif
                                        </td>
                                        <td class="ui-number">
                                            @if($product->made_to_order)
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700">Made to order</span>
                                            @else
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $isLowStock ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800' }}">
                                                    {{ $product->quantity }}
                                                </span>
                                            @endif
                                        </td>
                                        <td class="ui-number">{{ currency() }} {{ number_format($product->cost_price, 2) }}</td>
                                        <td class="ui-number">
                                            <strong>{{ currency() }} {{ number_format($product->selling_price, 2) }}</strong>
                                        </td>
                                        <td class="hidden whitespace-nowrap text-xs lg:table-cell">
                                            @if($product->manufacture_date){{ $product->manufacture_date->format('d M Y') }}@elseif($tracked){!! $missingMark !!}@else—@endif
                                        </td>
                                        <td class="whitespace-nowrap text-xs">
                                            @if($product->expiry_date){{ $product->expiry_date->format('d M Y') }}@elseif($tracked){!! $missingMark !!}@else—@endif
                                        </td>
                                        <td class="text-center">
                                            @if($isExpired)
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-red-100 text-red-800">
                                                    <i class="fa fa-times-circle"></i> Expired
                                                </span>
                                            @elseif($isExpiringSoon)
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800">
                                                    <i class="fa fa-clock"></i> {{ $daysToExpiry }}d left
                                                </span>
                                            @elseif($isLowStock)
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800">
                                                    <i class="fa fa-exclamation-triangle"></i> Low Stock
                                                </span>
                                            @else
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-green-100 text-green-800">
                                                    <i class="fa fa-check-circle"></i> Active
                                                </span>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            <div class="inline-flex flex-nowrap gap-1">
                                                <button type="button" wire:click.stop="editProduct({{ $product->id }})"
                                                        class="ui-button ui-button-secondary ui-button-sm"
                                                        title="Edit" aria-label="Edit {{ $product->name }}">
                                                    <i class="fa fa-edit"></i>
                                                </button>
                                                <button type="button" wire:click.stop="confirmDelete({{ $product->id }})"
                                                        class="ui-button ui-button-danger ui-button-sm"
                                                        title="Delete" aria-label="Delete {{ $product->name }}">
                                                    <i class="fa fa-trash"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="12" class="text-center py-6">
                                            <i class="fa fa-inbox fa-3x text-slate-500 mb-4"></i>
                                            <p class="text-slate-500">No products found</p>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if($products->hasPages())
                    <div class="border-t border-slate-200 bg-slate-50 px-4 py-2">
                        {{ $products->links() }}
                    </div>
                @endif
            </div>

            {{-- Drugs doctors sent patients to buy at a pharmacy: what to start stocking (OutsidePrescription). --}}
            @if($prescribedOutside->isNotEmpty())
                <div class="ui-panel mt-4" aria-labelledby="prescribed-outside-title">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold" id="prescribed-outside-title">
                            <i class="fa fa-store mr-1"></i> Prescribed but not in stock
                        </h6>
                        <small class="text-slate-500">Drugs doctors sent patients to buy at a pharmacy in the last 90 days. Most prescribed first.</small>
                    </div>
                    <div class="ui-table-wrap">
                        <table class="ui-table text-sm">
                            <thead><tr><th scope="col">Drug</th><th scope="col" class="text-right">Times prescribed</th><th scope="col" class="text-right">Patients</th><th scope="col">Last prescribed</th><th scope="col">In your product list</th></tr></thead>
                            <tbody>
                                @foreach($prescribedOutside as $row)
                                    <tr wire:key="prescribed-outside-{{ md5($row->name_key) }}">
                                        <td class="font-semibold">{{ $row->name }}</td>
                                        <td class="text-right">{{ $row->times }}</td>
                                        <td class="text-right">{{ $row->patients }}</td>
                                        <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($row->last_at)->format('d M Y') }}</td>
                                        <td>
                                            @if($row->product)
                                                <span class="{{ $row->product->canSupply() ? 'text-green-700' : 'text-red-700' }}">{{ $row->product->canSupply() ? $row->product->stockLabel() . ' now' : 'Yes, out of stock' }}</span>
                                            @else
                                                <span class="text-slate-500">Not stocked</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- Loading Indicator (scoped to heavy actions only) --}}
    <div wire:loading.delay wire:target="createProduct,updateProduct,confirmProductDelete"
         class="fixed" style="top: 50%; left: 50%; transform: translate(-50%, -50%); z-index: 9999;">
        <div class="inline-block h-5 w-5 animate-spin rounded-full border-2 border-current border-r-transparent text-teal-700" role="status" style="width: 3rem; height: 3rem;">
            <span class="sr-only">Loading...</span>
        </div>
    </div>
</div>

<style>
    .nav-tabs .nav-link {
        border: none;
        border-bottom: 3px solid transparent;
        color: #6c757d;
        font-weight: 500;
    }

    .nav-tabs .nav-link:hover {
        border-color: transparent;
        border-bottom-color: #dee2e6;
        color: #495057;
    }

    .nav-tabs .nav-link.active {
        color: #007bff;
        border-color: transparent;
        border-bottom-color: #007bff;
        background-color: transparent;
    }

    .table-responsive {
        max-height: 600px;
        overflow-y: auto;
    }

    .table thead th {
        position: sticky;
        top: 0;
        background-color: #f8f9fa;
        z-index: 10;
    }

    .custom-control-label {
        cursor: pointer;
        user-select: none;
    }

    .btn-group-sm .btn {
        padding: 0.25rem 0.5rem;
        font-size: 0.875rem;
    }

    .product-row-check {
        cursor: pointer;
        height: 16px;
        width: 16px;
    }

    .custom-file-label {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    @media (max-width: 768px) {
        .table {
            font-size: 0.875rem;
        }

        .nav-tabs .nav-link {
            font-size: 0.875rem;
            padding: 0.5rem 0.75rem;
        }
    }
</style>
</div>
