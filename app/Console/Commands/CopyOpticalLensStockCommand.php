<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copy one optical account's stock lenses into another (14 Dec 2026: ICARE OPTICALS #18 → ADVANCED EYE CARE GHANA #11).
 *
 * - Each of the source's lenses (powers, prices) is added to the target with the source's quantity, as opening stock on the
 *   target's branch (a receipt movement that names where it came from). A lens the target already has (same lens key or SKU) is skipped.
 * - The source's range pair prices and the lens options its lenses use (e.g. a coating) are added when the target lacks them.
 * - The target's own lenses keep their counts; those priced 0 take the source's price for the same design
 *   (exact coating first, else BlueCut for BlueCut and the plainer coating otherwise).
 *
 * Without --commit it is a dry run: done in a transaction, reported, and rolled back. Nothing is deleted.
 */
class CopyOpticalLensStockCommand extends Command
{
    protected $signature = 'optical:copy-lens-stock {from : Source clinic id} {to : Target clinic id} {--branch= : Target branch id (needed when the target has several)} {--commit : Make the changes (otherwise a dry run)}';

    protected $description = 'Copy an optical account\'s stock lenses, quantities and prices into another clinic (dry run unless --commit)';

    public function handle(): int
    {
        $from = (int) $this->argument('from');
        $to = (int) $this->argument('to');
        if ($from === $to) { $this->error('Source and target are the same clinic.'); return self::FAILURE; }

        $source = DB::table('clinics')->find($from);
        $target = DB::table('clinics')->find($to);
        if (!$source || !$target) { $this->error('Clinic not found.'); return self::FAILURE; }

        $branches = DB::table('branches')->where('clinic_id', $to)->orderBy('id')->pluck('id');
        $branchId = $this->option('branch') ? (int) $this->option('branch') : ($branches->count() === 1 ? (int) $branches->first() : 0);
        if (!$branchId || !$branches->contains($branchId)) {
            $this->error('Give the target branch with --branch= ('.$branches->implode(', ').').');
            return self::FAILURE;
        }

        $this->info(($this->option('commit') ? 'Copying' : 'Dry run: copying')." lens stock from {$source->name} (#{$from}) to {$target->name} (#{$to}), branch #{$branchId}.");

        DB::beginTransaction();
        try {
            $report = $this->copy($from, $to, $branchId, $source->name);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        foreach ($report['lines'] as $line) $this->line($line);

        if ($this->option('commit')) {
            DB::commit();
            $this->info('Done.');
        } else {
            DB::rollBack();
            $this->warn('Dry run: nothing was changed. Run again with --commit.');
        }

        return self::SUCCESS;
    }

    private function copy(int $from, int $to, int $branchId, string $sourceName): array
    {
        $now = now();
        $lines = [];

        $sourceLenses = DB::table('optical_products')->where('clinic_id', $from)->where('type', 'lens')->whereNull('deleted_at')->orderBy('id')->get();
        $sourceQty = DB::table('optical_product_stocks')->where('clinic_id', $from)
            ->selectRaw('optical_product_id, SUM(quantity) qty, MAX(reorder_level) reorder_level, MAX(lens_reorder_pairs) lens_reorder_pairs, MAX(lens_target_pairs) lens_target_pairs')
            ->groupBy('optical_product_id')->get()->keyBy('optical_product_id');
        $sourceSupplier = DB::table('optical_product_stock_movements')->where('clinic_id', $from)->where('movement_type', 'receipt')
            ->whereNotNull('supplier')->select('optical_product_id', 'supplier')->get()->pluck('supplier', 'optical_product_id');

        $targetKeys = DB::table('optical_products')->where('clinic_id', $to)->whereNotNull('lens_key')->pluck('lens_key')->flip();
        $targetSkus = DB::table('optical_products')->where('clinic_id', $to)->pluck('sku')->map(fn ($s) => mb_strtolower($s))->flip();
        $categoryNames = DB::table('optical_categories')->where('clinic_id', $from)->pluck('name', 'id');
        $targetCategories = DB::table('optical_categories')->where('clinic_id', $to)->get()->keyBy(fn ($c) => mb_strtolower($c->name));

        $added = 0; $skipped = 0; $pieces = 0;
        foreach ($sourceLenses as $lens) {
            if (($lens->lens_key && $targetKeys->has($lens->lens_key)) || $targetSkus->has(mb_strtolower($lens->sku))) { $skipped++; continue; }

            $categoryId = null;
            if ($lens->optical_category_id && ($name = $categoryNames[$lens->optical_category_id] ?? null)) {
                $categoryId = $targetCategories[mb_strtolower($name)]->id ?? null;
            }

            $id = DB::table('optical_products')->insertGetId([
                'clinic_id' => $to, 'optical_category_id' => $categoryId, 'type' => 'lens', 'sku' => $lens->sku, 'name' => $lens->name,
                'brand' => $lens->brand, 'specifications' => $lens->specifications, 'cost_price' => $lens->cost_price,
                'selling_price' => $lens->selling_price, 'is_active' => $lens->is_active, 'lens_specs' => $lens->lens_specs,
                'details' => $lens->details, 'lens_key' => $lens->lens_key, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $stock = $sourceQty[$lens->id] ?? null;
            $qty = (int) ($stock->qty ?? 0);
            DB::table('optical_product_stocks')->insert([
                'clinic_id' => $to, 'branch_id' => $branchId, 'optical_product_id' => $id, 'quantity' => $qty,
                'reorder_level' => (int) ($stock->reorder_level ?? 5), 'lens_reorder_pairs' => $stock->lens_reorder_pairs ?? null,
                'lens_target_pairs' => $stock->lens_target_pairs ?? null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($qty > 0) {
                DB::table('optical_product_stock_movements')->insert([
                    'clinic_id' => $to, 'branch_id' => $branchId, 'optical_product_id' => $id, 'user_id' => null,
                    'quantity_change' => $qty, 'balance_after' => $qty, 'movement_type' => 'receipt',
                    'reason' => 'Opening stock', 'reference' => 'COPY-'.$from, 'supplier' => $sourceSupplier[$lens->id] ?? null,
                    'unit_cost' => $lens->cost_price, 'unit_price' => $lens->selling_price,
                    'notes' => "Copied from {$sourceName} lens stock on ".$now->format('d M Y').'.',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $added++; $pieces += $qty;
        }
        $lines[] = "Lenses added: {$added} ({$pieces} lenses in stock); already there, skipped: {$skipped}.";

        // Range pair prices the target doesn't have yet.
        $haveRanges = DB::table('optical_lens_prices')->where('clinic_id', $to)->pluck('range_key')->flip();
        $prices = 0;
        foreach (DB::table('optical_lens_prices')->where('clinic_id', $from)->get() as $row) {
            if ($haveRanges->has($row->range_key)) continue;
            $copy = (array) $row;
            unset($copy['id']);
            $copy['clinic_id'] = $to;
            $copy['updated_by'] = null;
            $copy['created_at'] = $now;
            $copy['updated_at'] = $now;
            DB::table('optical_lens_prices')->insert($copy);
            $prices++;
        }
        $lines[] = "Range pair prices added: {$prices}.";

        // Lens options the copied lenses use (design, form, treatment) that the target lacks.
        $used = ['design' => [], 'form' => [], 'treatment' => []];
        foreach ($sourceLenses as $lens) {
            $specs = json_decode((string) $lens->lens_specs, true) ?: [];
            foreach (['design' => 'design', 'form' => 'form', 'treatment' => 'coating'] as $kind => $field) {
                if (filled($specs[$field] ?? null)) $used[$kind][mb_strtolower($specs[$field])] = true;
            }
        }
        $options = 0;
        foreach ($used as $kind => $names) {
            $have = DB::table('optical_lens_options')->where('clinic_id', $to)->where('kind', $kind)->get();
            $haveNames = $have->pluck('name')->map(fn ($n) => mb_strtolower($n))->flip();
            $haveCodes = $have->pluck('code')->map(fn ($c) => mb_strtolower($c))->flip();
            foreach (DB::table('optical_lens_options')->where('clinic_id', $from)->where('kind', $kind)->get() as $row) {
                $name = mb_strtolower($row->name);
                if (!isset($names[$name]) || $haveNames->has($name)) continue;
                if ($haveCodes->has(mb_strtolower($row->code))) throw new RuntimeException("Lens option code clash: {$kind} {$row->code}.");
                $copy = (array) $row;
                unset($copy['id']);
                $copy['clinic_id'] = $to;
                $copy['created_at'] = $now;
                $copy['updated_at'] = $now;
                DB::table('optical_lens_options')->insert($copy);
                $lines[] = "Lens option added: {$kind} \"{$row->name}\".";
                $options++;
            }
        }
        if (!$options) $lines[] = 'Lens options: nothing missing.';

        // The target's own lenses priced 0: the source's price for the same design.
        $byDesign = [];
        foreach ($sourceLenses as $lens) {
            $specs = json_decode((string) $lens->lens_specs, true) ?: [];
            $design = (string) ($specs['design'] ?? '');
            $coating = (string) ($specs['coating'] ?? '');
            if ($design === '' || (float) $lens->selling_price <= 0) continue;
            $byDesign[$design][$coating][] = (float) $lens->selling_price;
        }
        $priceFor = function (string $design, string $coating) use ($byDesign): ?array {
            $coatings = $byDesign[$design] ?? [];
            if (!$coatings) return null;
            $mostCommon = fn (array $list) => (float) collect($list)->countBy(fn ($p) => (string) $p)->sortDesc()->keys()->first();
            if (isset($coatings[$coating])) return [$coating, $mostCommon($coatings[$coating])];
            $blue = fn (string $c) => str_contains(mb_strtolower(str_replace(' ', '', $c)), 'blue');
            $same = collect($coatings)->filter(fn ($list, $c) => $blue((string) $c) === $blue($coating));
            if ($same->isEmpty()) $same = collect($coatings);
            // The plainer (cheaper) of the matching coatings.
            $pick = $same->map(fn ($list) => $mostCommon($list))->sort();
            return [(string) $pick->keys()->first(), (float) $pick->first()];
        };
        $own = DB::table('optical_products')->where('clinic_id', $to)->where('type', 'lens')->whereNull('deleted_at')
            ->where('selling_price', '<=', 0)->where('created_at', '<', $now)->get();
        $priced = [];
        foreach ($own as $lens) {
            $specs = json_decode((string) $lens->lens_specs, true) ?: [];
            $design = (string) ($specs['design'] ?? '');
            $coating = (string) ($specs['coating'] ?? '');
            $match = $priceFor($design, $coating);
            if (!$match) continue;
            DB::table('optical_products')->where('id', $lens->id)->update(['selling_price' => $match[1], 'updated_at' => $now]);
            $label = "{$design} {$coating} → GHS ".number_format($match[1], 2)." (as {$sourceName} {$design} {$match[0]})";
            $priced[$label] = ($priced[$label] ?? 0) + 1;
        }
        foreach ($priced as $label => $count) $lines[] = "Own lenses priced: {$count} × {$label}.";
        if (!$priced) $lines[] = 'Own lenses priced: none needed.';

        return ['lines' => $lines];
    }
}
