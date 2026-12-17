<?php

namespace App\Services\Optical;

use App\Models\Branch;
use App\Models\Product;
use App\Services\OpticalLensAvailabilityService;
use App\Support\Clinical\PrescribingRules;
use App\Support\Optical\LensLines;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/**
 * One lens choice from doctor to lab (14 Dec 2026).
 *
 * The doctor picks one of the clinic's lens products for the prescription, seeing its stock: here (the
 * till's own stock) and, when the glasses are made at the clinic's lab branch, whether that lab has the
 * lens for these powers. The till bills that lens, and the order made at payment holds it at the lab.
 */
class InHouseLensService
{
    /** The lenses the doctor (and the till) choose from, grouped by design, each with its stock here. */
    public function choices(): Collection
    {
        return Product::with('category')->inActiveCategory()
            ->whereHas('category', fn ($c) => $c->where(fn ($q) => $q->where('type', 'lens')->orWhere('name', 'like', '%lens%')))
            ->where('selling_price', '>', 0)
            ->orderBy('name')->limit(300)->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'price' => (float) $product->selling_price,
                'design' => LensLines::design($product->name) ?? 'Other lenses',
                'stock' => $this->stockHere($product),
            ])
            ->sortBy(fn ($lens) => array_search($lens['design'], ['Single Vision', 'Bifocal', 'Progressive', 'Other lenses'], true))
            ->groupBy('design');
    }

    /** 'in_stock', 'made_to_order' or 'out' for the till's stock of this lens. */
    public function stockHere(Product $product): string
    {
        if ($product->made_to_order) return 'made_to_order';

        return (int) $product->quantity > 0 ? 'in_stock' : 'out';
    }

    public static function stockLabel(string $stock): string
    {
        return match ($stock) {
            'in_stock' => 'in stock',
            'made_to_order' => 'order in',
            default => 'out of stock',
        };
    }

    /** The prescription as lens measurements, from the doctor's working state or a saved refraction's fields. */
    public static function rx(array $fields): array
    {
        $eye = fn (string $side) => [
            'sph' => $fields["subjective_{$side}_sphere"] ?? null, 'cyl' => $fields["subjective_{$side}_cylinder"] ?? null,
            'axis' => $fields["subjective_{$side}_axis"] ?? null, 'add' => $fields["subjective_{$side}_add"] ?? null,
        ];

        return ['od' => $eye('od'), 'os' => $eye('os'), 'pd' => $fields['pd'] ?? null];
    }

    /**
     * At the clinic's lab branch (when this branch sends its glasses there): the lens line matching this lens,
     * and whether the lab has it for these powers. Null when there is no lab, no line or no powers to check.
     * Returns lab (name), key, split, status ('in_stock' both eyes, 'part' one eye, 'order_in').
     */
    public function atLab(string $lensName, array $rx): ?array
    {
        $lab = app(BranchLabService::class)->hereSendsToLab();
        if (! $lab || ! is_numeric(data_get($rx, 'od.sph')) || ! is_numeric(data_get($rx, 'os.sph'))) return null;

        return app(TenantContext::class)->atBranch(Branch::findOrFail($lab->id), function () use ($lensName, $rx, $lab) {
            $key = LensLines::match(LensLines::choices(), $lensName, $rx);
            if (! $key) return null;
            $options = collect(app(OpticalLensAvailabilityService::class)->stockOptions($rx))
                ->filter(fn ($option) => ! empty($option['split']) && LensLines::keyOf($option) === $key);
            $best = $options->firstWhere('status', 'available') ?? $options->firstWhere('status', 'partial') ?? $options->first();

            return [
                'lab' => $lab->name, 'lab_id' => $lab->id, 'key' => $best['key'] ?? null, 'split' => $best['split'] ?? [],
                'status' => match ($best['status'] ?? null) { 'available' => 'in_stock', 'partial' => 'part', default => 'order_in' },
            ];
        });
    }

    /** One line for the doctor and the till: this lens's stock here and at the lab. */
    public function summary(Product $product, array $rx): string
    {
        $parts = ['Here: '.self::stockLabel($this->stockHere($product))];
        try {
            $lab = $this->atLab($product->name, $rx);
        } catch (\Throwable $e) {
            $lab = null;
        }
        if ($lab) {
            $parts[] = 'At the '.$lab['lab'].' lab for this prescription: '.match ($lab['status']) {
                'in_stock' => 'in stock, a pair is held when the patient pays',
                'part' => 'one eye in stock, the other ordered in',
                default => 'not in stock, ordered in',
            };
        }

        return implode(' · ', $parts);
    }

    /** Whether the doctor picks a lens product here (not when the front desk chooses the lens). */
    public static function doctorPicks(): bool
    {
        return ! PrescribingRules::deskPricesLenses();
    }
}
