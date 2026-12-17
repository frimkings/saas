<?php

namespace App\Services\Optical;

use App\Models\Branch;
use App\Services\OpticalLensAvailabilityService;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Services\OpticalLinks\OpticalOrderPageService;
use App\Support\Clinical\PrescribingRules;
use App\Support\LensDesign;
use App\Support\Tenancy\TenantContext;

/**
 * "Lens availability" on the doctor's Refraction tab (14 Dec 2026): a look, never a hold, at the stock lenses that fit the
 * final prescription where the glasses will be made: the clinic's own Optical Suite, its lab branch, or a linked optical centre.
 * Shown only when the clinic owner turns it on (Settings → Prescribing); a linked centre only when it shares its stock with that clinic.
 * Each lens shows In stock, which eye is in stock (the other ordered in), or Order in; never how many. A linked centre's trade prices are not shown to doctors;
 * the clinic's own prices only when the doctor may see prices. Lenses are held later, at Send to Optical or at the till.
 */
class DoctorLensAvailability
{
    public const MAX_ROWS = 8;

    /**
     * Where this clinic's glasses can be made, first the clinic's own.
     *
     * @return list<array{id: string, name: string}>
     */
    public function sources(): array
    {
        // Each owner decides: the clinic shows the box to its doctors; each optical centre shares its stock per linked clinic.
        if (! PrescribingRules::doctorsSeeLensStock()) return [];
        $sources = [];
        $where = app(InHouseSpectacleOrderService::class)->where();
        if (str_starts_with($where, 'lab:')) {
            $lab = Branch::find((int) substr($where, 4));
            if ($lab) $sources[] = ['id' => $where, 'name' => $lab->name.' lab'];
        } elseif ($where === 'here') {
            $sources[] = ['id' => 'here', 'name' => 'Our optical shop'];
        }
        foreach (app(OpticalLinkService::class)->sendTargets()->filter(fn ($partner) => (bool) $partner->share_lens_stock) as $partner) {
            $sources[] = ['id' => 'p:'.$partner->id, 'name' => (string) ($partner->clinic?->name ?: $partner->name)];
        }

        return $sources;
    }

    /** Both eyes have a sphere: the check can run. */
    public static function hasPowers(array $rx): bool
    {
        return is_numeric(data_get($rx, 'od.sph')) && is_numeric(data_get($rx, 'os.sph'));
    }

    /**
     * The lenses at one place for these powers, those of the doctor's lens design first, in stock first.
     *
     * @return array{source: string, rows: list<array{label: string, stock: string, price: ?float}>, error: ?string}
     */
    public function check(string $sourceId, array $rx, ?string $lensType = null): array
    {
        $source = collect($this->sources())->firstWhere('id', $sourceId);
        if (! $source) return ['source' => '', 'rows' => [], 'error' => 'This optical centre is not available any more.'];
        if (! self::hasPowers($rx)) return ['source' => $source['name'], 'rows' => [], 'error' => null];

        try {
            $rows = str_starts_with($sourceId, 'p:') ? $this->atPartner((int) substr($sourceId, 2), $rx) : $this->ours($sourceId, $rx);
        } catch (\Throwable $e) {
            report($e);
            return ['source' => $source['name'], 'rows' => [], 'error' => 'Couldn\'t check: the front desk will confirm the lens when the glasses are sent.'];
        }

        $wanted = self::designOf($lensType);
        $rank = ['in_stock' => 0, 'one_eye' => 1, 'order_in' => 2];
        $rows = collect($rows)
            ->sortBy([
                fn ($a, $b) => (int) ($wanted && $b['design'] === $wanted) <=> (int) ($wanted && $a['design'] === $wanted),
                fn ($a, $b) => $rank[$a['stock']] <=> $rank[$b['stock']],
                fn ($a, $b) => ($a['price'] ?? 0) <=> ($b['price'] ?? 0),
            ])
            ->unique('label')->take(self::MAX_ROWS)
            ->map(fn ($row) => ['label' => $row['label'], 'stock' => $row['stock'], 'eye' => $row['eye'], 'price' => $row['price']])
            ->values()->all();

        return ['source' => $source['name'], 'rows' => $rows, 'error' => null];
    }

