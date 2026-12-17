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

    /** The front desk may add drugs and lenses to a patient's bill at the till, not only the doctor. */
    /** 14 Dec 2026: the owner shows doctors the Lens availability box on the Refraction tab (off until turned on). */
    public static function doctorsSeeLensStock(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->doctors_see_lens_stock ?? false);
    }

    /**
     * 14 Dec 2026: lens prices on the doctor's Refraction tab are the owner's choice, in-house and Optical Suite apart
     * (so staff need not learn what lenses cost). Owners and managers always see them; nobody else when "Doctors see prices" is off.
     */
    public static function showInHouseLensPricesToMe(): bool
    {
        return Access::can('dashboard.view') || (self::doctorsSeePrices() && (bool) (Setting::getSettings()?->doctors_see_inhouse_lens_prices ?? false));
    }

    public static function showOpticalLensPricesToMe(): bool
    {
        return Access::can('dashboard.view') || (self::doctorsSeePrices() && (bool) (Setting::getSettings()?->doctors_see_optical_lens_prices ?? false));
    }

    /** 14 Dec 2026: the front desk may change the lens the doctor chose, with a reason (the doctor's choice is kept). */
    public static function deskChangesDoctorLens(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return ! self::deskPricesLenses($settings) && (bool) ($settings?->desk_changes_doctor_lens ?? false);
    }

    public static function deskAddsRxItems(?Setting $settings = null): bool
    {
        $settings ??= Setting::getSettings();

        return (bool) ($settings?->desk_adds_rx_items ?? false);
    }

    /** When "Front desk chooses the lens" was turned on; earlier prescriptions don't wait at the till. */
    public static function deskPricesLensesSince(?Setting $settings = null): ?\Carbon\CarbonInterface
    {
        $settings ??= Setting::getSettings();

        return self::deskPricesLenses($settings) ? $settings?->desk_prices_lenses_since : null;
    }

    /** The lens family named in a lens type or product name: single, bifocal or progressive (null when it doesn't say). */
    public static function lensFamily(?string $text): ?string
    {
        $text = ' '.strtolower((string) $text).' ';

        return match (true) {
            (bool) preg_match('/progressive|varifocal|multifocal|free ?form/', $text) => 'progressive',
            (bool) preg_match('/bifocal|kryptok|flat ?top|d-?seg/', $text) => 'bifocal',
            (bool) preg_match('/single|\bsv\b|reader|distance/', $text) => 'single',
            default => null,
        };
    }

    /** The lens picked at the till is another family than the doctor asked for (e.g. Progressive for Bifocal). */
    public static function lensFamilyDiffers(?string $askedFor, ?string $productName): bool
    {
        $asked = self::lensFamily($askedFor);
        $picked = self::lensFamily($productName);

        return $asked && $picked && $asked !== $picked;
    }

    /** Label for a family, for messages. */
    public static function lensFamilyLabel(?string $family): string
    {
        return ['single' => 'Single Vision', 'bifocal' => 'Bifocal', 'progressive' => 'Progressive'][$family] ?? 'another type';
    }

    /** A lens product: its category is typed "lens" or named like it (same rule the till uses). */
    public static function isLens(Product $product): bool
    {
        $type = strtolower((string) ($product->category->type ?? ''));
        $name = strtolower((string) ($product->category->name ?? ''));

        return $type === 'lens' || str_contains($name, 'lens');
    }
}
