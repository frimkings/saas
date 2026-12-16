<?php

namespace App\Livewire\Admin;

use App\Models\AuditTrail;
use App\Models\Product;
use App\Models\Category;
use App\Models\LensOption;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class ProductsComponent extends Component
{
    use WithPagination, WithFileUploads;

    protected $paginationTheme = 'tailwind';

    // Tab Management
    public $activeTab = 'all';
    
    // Search
    public $searchTerm = null;
    public $searchByCategory = false;
    public $selectedCategoryFilter = null;
    public $selectedProductIds = [];
    public $selectAllPage = false;
    
    // Form State
    public $state = [];
    public ?Product $editingProduct = null;
    public $showForm = false;
    public $showLensCatalog = false;
    public $lensState = ['family' => '', 'display_name' => ''];
    public ?LensOption $editingLensOption = null;

    // CSV Import
    public $showImportPanel = false;
    public $importFile = null;
    public $importResults = null;
    
    // Query Strings for tab persistence
    protected $queryString = ['activeTab'];

    protected $listeners = [
        'confirmProductDelete' => 'confirmProductDelete'
    ];

    public function mount()
    {
        if (request()->boolean('lenses')) $this->showLensCatalog = true;
        $this->resetForm();
    }

    public function updatedActiveTab()
    {
        $this->resetPage();
        $this->searchTerm = null;
        $this->searchByCategory = false;
        $this->selectedCategoryFilter = null;
        $this->clearSelection();
    }

    public function updatedSearchTerm()
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedSearchByCategory()
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedSelectedCategoryFilter()
    {
        // The category list is always on screen; choosing one is what turns the filter on.
        $this->searchByCategory = filled($this->selectedCategoryFilter);
        $this->resetPage();
        $this->clearSelection();
    }

    /** The header box ticks or unticks this page's rows; ticks on other pages are kept. */
    public function updatedSelectAllPage($value)
    {
        $pageIds = $this->currentPageProductIds();
        $selected = $this->selectedIds();

        $this->selectedProductIds = $value
            ? array_values(array_unique(array_merge($selected, $pageIds)))
            : array_values(array_diff($selected, $pageIds));
    }

    /** Ticks every product the current tab, search and category show, on all pages. */
    public function selectAllMatching(): void
    {
        $this->selectedProductIds = $this->getFilteredQuery()->reorder()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->selectAllPage = true;
    }

    private function selectedIds(): array
    {
        return collect($this->selectedProductIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    public function clearSelection()
    {
        $this->selectedProductIds = [];
        $this->selectAllPage = false;
    }

    /** The product open in the side panel (clicking a row opens its edit form there), to highlight its row. */
    public ?int $viewProductId = null;

    public function showAddForm()
    {
        $this->viewProductId = null;
        $this->showForm = true;
        $this->resetForm();
        $this->resetValidation();
    }

    public function cancelForm()
    {
        $this->showForm = false;
        $this->viewProductId = null;
        $this->resetForm();
        $this->resetValidation();
    }

    /** The lens catalogue is part of every clinic plan: refraction dispensing needs a lens type. */
    public function toggleLensCatalog()
    {
        $this->showLensCatalog = !$this->showLensCatalog;
        $this->cancelLensOption();
    }

    /** Adds the common lens types this clinic doesn't have yet (Single Vision, Bifocal, Progressive). */
    public function addCommonLensTypes(): void
    {
        $clinicId = LensOption::clinicIdForWrite();
        abort_if($clinicId === null, 403);
        $added = \App\Support\ClinicStarterData::addLensTypes((int) $clinicId);
        $this->showLensCatalog = true;
        $this->dispatch('notify', ...['type' => 'success', 'message' => $added
            ? "{$added} common lens types added. Edit or remove any you don't use."
            : 'You already have all the common lens types.']);
    }

    public function saveLensOption()
    {
        $validated = Validator::make($this->lensState, [
            'family' => ['required', Rule::in(LensOption::FAMILIES)],
            'display_name' => [
                'required', 'string', 'max:150',
                Rule::unique('lens_options', 'display_name')
                    ->where(fn ($query) => $query
                        ->where('clinic_id', LensOption::clinicIdForWrite())
                        ->where('family', $this->lensState['family'] ?? ''))
                    ->ignore($this->editingLensOption?->id),
            ],
        ])->validate();

        if ($this->editingLensOption) {
            $this->editingLensOption->update($validated);
            $message = 'Lens option updated successfully.';
        } else {
            LensOption::create($validated);
            $message = 'Lens option added successfully.';
        }

        $this->cancelLensOption();
        $this->dispatch('notify', ...['type' => 'success', 'message' => $message]);
    }

    public function editLensOption($id)
    {
        $this->editingLensOption = LensOption::findOrFail($id);
        $this->lensState = $this->editingLensOption->only(['family', 'display_name']);
        $this->resetValidation(['family', 'display_name']);
    }

    public function cancelLensOption()
    {
        $this->editingLensOption = null;
        $this->lensState = ['family' => '', 'display_name' => ''];
        $this->resetValidation(['family', 'display_name']);
    }

    public function deleteLensOption($id)
    {
        LensOption::findOrFail($id)->delete();
        $this->cancelLensOption();
        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Lens option removed. Existing refraction records are unchanged.',
        ]);
    }

    public function resetForm()
    {
        $this->state = [
            'name'             => '',
            'batch_number'     => '',
            'category_id'      => null,
            'optical_category_id' => null,
            'expiry_date'      => '',
            'manufacture_date' => '',
            'quantity'         => '',
            'made_to_order'    => false,
            'refundable'       => '',
            'cost_price'       => '',
            'selling_price'    => '',
            'profit_margin'    => '',
            'reorder_level'    => Product::DEFAULT_REORDER_LEVEL,
            'dosage_form'      => '',
            'pack_size'        => '',
        ];
        $this->editingProduct = null;
    }

    /** Whether the chosen category holds drugs: the form asks what form it comes in (24 Nov 2026). */
    public function getIsDrugProperty(): bool
    {
        if (empty($this->state['category_id'])) return false;
        $category = Category::find($this->state['category_id']);

        return $category && (new Product(['category_id' => $category->id]))->setRelation('category', $category)->isDrugCategory();
    }

    /** Tablets and capsules are sold by the strip: the form asks how many are in one. */
    public function getSoldByStripProperty(): bool
    {
        return (bool) \App\Enums\DosageForm::tryFrom((string) ($this->state['dosage_form'] ?? ''))?->soldByStrip();
    }

    /** A drug's name usually says its form: fill the guess while the form is still empty. */
    public function updatedStateName(): void
    {
        $this->guessDosageForm();
    }

    private function guessDosageForm(): void
    {
        if ($this->isDrug && ($this->state['dosage_form'] ?? '') === '') {
            $this->state['dosage_form'] = \App\Enums\DosageForm::guess($this->state['name'] ?? '')?->value ?? '';
        }
    }

    /** Form and strip size for drugs; cleared for anything else. */
    private function drugFields(): array
    {
        if (!$this->isDrug) return ['dosage_form' => null, 'pack_size' => null];

        $data = Validator::make($this->state, [
            'dosage_form' => ['nullable', Rule::in(array_keys(\App\Enums\DosageForm::options()))],
            'pack_size' => 'nullable|integer|min:1|max:1000',
        ], [], ['pack_size' => 'tablets per strip', 'dosage_form' => 'form'])->validate();
        $form = \App\Enums\DosageForm::tryFrom((string) ($data['dosage_form'] ?? ''));

        return ['dosage_form' => $form, 'pack_size' => $form?->soldByStrip() && ($data['pack_size'] ?? '') !== '' ? (int) $data['pack_size'] : null];
    }

    /** Whether the chosen category holds services (consultations, tests, procedures), the same test clearance uses. */
    /** Only the owner (Settings access) decides what can be refunded. */
    public function getCanSetRefundsProperty(): bool
    {
        return \App\Support\Access\Access::can('settings.manage');
    }

    /** What "As the category" means for the category chosen in the form, in words. */
    public function getCategoryRefundTextProperty(): string
    {
        $category = empty($this->state['category_id']) ? null : \App\Models\Category::find($this->state['category_id']);

        return match ($category?->refundable) {
            true => 'can be refunded',
            false => 'can\'t be refunded',
            default => $this->isService ? 'locked once the doctor saves a consultation' : 'can be refunded',
        };
    }

    /** The refund choice to save ('' = as the category): nothing when the user may not set it. */
    private function refundableField(): array
    {
        if (! $this->canSetRefunds) {
            return [];
        }
        $choice = (string) ($this->state['refundable'] ?? '');

        return ['refundable' => $choice === '' ? null : $choice === '1'];
    }

    private function auditRefundable(Product $product, ?bool $before): void
    {
        $after = $product->fresh()->refundable;
        if ($after !== $before) {
            $words = fn (?bool $v) => $v === null ? 'as its category' : ($v ? 'can be refunded' : 'can\'t be refunded');
            \App\Models\AuditTrail::record('product.refundable', "{$product->name}: refunds set to ".$words($after).' (was '.$words($before).')',
                $product, ['refundable' => $before], ['refundable' => $after]);
        }
    }

    public function getIsServiceProperty(): bool
    {
        if (empty($this->state['category_id'])) return false;
        $category = \App\Models\Category::find($this->state['category_id']);

        return $category && ($category->type === 'service' || stripos((string) $category->name, 'service') !== false);
    }

    /** A service has no stock: it is never counted (made to order) and may cost nothing to provide. */
    private function fillServiceDefaults(): void
    {
        if (! $this->isService) return;
        $this->state['made_to_order'] = true;
        $this->state['quantity'] = 0;
        if ($this->state['cost_price'] === '' || $this->state['cost_price'] === null) $this->state['cost_price'] = 0;
    }

    /** Whether the chosen category's products need a batch number and dates (always for drugs; owner's choice for others). */
    public function getTracksBatchExpiryProperty(): bool
    {
        if (empty($this->state['category_id'])) return false;

        return (bool) Category::find($this->state['category_id'])?->tracksBatchExpiry();
    }

    /** Batch, manufacture and expiry rules: required for tracked categories, otherwise not asked (and saved empty). */
    private function batchExpiryRules(?int $ignoreId = null): array
    {
        if (! $this->tracksBatchExpiry) {
            return ['batch_number' => 'nullable', 'manufacture_date' => 'nullable', 'expiry_date' => 'nullable'];
        }

        return [
            'batch_number' => ['required', 'string', 'min:4', 'max:15',
                Rule::unique('products', 'batch_number')->where('clinic_id', Product::clinicIdForWrite())->ignore($ignoreId)],
            'manufacture_date' => 'required|date|date_format:Y-m-d|before:expiry_date',
            'expiry_date' => 'required|date|date_format:Y-m-d|after:manufacture_date',
        ];
    }

    /** Untracked products keep no batch or dates, so nothing made-up shows in lists, exports or expiry alerts. */
    private function batchExpiryValues(array $validated): array
    {
        if (! $this->tracksBatchExpiry) {
            return ['batch_number' => null, 'manufacture_date' => null, 'expiry_date' => null] + $validated;
        }
        $validated['batch_number'] = trim((string) $validated['batch_number']);

        return $validated;
    }

    /** Services may cost the clinic nothing to provide; stocked products need a cost. */
    private function costRule(): string
    {
        return $this->isService ? 'required|numeric|min:0' : 'required|numeric|min:0.01';
    }

    /** "Reorder at": this branch shows the product as low stock from this quantity down. */
    private function reorderLevelInput(): int
    {
        $level = $this->state['reorder_level'] ?? null;
        if ($level === '' || $level === null) return Product::DEFAULT_REORDER_LEVEL;
        if (!is_numeric($level) || (int) $level < 0 || (int) $level > 100000) {
            throw \Illuminate\Validation\ValidationException::withMessages(['reorder_level' => 'Enter a reorder level from 0 to 100000.']);
        }

        return (int) $level;
    }

    /** Quantity is only asked for products kept in stock; made-to-order products are never counted. */
    private function quantityRule(int $min): string
    {
        return ! empty($this->state['made_to_order']) ? 'nullable' : "required|integer|min:{$min}|max:10000";
    }

    /**
     * Stock is no longer counted once a product is made to order: clear the quantities
     * typed in before, keeping the old numbers in the audit trail.
     */
    private function clearCountedStock(Product $product): void
    {
        $branchStock = $product->branchInventory()->withoutGlobalScopes()->where('quantity', '!=', 0)->pluck('quantity', 'branch_id')->all();
        $old = ['quantity' => (int) $product->quantity, 'branch_quantities' => $branchStock];

        $product->branchInventory()->withoutGlobalScopes()->update(['quantity' => 0]);
        $product->inventoryLots()->withoutGlobalScopes()->update(['quantity' => 0]);
        $product->forceFill(['quantity' => 0, 'made_to_order' => true])->save();

        AuditTrail::record('product.made_to_order', "{$product->name} set to made to order; stock of {$old['quantity']} cleared", $product,
            $old, ['quantity' => 0, 'made_to_order' => true], null, true);
    }

    public function updatedStateCostPrice()
    {
        $this->recalculateProfitMargin();
    }

    public function updatedStateCategoryId(): void
    {
        if (! empty($this->state['category_id'])) $this->state['optical_category_id'] = null;
        $this->guessDosageForm();
    }

    public function updatedStateOpticalCategoryId(): void
    {
        $this->state['optical_category_id'] = null;
    }


    public function updatedStateSellingPrice()
    {
        $this->recalculateProfitMargin();
    }

    public function updatedStateProfitMargin()
    {
        $this->recalculateSellingPrice();
    }

    private function recalculateProfitMargin()
    {
        $cost = (float) ($this->state['cost_price'] ?? 0);
        $sell = (float) ($this->state['selling_price'] ?? 0);
        $this->state['profit_margin'] = $cost > 0
            ? round((($sell - $cost) / $cost) * 100, 2)
            : '';
    }

    private function recalculateSellingPrice()
    {
        $cost   = (float) ($this->state['cost_price'] ?? 0);
        $margin = (float) ($this->state['profit_margin'] ?? 0);
        if ($cost > 0) {
            $this->state['selling_price'] = round($cost * (1 + $margin / 100), 2);
        }
    }

    public function createProduct()
    {
        $this->fillServiceDefaults();
        $clinicId = Product::clinicIdForWrite();
        $validatedData = Validator::make($this->state, [
            'name' => ['required', 'string', Rule::unique('products', 'name')->where('clinic_id', $clinicId)],
            'category_id' => ['required', Rule::exists('categories', 'id')->where('clinic_id', $clinicId)],
            'quantity' => $this->quantityRule(1),
            'made_to_order' => 'boolean',
            'cost_price' => $this->costRule(),
            'selling_price' => 'required|numeric|min:0.01|gte:cost_price',
        ] + $this->batchExpiryRules(), [
            'selling_price.gte' => 'The selling price cannot be below the cost price.',
        ])->validate();
        $validatedData = $this->batchExpiryValues($validatedData);

        $validatedData['user_id'] = Auth::id();
        $validatedData['optical_category_id'] = null;
        $validatedData['made_to_order'] = (bool) ($validatedData['made_to_order'] ?? false);
        if ($validatedData['made_to_order']) $validatedData['quantity'] = 0;

        $reorderLevel = $this->reorderLevelInput();
        unset($validatedData['reorder_level']);
        $product = Product::create($validatedData + $this->drugFields() + $this->refundableField());
        $this->auditRefundable($product, null);
        app(\App\Services\Inventory\BranchInventoryService::class)->setReorderLevel($product, $reorderLevel);

        $this->cancelForm();
        
        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Product added successfully!'
        ]);
    }

    public function editProduct($id)
    {
        $this->resetValidation();
        $this->editingProduct = Product::findOrFail($id);
        $cost = (float) $this->editingProduct->cost_price;
        $sell = (float) $this->editingProduct->selling_price;

        $this->state = [
            'name'             => $this->editingProduct->name,
            'batch_number'     => $this->editingProduct->batch_number ?? '',
            'category_id'      => $this->editingProduct->category_id,
            'optical_category_id' => null,
            'manufacture_date' => $this->editingProduct->manufacture_date?->format('Y-m-d') ?? '',
            'expiry_date'      => $this->editingProduct->expiry_date?->format('Y-m-d') ?? '',
            'quantity'         => $this->editingProduct->quantity,
            'made_to_order'    => (bool) $this->editingProduct->made_to_order,
            'refundable'       => $this->editingProduct->refundable === null ? '' : ($this->editingProduct->refundable ? '1' : '0'),
            'cost_price'       => $cost,
            'selling_price'    => $sell,
            'profit_margin'    => $cost > 0 ? round((($sell - $cost) / $cost) * 100, 2) : '',
            'reorder_level'    => $this->editingProduct->reorderLevel(),
            'dosage_form'      => $this->editingProduct->dosage_form?->value ?? '',
            'pack_size'        => $this->editingProduct->pack_size ?? '',
        ];
        $this->viewProductId = $this->editingProduct->id;
        $this->showForm = true;
    }

    public function updateProduct()
    {
        if (!$this->editingProduct) {
            $this->dispatch('notify', ...[
                'type' => 'error',
                'message' => 'No product selected for update.'
            ]);
            return;
        }

        $this->fillServiceDefaults();
        $clinicId = Product::clinicIdForWrite();
        $validatedData = Validator::make($this->state, [
            'name' => ['required', 'string', Rule::unique('products', 'name')->where('clinic_id', $clinicId)->ignore($this->editingProduct->id)],
            'category_id' => ['required', Rule::exists('categories', 'id')->where('clinic_id', $clinicId)],
            'quantity' => $this->quantityRule(0),
            'made_to_order' => 'boolean',
            'cost_price' => $this->costRule(),
            'selling_price' => 'required|numeric|min:0.01|gte:cost_price',
        ] + $this->batchExpiryRules($this->editingProduct->id), [
            'selling_price.gte' => 'The selling price cannot be below the cost price.',
        ])->validate();
        $validatedData = $this->batchExpiryValues($validatedData);

        $validatedData['optical_category_id'] = null;
        $validatedData += $this->drugFields();
        $reorderLevel = $this->reorderLevelInput();
        $madeToOrder = (bool) ($validatedData['made_to_order'] ?? false);
        unset($validatedData['made_to_order']);

        DB::transaction(function () use ($validatedData, $madeToOrder, $reorderLevel) {
            if ($madeToOrder) {
                // Stock is cleared (and recorded) once, when the product becomes made to order.
                unset($validatedData['quantity']);
                if (! $this->editingProduct->made_to_order) $this->clearCountedStock($this->editingProduct);
            } else {
                $wasMadeToOrder = (bool) $this->editingProduct->made_to_order;
                $validatedData['made_to_order'] = false;
                // Back to counted stock: the quantity typed now is this branch's starting stock.
                if ($wasMadeToOrder && ($branchId = app(\App\Support\Tenancy\TenantContext::class)->branchId())) {
                    $this->editingProduct->branchInventory()->withoutGlobalScopes()->where('branch_id', $branchId)
                        ->update(['quantity' => (int) $validatedData['quantity']]);
                }
            }
            $refundableBefore = $this->editingProduct->refundable;
            $this->editingProduct->update($validatedData + $this->refundableField());
            $this->auditRefundable($this->editingProduct, $refundableBefore);
            app(\App\Services\Inventory\BranchInventoryService::class)->setReorderLevel($this->editingProduct->fresh(), $reorderLevel);
        });

        $this->cancelForm();
        
        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Product updated successfully!'
        ]);
    }

    public function confirmDelete($id)
    {
        $this->dispatch('show-delete-confirmation', ...[
            'id' => $id,
            'method' => 'confirmProductDelete'
        ]);
    }

    public function confirmProductDelete($id)
    {
        $product = Product::findOrFail($id);
        $product->delete();
        $this->clearSelection();
        if ($this->editingProduct?->id === $product->id) $this->cancelForm();

        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => 'Product deleted successfully!'
        ]);
    }

    public function deleteSelected()
    {
        $ids = collect($this->selectedProductIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $this->dispatch('notify', ...[
                'type' => 'warning',
                'message' => 'Select at least one product first.'
            ]);
            return;
        }

        $deleted = Product::whereIn('id', $ids)->delete();
        $this->clearSelection();

        $this->dispatch('notify', ...[
            'type' => 'success',
            'message' => $deleted . ' product(s) deleted successfully.'
        ]);
    }

    /** Sets the form of the selected drugs in one go, from the "Drugs with no form" tab. Non-drugs are left alone. */
    public function setFormForSelected(string $form): void
    {
        $dosageForm = \App\Enums\DosageForm::tryFrom($form);
        $ids = collect($this->selectedProductIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if (!$dosageForm || $ids->isEmpty()) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Select the drugs and a form first.']);
            return;
        }

        $products = Product::drugs()->whereIn('id', $ids)->get();
        foreach ($products as $product) {
            $product->update(['dosage_form' => $dosageForm, 'pack_size' => $dosageForm->soldByStrip() ? $product->pack_size : null]);
        }
        $this->clearSelection();
        $skipped = $ids->count() - $products->count();
        $this->dispatch('notify', ...['type' => 'success', 'message' => $products->count() . ' drug(s) set to ' . $dosageForm->label() . '.'
            . ($skipped ? " {$skipped} selected product(s) are not drugs and were left as they were." : '')]);
    }

    public function exportCsv()
    {
        abort_if(!\App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT), 403);
        // With products ticked (on any page), only those are exported; otherwise everything the list shows.
        $selected = $this->selectedIds();
        $products = $selected
            ? Product::query()->with('category')->notScans()->whereIn('id', $selected)->orderBy('name')->get()
            : $this->getFilteredQuery()->get();

        $filename = 'products_' . ($selected ? 'selected' : $this->activeTab) . '_' . now()->format('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($products) {
            $file = fopen('php://output', 'w');
            
            // Add headers
            \App\Support\Csv::put($file, [
                'ID', 'Name', 'Category', 'Batch Number', 'Quantity', 
                'Cost Price', 'Selling Price', 'Manufacture Date', 
                'Expiry Date', 'Days to Expiry', 'Status'
            ]);

            // Add data
            foreach ($products as $product) {
                // Products that keep no expiry (frames, lenses, services) leave the date cells empty.
                $expiryDate = $product->expiry_date?->copy()->startOfDay();
                $today = Carbon::today();
                $isExpired = $expiryDate && $expiryDate->lt($today);
                $daysToExpiry = $expiryDate ? ($isExpired ? 0 : (int) $today->diffInDays($expiryDate)) : '';
                $status = $this->getProductStatus($product);
                
                \App\Support\Csv::put($file, [
                    $product->id,
                    $product->name,
                    $product->category->name ?? 'N/A',
                    $product->batch_number,
                    $product->quantity,
                    $product->cost_price,
                    $product->selling_price,
                    $product->manufacture_date?->toDateString() ?? '',
                    $product->expiry_date?->toDateString() ?? '',
                    $isExpired ? 'Expired' : $daysToExpiry,
                    $status
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function importCsv()
    {
        abort_if(!\App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT), 403);
        $this->validate([
            'importFile' => 'required|file|'.\App\Support\UploadLimits::rule().'|mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel',
        ], [
            'importFile.required' => 'Please choose a CSV file.',
            'importFile.mimetypes' => 'The file must be a valid CSV file.',
            'importFile.max' => 'CSV file must be under 4 MB.',
        ]);

        $handle = fopen($this->importFile->getRealPath(), 'r');
        $header = fgetcsv($handle);

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $rowNum = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            $data = $this->mapImportRow($header, $row);

            $name = trim((string) ($data['name'] ?? ''));
            $categoryValue = trim((string) ($data['category'] ?? $data['category_id'] ?? ''));
            $batchNumber = trim((string) ($data['batch_number'] ?? $data['batch'] ?? ''));

            if ($name === '' && $categoryValue === '' && $batchNumber === '') {
                $skipped++;
                continue;
            }

            $category = $this->resolveImportCategory($categoryValue);
            if (!$category) {
                $errors[] = "Row {$rowNum}: category \"{$categoryValue}\" was not found.";
                $skipped++;
                continue;
            }

            $payload = [
                'name' => $name,
                'category_id' => $category->id,
                'batch_number' => $batchNumber,
                'quantity' => $data['quantity'] ?? null,
                'cost_price' => $data['cost_price'] ?? null,
                'selling_price' => $data['selling_price'] ?? null,
                'manufacture_date' => $this->normalizeImportDate($data['manufacture_date'] ?? $data['manufactured_at'] ?? null),
                'expiry_date' => $this->normalizeImportDate($data['expiry_date'] ?? $data['expires_at'] ?? null),
                'user_id' => Auth::id(),
            ];
            // A service row needs only a name, category and price, as on the form.
            $isService = $category->type === 'service' || stripos((string) $category->name, 'service') !== false;
            if ($isService) {
                $payload['quantity'] = 0;
                $payload['cost_price'] = ($payload['cost_price'] === null || $payload['cost_price'] === '') ? 0 : $payload['cost_price'];
            }
            // Batch and dates only for drugs (and categories set to keep them); other rows leave them empty.
            $tracked = $category->tracksBatchExpiry();
            if (! $tracked) {
                $payload['batch_number'] = $payload['manufacture_date'] = $payload['expiry_date'] = null;
            }

            $clinicId = Product::clinicIdForWrite();
            $validator = Validator::make($payload, [
                'name' => ['required', 'string', 'max:255', Rule::unique('products', 'name')->where('clinic_id', $clinicId)],
                'batch_number' => $tracked ? ['required', 'string', 'min:4', 'max:15', Rule::unique('products', 'batch_number')->where('clinic_id', $clinicId)] : 'nullable',
                'category_id' => ['required', Rule::exists('categories', 'id')->where('clinic_id', $clinicId)],
                'expiry_date' => $tracked ? 'required|date|date_format:Y-m-d|after:manufacture_date' : 'nullable',
                'manufacture_date' => $tracked ? 'required|date|date_format:Y-m-d|before:expiry_date' : 'nullable',
                'quantity' => 'required|integer|min:0|max:10000',
                'cost_price' => $isService ? 'required|numeric|min:0' : 'required|numeric|min:0.01',
                'selling_price' => 'required|numeric|min:0.01|gte:cost_price',
            ], [
                'selling_price.gte' => 'The selling price cannot be below the cost price.',
            ]);

            if ($validator->fails()) {
                $errors[] = "Row {$rowNum}: " . $validator->errors()->first();
                $skipped++;
                continue;
            }

            Product::create(array_merge($validator->validated(), ['user_id' => Auth::id(), 'made_to_order' => $isService]));
            $imported++;
        }

        fclose($handle);

        $this->importFile = null;
        $this->importResults = compact('imported', 'skipped', 'errors');
        $this->showImportPanel = true;
        $this->clearSelection();
        $this->resetPage();
    }

    public function clearImport()
    {
        $this->importFile = null;
        $this->importResults = null;
        $this->showImportPanel = false;
        $this->resetValidation('importFile');
    }

    public function downloadTemplate()
    {
        abort_if(!\App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT), 403);
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="products_import_template.csv"',
        ];

        $callback = function () {
            $file = fopen('php://output', 'w');
            \App\Support\Csv::put($file, [
                'name',
                'category',
                'batch_number',
                'quantity',
                'cost_price',
                'selling_price',
                'manufacture_date',
                'expiry_date',
            ]);
            \App\Support\Csv::put($file, [
                'Sample Eye Drop',
                'Drugs',
                'BTH001',
                '20',
                '25.00',
                '40.00',
                now()->format('Y-m-d'),
                now()->addYear()->format('Y-m-d'),
            ]);
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    private function getProductStatus($product)
    {
        if ($product->made_to_order) {
            return 'Made to order';
        }

        $expiryDate = $product->expiry_date?->copy()->startOfDay();
        $today = Carbon::today();

        if ($expiryDate && $expiryDate->lt($today)) {
            return 'Expired';
        }

        if ($expiryDate && $today->diffInDays($expiryDate) <= 120) {
            return 'Expiring Soon';
        }

        if ((int) $product->quantity <= 0) {
            return 'Out of stock';
        }

        if ($product->isLowStock()) {
            return 'Low Stock';
        }

        return 'Active';
    }

    private function getFilteredQuery()
    {
        $search = $this->searchTerm;
        // Scans are sold as hidden products from the Scan Desk; they are not the clinic's stock.
        $query = Product::query()->with('category')->notScans();

        // Apply search
        if ($search) {
            if ($this->searchByCategory && $this->selectedCategoryFilter) {
                $query->where('category_id', $this->selectedCategoryFilter)
                      ->where(function($q) use ($search) {
                          $like = "%{$search}%";
                          $q->where('name', 'like', $like)
                            ->orWhere('batch_number', 'like', $like);
                      });
            } else {
                $like = "%{$search}%";
                $query->where(function($q) use ($like) {
                    $q->where('name', 'like', $like)
                      ->orWhere('batch_number', 'like', $like)
                      ->orWhereHas('category', function ($query) use ($like) {
                          $query->where('name', 'like', $like);
                      });
                });
            }
        } elseif ($this->searchByCategory && $this->selectedCategoryFilter) {
            $query->where('category_id', $this->selectedCategoryFilter);
        }

        // Apply tab filters
        switch ($this->activeTab) {
            // Made-to-order products are never on the shelf, so they have no stock or expiry alerts.
            case 'low-stock':
                $query->needsReorder();
                break;

            case 'expiring':
                $today = Carbon::today();
                $fourMonthsFromNow = Carbon::today()->addMonths(4);
                // Products that expire from today up to 4 months from now
                $query->stocked()->whereDateIndexed('expiry_date', '>=', $today)
                      ->whereDateIndexed('expiry_date', '<=', $fourMonthsFromNow);
                break;

            case 'expired':
                // Products that expired before today
                $query->stocked()->whereDateIndexed('expiry_date', '<', Carbon::today());
                break;

            case 'missing-batch':
                // Drugs (and categories set to keep them) still waiting for a batch number or dates.
                $query->missingBatchExpiry();
                break;

            case 'no-form':
                // Drugs whose form is not set yet: their prescription lines still ask for an eye.
                $query->drugs()->whereNull('dosage_form');
                break;
        }

        return $query->latest();
    }

    private function currentPageProductIds(): array
    {
        return $this->getFilteredQuery()
            ->paginate(10)
            ->getCollection()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->toArray();
    }

    private function mapImportRow($header, array $row): array
    {
        if (!is_array($header) || empty($header)) {
            return [];
        }

        $mapped = [];
        foreach ($header as $index => $column) {
            $key = strtolower(trim((string) $column));
            $key = str_replace([' ', '-', '.'], '_', $key);
            $mapped[$key] = $row[$index] ?? null;
        }

        return $mapped;
    }

    private function resolveImportCategory($value): ?Category
    {
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return Category::find((int) $value);
        }

        return Category::whereRaw('LOWER(name) = ?', [mb_strtolower($value)])->first();
    }

    private function normalizeImportDate($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Drugs this branch's doctors prescribed to buy at a pharmacy in the last 90 days, grouped by name
     * (case-insensitive), most prescribed first: a list of what to start stocking.
     */
    private function prescribedOutside(): \Illuminate\Support\Collection
    {
        $rows = \App\Models\OutsidePrescription::query()
            ->where('created_at', '>=', now()->subDays(90))
            ->selectRaw('LOWER(name) as name_key, MAX(name) as name, COUNT(*) as times, COUNT(DISTINCT patient_id) as patients, MAX(created_at) as last_at, MAX(product_id) as product_id')
            ->groupByRaw('LOWER(name)')
            ->orderByDesc('times')->orderByDesc('last_at')
            ->limit(20)
            ->get();
        $products = Product::whereIn('id', $rows->pluck('product_id')->filter())->get()->keyBy('id');

        return $rows->each(fn ($row) => $row->setRelation('product', $products->get($row->product_id)));
    }

    public function render()
    {
        $products = $this->getFilteredQuery()->paginate(10);
        // The header box shows whether every row on this page is ticked (ticks on other pages are kept).
        $pageIds = $products->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->selectAllPage = !empty($pageIds) && empty(array_diff($pageIds, $this->selectedIds()));
        // New and edited products go into a switched-on category (or keep the one they are in).
        $categories = Category::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $this->state['category_id'] ?? 0))
            ->where('type', '!=', Product::SCAN_CATEGORY_TYPE)->orderBy('name')->get();
        $lensOptions = LensOption::orderByRaw("CASE family WHEN 'Single Vision' THEN 1 WHEN 'Bifocal' THEN 2 WHEN 'Progressive' THEN 3 ELSE 4 END")
            ->orderBy('display_name')
            ->get();
        
        $today = Carbon::today();
        $fourMonths = Carbon::today()->addMonths(4);
        $allProducts = Product::notScans()->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN made_to_order = 0 AND DATE(expiry_date) >= ? AND DATE(expiry_date) <= ? THEN 1 ELSE 0 END) as expiring,
            SUM(CASE WHEN made_to_order = 0 AND DATE(expiry_date) < ? THEN 1 ELSE 0 END) as expired
        ", [$today, $fourMonths, $today])->first();

        $stats = [
            'total'     => (int) $allProducts->total,
            'low_stock' => Product::needsReorder()->count(),
            'expiring'  => (int) $allProducts->expiring,
            'expired'   => (int) $allProducts->expired,
            'no_form'   => Product::drugs()->whereNull('dosage_form')->count(),
            'missing_batch' => Product::notScans()->missingBatchExpiry()->count(),
        ];

        // Drug names from the clinic's previous software are matched to products on a page of their own (owners only).
        $hasLegacyMedications = \App\Support\Access\Access::can('inventory.manage') && \App\Models\PatientLegacyMedication::query()->exists();
        $prescribedOutside = $this->prescribedOutside();

        return view('livewire.admin.products-component', compact('products', 'categories', 'stats', 'lensOptions', 'hasLegacyMedications', 'prescribedOutside'))
            ->layout('layouts.admin.admin-layout');
    }
}
