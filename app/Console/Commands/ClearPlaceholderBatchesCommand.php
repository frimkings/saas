<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * One-off tidy-up (4 Dec 2026): batch numbers and dates are kept only for drugs and categories the
 * owner switched on (Category::tracksBatchExpiry()). Before that every product had to have them, so
 * the app and the importers filled in made-up ones.
 *
 * - Products in other categories (frames, lenses, services...) lose all three, whatever they hold.
 * - Drugs keep real values; made-up ones are cleared so the drug shows under "Missing batch/expiry":
 *     a generated batch (SVC-xxxxxx, CLD-/ITE- from imports, LNS-/DRG-001 from products:add-made-to-order)
 *     together with the dates made at the same time (manufacture date = the day the product was added),
 *     and any 31 Dec 2099 "never expires" date.
 * - Stock batches (inventory lots) of a product lose the same values. Stock movements are history and stay.
 *
 * Old values are written to storage/app/backups before anything is saved. Dry run unless --commit.
 */
class ClearPlaceholderBatchesCommand extends Command
{
    protected $signature = 'products:clear-placeholder-batches {--clinic= : Only this clinic id} {--commit : Save (otherwise a dry run)}';

    protected $description = 'Clear made-up batch numbers and dates; non-drug products keep none (dry run unless --commit)';

    /** Batch numbers the app or an import made up (never typed by a person). */
    public static function isPlaceholderBatch(?string $batch): bool
    {
        return (bool) preg_match('/^(SVC-[A-Z0-9]{6}|CLD-.+|ITE-.+|(LNS|DRG)-\d{3})$/i', trim((string) $batch));
    }

    public function handle(): int
    {
        $commit = (bool) $this->option('commit');
        $categories = Category::withoutGlobalScopes()->withTrashed()->get()->keyBy('id');
        $scanCategories = $categories->where('type', Product::SCAN_CATEGORY_TYPE)->keys()->all();

        $changes = [];
        Product::withoutGlobalScopes()->withTrashed()
            ->when($this->option('clinic'), fn ($q, $clinic) => $q->where('clinic_id', $clinic))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhereNotIn('category_id', $scanCategories ?: [0]))
            ->where(fn ($q) => $q->whereNotNull('batch_number')->orWhereNotNull('manufacture_date')->orWhereNotNull('expiry_date'))
            ->orderBy('id')
            ->chunkById(500, function ($products) use ($categories, &$changes) {
                foreach ($products as $product) {
                    $tracked = (bool) $categories->get($product->category_id)?->tracksBatchExpiry();
                    $clear = $this->fieldsToClear($product, $tracked);
                    if ($clear) $changes[] = ['product' => $product, 'tracked' => $tracked, 'clear' => $clear];
                }
            });

        $this->report($changes);
        if (! $changes) {
            $this->info('Nothing to clear.');
            return self::SUCCESS;
        }
        if (! $commit) {
            $this->comment('Nothing was changed. Run again with --commit to save.');
            return self::SUCCESS;
        }

        $backup = 'backups/product-placeholder-batches-'.now()->format('Y-m-d_His').'.json';
        Storage::disk('local')->put($backup, json_encode(array_map(fn ($c) => [
            'product_id' => $c['product']->id, 'clinic_id' => $c['product']->clinic_id, 'name' => $c['product']->name,
            'batch_number' => $c['product']->batch_number, 'manufacture_date' => $c['product']->manufacture_date?->toDateString(),
            'expiry_date' => $c['product']->expiry_date?->toDateString(), 'cleared' => $c['clear'],
            'lots' => DB::table('inventory_lots')->where('product_id', $c['product']->id)->get(['id', 'batch_number', 'manufacture_date', 'expiry_date'])->all(),
        ], $changes), JSON_PRETTY_PRINT));

        $lots = 0;
        DB::transaction(function () use ($changes, &$lots) {
            foreach ($changes as $change) {
                $product = $change['product'];
                DB::table('products')->where('id', $product->id)->update(array_fill_keys($change['clear'], null));
                $lots += $this->clearLots($product, $change['clear'], $change['tracked']);
            }
        });

        $this->info('Cleared '.count($changes)." products and {$lots} stock batches. Old values saved to storage/app/{$backup}.");
        $this->line('Drugs now missing a batch or date: '.Product::withoutGlobalScopes()->missingBatchExpiry()
            ->when($this->option('clinic'), fn ($q, $clinic) => $q->where('products.clinic_id', $clinic))->count()
            .' (Products page → "Missing batch/expiry").');

        return self::SUCCESS;
    }

    /** @return list<string> the columns to empty */
    private function fieldsToClear(Product $product, bool $tracked): array
    {
        $filled = array_values(array_filter(['batch_number', 'manufacture_date', 'expiry_date'], fn ($f) => $product->getRawOriginal($f) !== null));
        if (! $tracked) return $filled;

        $clear = [];
        $placeholder = self::isPlaceholderBatch($product->batch_number);
        $neverExpires = $product->expiry_date && $product->expiry_date->year >= 2099;
        $madeWhenAdded = $product->manufacture_date && $product->created_at
            && $product->manufacture_date->toDateString() === $product->created_at->toDateString();

        if ($placeholder) $clear[] = 'batch_number';
        if (($placeholder || $neverExpires) && $madeWhenAdded) $clear[] = 'manufacture_date';
        if ($neverExpires || ($placeholder && $madeWhenAdded)) $clear[] = 'expiry_date';

        return array_values(array_intersect(['batch_number', 'manufacture_date', 'expiry_date'], array_intersect($clear, $filled)));
    }

    /** Stock batches carry the product's values: an untracked product's lose them all, a drug's only the made-up ones. */
    private function clearLots(Product $product, array $clear, bool $tracked): int
    {
        $touched = 0;
        foreach ($clear as $field) {
            $query = DB::table('inventory_lots')->where('product_id', $product->id)->whereNotNull($field);
            if ($tracked) {
                $old = $product->getRawOriginal($field);
                $query->where($field, $field === 'batch_number' ? $old : substr((string) $old, 0, 10));
            }
            $touched += $query->update([$field => null]);
        }

        return $touched;
    }

    private function report(array $changes): void
    {
        $rows = collect($changes)->groupBy(fn ($c) => $c['product']->clinic_id)->map(fn ($group, $clinic) => [
            $clinic,
            $group->where('tracked', false)->count(),
            $group->where('tracked', true)->filter(fn ($c) => in_array('batch_number', $c['clear'], true))->count(),
            $group->where('tracked', true)->filter(fn ($c) => in_array('expiry_date', $c['clear'], true))->count(),
        ])->values()->all();
        $this->table(['Clinic', 'Non-drug products cleared', 'Drug batches cleared', 'Drug expiries cleared'], $rows);

        foreach (collect($changes)->where('tracked', true)->take(15) as $c) {
            $p = $c['product'];
            $this->line("  drug #{$p->id} {$p->name}: {$p->batch_number} / ".($p->manufacture_date?->toDateString() ?? '-').' / '
                .($p->expiry_date?->toDateString() ?? '-').' → clears '.implode(', ', $c['clear']));
        }
    }
}
