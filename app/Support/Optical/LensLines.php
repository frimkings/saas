<?php

namespace App\Support\Optical;

use App\Models\OpticalProduct;

/**
 * An optical centre's lens lines (10 Dec 2026): design + treatment (+ form), e.g. "Progressive|Photo Gray BlueCut",
 * built from its active lens stock. The clinic picks one when it sends glasses, so the order arrives as a line the
 * centre stocks instead of the doctor's own words ("Progressive Blue Block Photo").
 */
class LensLines
{
    public const DESIGNS = ['Single Vision', 'Progressive', 'Bifocal'];

    /** Words a doctor writes for a treatment, and the treatment names they match. */
    private const FEATURES = [
        'blue' => '/blue|\bbb\b|\bbc\b/i',
        'photo' => '/photo|transition|reactolite|chrom|\bpg\b|grey|gray/i',
        'ar' => '/\bar\b|anti.?reflect|anti.?glare|\bhmc\b|\bmc\b|multi.?coat/i',
        'tint' => '/tint|sun|polari/i',
    ];

    /**
     * The current clinic's lines, "design|coating[|form]" => label, single vision first.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $designs = self::DESIGNS;

        return OpticalProduct::whereNotNull('lens_specs')->where('is_active', true)->pluck('lens_specs')
            ->filter(fn ($specs) => data_get($specs, 'sphere') !== null && in_array(data_get($specs, 'design'), $designs, true) && (string) data_get($specs, 'coating') !== '')
            ->map(fn ($specs) => array_filter([data_get($specs, 'design'), (string) data_get($specs, 'coating'), (string) data_get($specs, 'form')], fn ($part) => $part !== ''))
            ->unique(fn ($line) => implode('|', $line))
            ->sortBy([fn ($a, $b) => array_search($a[0], $designs) <=> array_search($b[0], $designs), fn ($a, $b) => strcasecmp($a[2] ?? '', $b[2] ?? ''), fn ($a, $b) => strcasecmp($a[1], $b[1])])
            ->mapWithKeys(fn ($line) => [implode('|', $line) => LensOptions::label('design', $line[0])
                .(isset($line[2]) ? ' '.LensOptions::label('form', $line[2]) : '').' – '.LensOptions::label('treatment', $line[1])])->all();
    }

    /** The line key of a stock option (lens_type, coating, form). */
    public static function keyOf(array $option): string
    {
        return implode('|', array_filter([(string) ($option['lens_type'] ?? ''), (string) ($option['coating'] ?? ''), (string) ($option['form'] ?? '')], fn ($part) => $part !== ''));
    }

    /**
     * The line that best fits what the doctor wrote: the same design, then the treatment with the most of the
     * features asked for (blue, photo, AR, tint) and the fewest not asked for. Null when the design can't be told
     * (nothing written, or no design word with an ADD) or no line of that design is stocked.
     *
     * @param array<string, string> $choices from choices()
     */
    /** The design a lens name or the doctor's words name (Single Vision, Bifocal, Progressive), or null. */
    public static function design(?string $text): ?string
    {
        $text = strtolower(trim((string) $text));

        return match (true) {
            str_contains($text, 'prog') || str_contains($text, 'varifocal') || (bool) preg_match('/\bpal\b/', $text) => 'Progressive',
            str_contains($text, 'bif') || (bool) preg_match('/\bbf\b|flat.?top|\bft\b|kryptok|executive/', $text) => 'Bifocal',
            str_contains($text, 'single') || (bool) preg_match('/\bsv\b|distance|reading|near/', $text) => 'Single Vision',
            default => null,
        };
    }

    public static function match(array $choices, ?string $text, array $rx = []): ?string
    {
        $text = strtolower(trim((string) $text));
        $design = self::design($text);
        $hasAdd = (float) data_get($rx, 'od.add') > 0 || (float) data_get($rx, 'os.add') > 0;
        if ($design === null) {
            if ($text === '' || $hasAdd) return null;
            $design = 'Single Vision';
        }
        $wanted = self::features($text);
        $best = null;
        $bestScore = null;
        foreach ($choices as $key => $label) {
            [$lineDesign, $coating] = array_pad(explode('|', $key, 3), 2, '');
            if ($lineDesign !== $design) continue;
            $has = self::features($coating.' '.$label);
            // Photo, blue and tint make the lens; AR is on most lenses, so it counts for less either way.
            $weight = fn (array $features, int $strong, int $weak) => array_sum(array_map(fn ($f) => $f === 'ar' ? $weak : $strong, $features));
            $score = $weight(array_intersect($wanted, $has), 10, 4) - $weight(array_diff($has, $wanted), 3, 1) - $weight(array_diff($wanted, $has), 8, 2);
            // A form other than Standard is only chosen when nothing plainer fits as well.
            if (substr_count($key, '|') > 1) $score -= 1;
            if ($bestScore === null || $score > $bestScore) [$best, $bestScore] = [$key, $score];
        }

        return $best;
    }

    /** @return list<string> */
    public static function features(string $text): array
    {
        return array_keys(array_filter(self::FEATURES, fn ($pattern) => (bool) preg_match($pattern, $text)));
    }

    /** Whether a stock option belongs to a line. */
    public static function optionIn(array $option, string $line): bool
    {
        return $line !== '' && self::keyOf($option) === $line;
    }
}
