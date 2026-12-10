<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/** Platform-wide key/value settings (not scoped to a clinic). */
class PlatformSetting extends Model
{
    public const SUPPORT_KEYS = ['support_name', 'support_phone', 'support_whatsapp', 'support_email'];

    /** USSD code clinics dial to pay the platform (subscription, add-ons, SMS credits). */
    public const PAYMENT_CODE_KEY = 'payment_ussd_code';
    public const DEFAULT_PAYMENT_CODE = '*713*62#';

    /** Redesigned patient folder (launch 1 Jan 2027): 'on', 'off' (default) or a start date 'YYYY-MM-DD'. */
    public const NEW_PATIENT_FOLDER_KEY = 'new_patient_folder';

    protected $fillable = ['key', 'value'];

    /** Clinics given the redesigned patient folder before it is on for everyone (early access), comma-separated ids. */
    public const NEW_PATIENT_FOLDER_EARLY_KEY = 'new_patient_folder_early';

    /**
     * Whether this clinic (default: the current one) gets the redesigned patient folder: it is on for everyone,
     * or the clinic has early access.
     */
    public static function newPatientFolder(?int $clinicId = null): bool
    {
        if (static::newPatientFolderForEveryone()) {
            return true;
        }
        $clinicId ??= app(\App\Support\Tenancy\TenantContext::class)->clinicId();

        return $clinicId !== null && in_array((int) $clinicId, static::newPatientFolderEarlyClinics(), true);
    }

    /** @return int[] */
    public static function newPatientFolderEarlyClinics(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) static::get(self::NEW_PATIENT_FOLDER_EARLY_KEY, '')))));
    }

    /** On for every clinic: switched on, or its start date has come. Off until set. */
    public static function newPatientFolderForEveryone(): bool
    {
        $value = (string) static::get(self::NEW_PATIENT_FOLDER_KEY, 'off');
        if ($value === 'on') {
            return true;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && ! today()->lt(\Carbon\Carbon::parse($value));
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::cached()[$key] ?? $default;
    }

    public static function put(array $values): void
    {
        foreach ($values as $key => $value) {
            static::updateOrCreate(['key' => $key], ['value' => filled($value) ? trim((string) $value) : null]);
        }
        Cache::forget('platform_settings');
    }

    /** Support contact shown to locked clinics, falling back to the PLATFORM_SUPPORT_* environment values. */
    public static function support(): array
    {
        return [
            'name'     => static::get('support_name') ?? config('app.support.name') ?? config('app.name'),
            'phone'    => static::get('support_phone') ?? config('app.support.phone'),
            'whatsapp' => static::get('support_whatsapp') ?? config('app.support.whatsapp'),
            'email'    => static::get('support_email') ?? config('app.support.email'),
        ];
    }

    /**
     * The code clinics dial to pay, or null when the platform admin cleared it (the prompt is then hidden).
     * Until it is first saved, the default code is used.
     */
    public static function paymentCode(): ?string
    {
        $settings = static::cached();

        return array_key_exists(self::PAYMENT_CODE_KEY, $settings) ? ($settings[self::PAYMENT_CODE_KEY] ?: null) : self::DEFAULT_PAYMENT_CODE;
    }

    /** "Dial *713*62# Follow the Prompt to Make payment", or null when no code is set. */
    public static function paymentPrompt(): ?string
    {
        $code = static::paymentCode();

        return $code ? "Dial {$code} and follow the prompt to make payment." : null;
    }

    /**
     * Branding for guest pages (login, password reset). In multi-clinic mode these pages are
     * shared by every clinic, so they show the developer/platform details instead of any one
     * clinic's name and logo. Single-clinic installs keep that clinic's branding.
     */
    public static function guestBranding(): array
    {
        if (config('tenancy.enabled')) {
            $support = static::support();

            return ['name' => $support['name'], 'logo' => null, 'phone' => $support['phone'],
                'email' => $support['email'], 'platform' => true];
        }

        $settings = Setting::getSettings();

        return ['name' => $settings->clinic_name ?? config('app.name', 'Eye Clinic'), 'logo' => $settings->logoDataUri(),
            'phone' => null, 'email' => null, 'platform' => false];
    }

    private static function cached(): array
    {
        try {
            return Cache::rememberForever('platform_settings', fn () => static::query()->pluck('value', 'key')->all());
        } catch (\Throwable) {
            return []; // table missing before migration
        }
    }
}
