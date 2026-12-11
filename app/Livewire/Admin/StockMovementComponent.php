<?php

namespace App\Livewire\Admin;

use App\Models\Product;
use App\Models\Stock;
use App\Services\Inventory\StockReceivingService;
use App\Support\Access\Access;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Stock Receiving: record deliveries (one at a time or from a CSV, with a preview first), see and export
 * the list, and reverse a delivery recorded by mistake. The rules live in StockReceivingService.
 */
class StockMovementComponent extends Component
{
    use WithPagination, WithFileUploads;

    protected $paginationTheme = 'tailwind';

    public $productId = '';
    public $supplier = '';
    public $batchNumber = '';
    public $quantity = 1;
    public $costPrice = '';
    public $newSellingPrice = '';
    public $manufactureDate = '';
    public $expiryDate = '';
    public $notes = '';

    public $search = '';
    public $productSearch = '';
    public $fromDate = '';
    public $toDate = '';

    /** Reverse dialog. */
    public ?int $reversingId = null;
    public string $reverseReason = '';
    public string $reverseNote = '';

    /** CSV import: the file, then the checked rows shown before anything is saved. */
    public bool $showImport = false;
    public $importFile = null;
    public array $importRows = [];

    public const REVERSE_REASONS = ['Wrong quantity', 'Wrong product', 'Entered twice', 'Goods returned to the supplier', 'Other'];

    public const IMPORT_COLUMNS = ['product', 'quantity', 'cost_price', 'batch_number', 'manufacture_date', 'expiry_date', 'supplier', 'new_selling_price'];

    public function updatingSearch() { $this->resetPage(); }

    public function updatingFromDate() { $this->resetPage(); }

    public function updatingToDate() { $this->resetPage(); }

    /** A new delivery is a new batch: only the cost is filled in from the product. */
    public function updatedProductId($value)
    {
        $product = Product::find($value);
        $this->resetValidation();
        if (! $product) return;

        $this->costPrice = $product->cost_price;
        $this->newSellingPrice = '';
        if (! $product->tracksBatchExpiry()) {
            $this->batchNumber = $this->manufactureDate = $this->expiryDate = '';
        }
    }

    public function getSelectedProductProperty(): ?Product
    {
        return $this->productId ? Product::with('category')->find($this->productId) : null;
    }

    public function getCanSetPriceProperty(): bool
    {
        return Access::can('inventory.manage');
    }

    public function getCanImportProperty(): bool
    {
        return \App\Services\LicenseService::has(\App\Support\Feature::PRODUCT_IMPORT);
    }

