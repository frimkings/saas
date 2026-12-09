<?php

namespace App\Support\Clinical;

use App\Models\Product;
use App\Models\Setting;
use App\Support\Access\Access;

/**
 * The owner's prescribing switches (Settings → Prescribing, 9 Dec 2026).
 *
 * - Doctors see prices: prices on the doctor's Prescription and Refraction tabs. Off, the doctor still
 *   picks drugs and lenses, without amounts. Owners and Managers (dashboard.view) always see them.
 * - Front desk prices lenses: the doctor names the lens type only (e.g. "Bifocal"); the till then
 *   offers "Lens for this prescription" and the cashier picks the lens and its price with the patient.
 */
final class PrescribingRules
{
    public static function doctorsSeePrices(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->doctors_see_prices ?? true);
    }

    /** May the signed-in person see prices on the patient file's Prescription and Refraction tabs? */
    public static function showPricesToMe(): bool
    {
        return self::doctorsSeePrices() || Access::can('dashboard.view');
    }

    public static function deskPricesLenses(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->desk_prices_lenses ?? false);
    }

    /** When "Front desk chooses the lens" was turned on; earlier prescriptions don't wait at the till. */
    public static function deskPricesLensesSince(?Setting $settings = null): ?\Carbon\CarbonInterface
    {
        $settings ??= Setting::getSettings();

        return self::deskPricesLenses($settings) ? $settings?->desk_prices_lenses_since : null;
    }

    /** A lens product: its category is typed "lens" or named like it (same rule the till uses). */
    public static function isLens(Product $product): bool
    {
        $type = strtolower((string) ($product->category->type ?? ''));
        $name = strtolower((string) ($product->category->name ?? ''));

        return $type === 'lens' || str_contains($name, 'lens');
    }
}
