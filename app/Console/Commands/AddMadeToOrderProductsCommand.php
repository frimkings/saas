<?php

namespace App\Console\Commands;

use App\Models\AuditTrail;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Adds a list of made-to-order products (lenses, by default) to a clinic's catalogue from a CSV
 * (1 Dec 2026: Delcielo's old software had no lens list, so the migration brought none across).
 * Made to order means no stock is counted and the till sells them at any quantity, as the Products
 * page does when "made to order" is ticked. A name the clinic already has is left alone, so running
 * the file twice changes nothing; --update-costs then sets only their cost price.
 *
 * The CSV has a header row with "Name" and "Selling Price", and optionally "Cost Price" (default 0).
 */
class AddMadeToOrderProductsCommand extends Command
{
    protected $signature = 'products:add-made-to-order {clinic : The clinic id} {file : CSV of names and prices}
        {--category=Lenses : The clinic\'s category to put them in}
        {--create-category= : If the clinic has no such category, create it with this type (lens, drug, frame, product)}
        {--prefix=LNS : Batch number prefix}
        {--stocked : Counted stock instead of made to order (a drug; book the count with stock:opening)}
        {--update-costs : Also set the cost price of products already in this category (selling prices stay; a blank or 0 cost is ignored)}
        {--allow-unpriced : Also add rows with no selling price, not on sale (no stock, not made to order) until priced; with --update-costs a later price in the file puts them on sale}
        {--commit : Add them (otherwise a dry run)}';

    private int $userId;

    protected $description = 'Add made-to-order products (e.g. lenses) to a clinic from a CSV (dry run unless --commit)';

    public function handle(): int
    {
        $branch = Branch::withoutGlobalScopes()->where('clinic_id', $this->argument('clinic'))->orderByDesc('is_default')->orderBy('id')->first();
        if (! $branch) {
            $this->error('No such clinic.');
            return self::FAILURE;
        }
        $user = $branch->users()->wherePivot('status', 'active')->orderBy('users.id')->first();
        if (! $user) {
            $this->error('The clinic has no active staff to record the change under.');
            return self::FAILURE;
        }
        $this->userId = (int) $user->id;
        $rows = $this->readFile((string) $this->argument('file'));
        if ($rows === null) return self::FAILURE;

        $context = app(TenantContext::class);
        $context->set($user, $branch->clinic, $branch, [$branch->id]);
        try {
            $commit = (bool) $this->option('commit');
            $category = Category::query()->where('name', $this->option('category'))->first();
            if (! $category) {
                $type = strtolower((string) $this->option('create-category'));
                if (! in_array($type, ['lens', 'drug', 'frame', 'product'], true)) {
                    $this->error('The clinic has no category called "'.$this->option('category').'". Add --create-category=lens (or drug, frame, product) to create it.');
                    return self::FAILURE;
                }
                $category = new Category(['user_id' => $this->userId, 'name' => $this->option('category'), 'type' => $type]);
                if ($commit) $category->save();
                $this->info(($commit ? 'Created' : 'Would create')." category {$category->name} ({$type}).");
            }

            $this->info(($commit ? 'ADDING' : 'DRY RUN').": {$branch->clinic->name}, category {$category->name}, recorded as {$user->name}");

            $key = fn (string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)));
            $existing = Product::withTrashed()->pluck('name')->map($key)->flip();
            $report = [];
            $added = $costed = 0;
            foreach ($rows as [$name, $sell, $cost]) {
                $product = $this->option('update-costs') && $cost > 0 && $category->exists
                    ? Product::query()->where('category_id', $category->id)->get()->first(fn (Product $p) => $key($p->name) === $key($name))
                    : null;
                if ($product) {
                    $old = (float) $product->cost_price;
                    if ((float) $product->selling_price <= 0 && $sell >= $cost) {
                        if ($commit) {
                            $product->update(['selling_price' => $sell, 'cost_price' => $cost, 'made_to_order' => ! $this->option('stocked')]);
                            AuditTrail::record('product.updated', "{$product->name} priced and put on sale from a catalogue file", $product,
                                ['selling_price' => 0, 'cost_price' => $old], ['selling_price' => $sell, 'cost_price' => $cost], null, true);
                        }
                        $report[] = [$name, number_format($sell, 2), number_format($cost, 2), ($commit ? 'priced' : 'will be priced').' and put on sale'];
                        $costed += abs($old - $cost) < 0.005 ? 0 : 1;
                        continue;
                    }
                    $status = match (true) {
                        abs($old - $cost) < 0.005 => 'cost already right',
                        (float) $product->selling_price > 0 && $cost > (float) $product->selling_price => 'cost above its selling price: skipped',
                        default => ($commit ? 'cost changed' : 'cost will change').' from '.number_format($old, 2),
                    };
                    if (str_contains($status, ' from ')) {
                        if ($commit) {
                            $product->update(['cost_price' => $cost]);
                            AuditTrail::record('product.updated', "Cost price of {$product->name} set from a catalogue file", $product,
                                ['cost_price' => $old], ['cost_price' => $cost], null, true);
                        }
                        $costed++;
                    }
                    $report[] = [$name, number_format((float) $product->selling_price, 2), number_format($cost, 2), $status];
                    continue;
                }
                $status = match (true) {
                    $existing->has($key($name)) => 'already in the catalogue: left alone',
                    $sell <= 0 && $this->option('allow-unpriced') => 'ok',
                    $sell <= 0 => 'no selling price: skipped',
                    $cost > $sell => 'cost above selling price: skipped',
                    default => 'ok',
                };
                if ($status === 'ok') {
                    if ($commit) $this->add($category, $name, $sell, $cost);
                    $existing->put($key($name), true);
                    $added++;
                    $status = $commit ? 'added' : 'will be added';
                    if ($sell <= 0) $status .= ', not on sale until priced';
                }
                $report[] = [$name, number_format($sell, 2), number_format($cost, 2), $status];
            }

            $this->table(['Product', 'Selling', 'Cost', 'Result'], $report);
            $this->info(($commit ? 'Added' : 'Would add')." {$added} of ".count($rows).' products.');
            if ($this->option('update-costs')) $this->info(($commit ? 'Set' : 'Would set')." the cost of {$costed} products already there.");
            if (! $commit) $this->comment('Nothing was changed. Run again with --commit to save.');
        } finally {
            $context->clear();
        }

        return self::SUCCESS;
    }

    private function add(Category $category, string $name, float $sell, float $cost): void
    {
        $prefix = strtoupper((string) $this->option('prefix'));
        $n = 1;
        do {
            $batch = $prefix.'-'.str_pad((string) $n++, 3, '0', STR_PAD_LEFT);
        } while (Product::withTrashed()->where('batch_number', $batch)->exists());

        $product = Product::create([
            'user_id' => $this->userId,
            'name' => $name,
            'category_id' => $category->id,
            'batch_number' => $batch,
            'quantity' => 0,
            'made_to_order' => $sell > 0 && ! $this->option('stocked'),
            'cost_price' => $cost,
            'selling_price' => $sell,
            'manufacture_date' => now()->toDateString(),
            'expiry_date' => $this->option('stocked') ? now()->addYears(2)->toDateString() : '2099-12-31',
        ]);

        $kind = $product->made_to_order ? 'made to order' : 'stocked';
        AuditTrail::record('product.created', "Added {$name} ({$category->name}, {$kind}) from a catalogue file", $product,
            [], ['selling_price' => $sell, 'cost_price' => $cost, 'made_to_order' => (bool) $product->made_to_order], null, true);
    }

    /** @return list<array{0: string, 1: float, 2: float}>|null */
    private function readFile(string $path): ?array
    {
        if (! is_file($path)) $path = base_path($path);
        if (! is_file($path)) {
            $this->error("File not found: {$path}");
            return null;
        }
        $handle = fopen($path, 'r');
        $header = array_map(fn ($h) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle) ?: []);
        $nameAt = array_search('name', $header, true);
        $sellAt = array_search('selling price', $header, true);
        $costAt = array_search('cost price', $header, true);
        if ($nameAt === false || $sellAt === false) {
            $this->error('The file needs "Name" and "Selling Price" columns.');
            fclose($handle);
            return null;
        }

        $money = fn ($v) => (float) str_replace([',', ' '], '', (string) $v);
        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $name = trim((string) ($row[$nameAt] ?? ''));
            if ($name === '') continue;
            $rows[] = [$name, $money($row[$sellAt] ?? 0), $costAt === false ? 0.0 : $money($row[$costAt] ?? 0)];
        }
        fclose($handle);

        return $rows;
    }
}