    public function receiveStock(StockReceivingService $receiving)
    {
        $product = Product::with('category')->find($this->productId);
        $line = $this->formLine();
        $problems = $product ? $receiving->problems($product, $line, $this->canSetPrice) : ['product' => 'Choose a product.'];
        $this->validate(['supplier' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:1000']);
        if ($problems) {
            $this->resetValidation();
            foreach ($problems as $field => $message) $this->addError($this->formField($field), $message);
            return;
        }

        $receiving->receive($product, $line, $this->makeReferenceNo(), $this->supplier, $this->notes);

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Stock received and product quantity updated.']);
        $this->resetReceiveForm();
        $this->resetPage();
    }

    public function resetReceiveForm()
    {
        $this->productId = '';
        $this->supplier = '';
        $this->batchNumber = '';
        $this->quantity = 1;
        $this->costPrice = '';
        $this->newSellingPrice = '';
        $this->manufactureDate = '';
        $this->expiryDate = '';
        $this->notes = '';
        $this->resetValidation();
    }

    // ---- Reverse a delivery -------------------------------------------------------------------

    public function openReverse(int $id): void
    {
        abort_unless($this->canSetPrice, 403);
        $this->reversingId = Stock::findOrFail($id)->id;
        $this->reverseReason = '';
        $this->reverseNote = '';
        $this->resetValidation();
    }

    public function cancelReverse(): void
    {
        $this->reversingId = null;
        $this->resetValidation();
    }

    public function confirmReverse(StockReceivingService $receiving): void
    {
        abort_unless($this->canSetPrice, 403);
        $delivery = Stock::findOrFail($this->reversingId);
        $this->validate([
            'reverseReason' => ['required', \Illuminate\Validation\Rule::in(self::REVERSE_REASONS)],
            'reverseNote' => [$this->reverseReason === 'Other' ? 'required' : 'nullable', 'string', 'max:300'],
        ], ['reverseNote.required' => 'Say what was wrong.'], ['reverseReason' => 'reason']);

        try {
            $reversal = $receiving->reverse($delivery, trim($this->reverseReason . ($this->reverseNote !== '' ? ': ' . $this->reverseNote : '')));
        } catch (ValidationException $e) {
            $this->addError('reverseReason', collect($e->errors())->flatten()->first());
            return;
        }

        $this->reversingId = null;
        $this->dispatch('notify', ...['type' => 'success', 'message' => abs($reversal->quantity) . ' unit(s) taken back out of stock (' . $reversal->reference_no . ').']);
    }

    // ---- Export / import ----------------------------------------------------------------------

    public function exportCsv()
    {
        abort_unless($this->canImport, 403);
        $movements = $this->movementsQuery()->with('reverses')->get();
        $filename = 'stock_receiving_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($movements) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reference', 'Date', 'Type', 'Product', 'Category', 'Supplier', 'Batch', 'Quantity', 'Balance before', 'Balance after',
                'Cost', 'Selling price set', 'Manufacture date', 'Expiry date', 'Received by', 'Notes']);
            foreach ($movements as $m) {
                fputcsv($out, [
                    $m->reference_no, $m->created_at->format('Y-m-d H:i'),
                    $m->movement_type === 'reversed' ? 'Reversal of ' . ($m->reverses->reference_no ?? '') : ucfirst($m->movement_type),
                    $m->product->name ?? 'Deleted product', $m->product->category->name ?? '', $m->supplier, $m->batch_number,
                    $m->quantity, $m->quantity_before, $m->quantity_after, $m->cost_price, $m->selling_price_after,
                    $m->manufacture_date?->toDateString(), $m->expiry_date?->toDateString(), $m->user->name ?? 'System', $m->notes,
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function downloadTemplate()
    {
        abort_unless($this->canImport, 403);

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, self::IMPORT_COLUMNS);
            fputcsv($out, ['Timolol 0.5% Eye Drops', '20', '18.50', 'TIM-2612', now()->subMonths(2)->toDateString(), now()->addYears(2)->toDateString(), 'Pharm Martin', '']);
            fputcsv($out, ['Acetate Fashion Frame', '10', '150', '', '', '', 'Frames Ltd', '420']);
            fclose($out);
        }, 'stock_receiving_template.csv', ['Content-Type' => 'text/csv']);
    }

    /** Reads the file and checks every row; nothing is saved until the rows are confirmed. */
    public function previewImport(StockReceivingService $receiving): void
    {
        abort_unless($this->canImport, 403);
        $this->validate([
            'importFile' => 'required|file|' . \App\Support\UploadLimits::rule() . '|mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel',
        ], ['importFile.required' => 'Choose a CSV file.', 'importFile.mimetypes' => 'The file must be a CSV file.']);

        $handle = fopen($this->importFile->getRealPath(), 'r');
        $header = array_map(fn ($h) => str_replace([' ', '-', '.'], '_', strtolower(trim((string) $h, " \t\n\r\0\x0B\xEF\xBB\xBF"))), fgetcsv($handle) ?: []);
        $rows = [];
        $line = 1;
        $names = Product::with('category')->get()->keyBy(fn ($p) => mb_strtolower(trim($p->name)));
        while (($cells = fgetcsv($handle)) !== false) {
            $line++;
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) continue;
            $data = [];
            foreach ($header as $i => $key) $data[$key] = trim((string) ($cells[$i] ?? ''));
            $name = $data['product'] ?? $data['name'] ?? $data['product_name'] ?? '';
            $product = $names->get(mb_strtolower($name));
            $entry = [
                'quantity' => $data['quantity'] ?? '', 'cost_price' => $data['cost_price'] ?? $data['cost'] ?? '',
                'batch_number' => $data['batch_number'] ?? $data['batch'] ?? '', 'manufacture_date' => $data['manufacture_date'] ?? '',
                'expiry_date' => $data['expiry_date'] ?? '', 'new_selling_price' => $data['new_selling_price'] ?? $data['selling_price'] ?? '',
            ];
            $problems = $name === '' ? ['product' => 'No product name.'] : ($product ? $receiving->problems($product, $entry, $this->canSetPrice) : ['product' => "No product called \"{$name}\"."]);
            $rows[] = $entry + ['line' => $line, 'name' => $product->name ?? $name, 'product_id' => $product?->id, 'supplier' => mb_substr($data['supplier'] ?? '', 0, 150),
                'tracked' => (bool) $product?->tracksBatchExpiry(), 'problems' => array_values($problems)];
            if (count($rows) >= 500) break;
        }
        fclose($handle);

        $this->importRows = $rows;
        if (! $rows) $this->addError('importFile', 'The file has no rows to receive.');
    }