    /** For one eye in stock, $eye says which: od (right) or os (left). */
    public static function stockText(string $stock, ?string $eye = null): string
    {
        if ($stock === 'one_eye') {
            return match ($eye) {
                'od' => 'OD in stock · OS order in',
                'os' => 'OS in stock · OD order in',
                default => 'One eye in stock',
            };
        }

        return ['in_stock' => 'In stock', 'order_in' => 'Order in'][$stock] ?? 'Order in';
    }

    /** Single Vision, Bifocal or Progressive from the doctor's lens wording. */
    public static function designOf(?string $lensType): ?string
    {
        $type = strtolower((string) $lensType);
        if ($type === '') return null;
        if (str_contains($type, 'prog')) return 'Progressive';
        if (str_contains($type, 'bif') || preg_match('/\bbf\b/', $type)) return 'Bifocal';

        return 'Single Vision';
    }

    private function measurements(array $rx): array
    {
        $out = [];
        foreach (['od', 'os'] as $eye) {
            $out[$eye] = ['sph' => (float) data_get($rx, "$eye.sph"), 'cyl' => (float) (data_get($rx, "$eye.cyl") ?: 0), 'add' => (float) (data_get($rx, "$eye.add") ?: 0)];
        }

        return $out;
    }

    /** The clinic's own Optical Suite, here or at its lab branch. */
    private function ours(string $sourceId, array $rx): array
    {
        $showPrices = PrescribingRules::showOpticalLensPricesToMe();
        $look = fn () => collect(app(OpticalLensAvailabilityService::class)->stockOptions($this->measurements($rx)))
            ->filter(fn ($option) => in_array($option['status'] ?? '', ['available', 'partial'], true))
            ->map(function ($option) use ($showPrices) {
                $split = $option['split'] ?? ['od' => 'stock', 'os' => 'stock'];
                $inStock = ($split['od'] ?? '') === 'stock' ? 1 : 0;
                $inStock += ($split['os'] ?? '') === 'stock' ? 1 : 0;

                return [
                    'label' => self::label($option),
                    'design' => (string) ($option['lens_type'] ?? ''),
                    'stock' => $inStock === 2 ? 'in_stock' : ($inStock === 1 ? 'one_eye' : 'order_in'),
                    'eye' => $inStock === 1 ? ((($split['od'] ?? '') === 'stock') ? 'od' : 'os') : null,
                    'price' => $showPrices && isset($option['price']) ? (float) $option['price'] : null,
                ];
            })->values()->all();

        if (str_starts_with($sourceId, 'lab:')) {
            return app(TenantContext::class)->atBranch(Branch::findOrFail((int) substr($sourceId, 4)), $look);
        }

        return $look();
    }

    /** A linked optical centre: what its ordering page would show, without its trade prices. */
    private function atPartner(int $partnerId, array $rx): array
    {
        $partner = app(OpticalLinkService::class)->sendTargets()->firstWhere('id', $partnerId);
        if (! $partner) return [];
        $options = app(OpticalOrderPageService::class)->lensOptionsWithLine($partner, OpticalOrderPageService::dataFromRx($rx));

        return collect($options)->map(function ($option) {
            $inStock = ($option['od'] === 'In stock' ? 1 : 0) + ($option['os'] === 'In stock' ? 1 : 0);

            return [
                'label' => (string) $option['label'],
                'design' => self::designOf((string) $option['label']) ?? '',
                'stock' => $inStock === 2 ? 'in_stock' : ($inStock === 1 ? 'one_eye' : 'order_in'),
                'eye' => $inStock === 1 ? ($option['od'] === 'In stock' ? 'od' : 'os') : null,
                'price' => null,
            ];
        })->all();
    }

    private static function label(array $option): string
    {
        $parts = array_filter([
            $option['lens_type'] ?? null,
            ($option['form'] ?? '') !== '' && LensDesign::isEyeSpecific($option['lens_type'] ?? null) ? $option['form'] : null,
            $option['coating'] ?? null,
            ($option['index'] ?? '') !== '' ? $option['index'] : null,
        ], fn ($part) => filled($part));

        return implode(' · ', $parts) ?: (string) ($option['label'] ?? 'Lens');
    }
}