    /** Receives every row together under one reference; refuses while any row has a problem. */
    public function confirmImport(StockReceivingService $receiving): void
    {
        abort_unless($this->canImport, 403);
        $rows = $this->importRows;
        if (! $rows || collect($rows)->contains(fn ($r) => $r['problems'])) {
            $this->addError('importFile', 'Fix the rows marked in red and upload the file again.');
            return;
        }

        $base = $this->makeReferenceNo();
        try {
            DB::transaction(function () use ($rows, $receiving, $base) {
                foreach ($rows as $i => $row) {
                    $product = Product::with('category')->findOrFail($row['product_id']);
                    if ($problems = $receiving->problems($product, $row, $this->canSetPrice)) {
                        throw ValidationException::withMessages(['importFile' => "Line {$row['line']}: " . collect($problems)->first()]);
                    }
                    $receiving->receive($product, $row, $base . '-' . ($i + 1), $row['supplier'], 'Imported from ' . ($this->importFile?->getClientOriginalName() ?? 'a CSV file'));
                }
            });
        } catch (ValidationException $e) {
            $this->addError('importFile', collect($e->errors())->flatten()->first() . ' Nothing was received.');
            return;
        }

        $count = count($rows);
        $this->clearImport();
        $this->resetPage();
        $this->dispatch('notify', ...['type' => 'success', 'message' => "{$count} deliveries received ({$base}-1 to -{$count})."]);
    }

    public function clearImport(): void
    {
        $this->importFile = null;
        $this->importRows = [];
        $this->showImport = false;
        $this->resetValidation('importFile');
    }

    // ---- Helpers ------------------------------------------------------------------------------

    private function formLine(): array
    {
        return ['quantity' => $this->quantity, 'cost_price' => $this->costPrice, 'batch_number' => $this->batchNumber,
            'manufacture_date' => $this->manufactureDate, 'expiry_date' => $this->expiryDate, 'new_selling_price' => $this->newSellingPrice];
    }

    private function formField(string $field): string
    {
        return ['product' => 'productId', 'quantity' => 'quantity', 'cost_price' => 'costPrice', 'batch_number' => 'batchNumber',
            'manufacture_date' => 'manufactureDate', 'expiry_date' => 'expiryDate', 'new_selling_price' => 'newSellingPrice'][$field] ?? $field;
    }

    private function makeReferenceNo(): string
    {
        do {
            $reference = 'GRN-' . now()->format('Ymd-His') . '-' . random_int(100, 999);
        } while (Stock::where('reference_no', 'like', $reference . '%')->exists());

        return $reference;
    }

    private function movementsQuery()
    {
        return Stock::with(['product.category', 'user'])
            ->when($this->search, function ($query) {
                $search = '%' . $this->search . '%';
                $query->where(function ($q) use ($search) {
                    $q->where('reference_no', 'like', $search)
                        ->orWhere('supplier', 'like', $search)
                        ->orWhere('batch_number', 'like', $search)
                        ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', $search));
                });
            })
            ->when($this->fromDate, fn ($query) => $query->where('created_at', '>=', $this->fromDate . ' 00:00:00'))
            ->when($this->toDate, fn ($query) => $query->where('created_at', '<=', $this->toDate . ' 23:59:59'))
            ->latest()->orderByDesc('id');
    }

    public function render()
    {
        $receiving = app(StockReceivingService::class);
        // Only stocked products: services and made-to-order items are never received.
        $products = Product::with('category')
            ->where('made_to_order', false)
            ->when($this->productSearch, function ($query) {
                $search = '%' . $this->productSearch . '%';
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', $search)
                        ->orWhere('batch_number', 'like', $search)
                        ->orWhereHas('category', fn ($cq) => $cq->where('name', 'like', $search));
                });
            })
            ->orderBy('name')
            ->limit(80)
            ->get();

        $reversing = $this->reversingId ? Stock::with('product')->find($this->reversingId) : null;

        return view('livewire.admin.stock-movement-component', [
            'products' => $products,
            'movements' => $this->movementsQuery()->with(['reversals', 'reverses'])->paginate(15),
            'totalReceivedToday' => Stock::where('movement_type', 'received')->whereDateIndexed('created_at', today())->sum('quantity'),
            'receiptsToday' => Stock::where('movement_type', 'received')->whereDateIndexed('created_at', today())->count(),
            'lastMovement' => Stock::where('movement_type', 'received')->latest()->first(),
            'selected' => $this->selectedProduct,
            'reversing' => $reversing,
            'reversible' => $reversing ? $receiving->reversible($reversing) : [0, null],
        ])->layout('layouts.admin.admin-layout');
    }
}
