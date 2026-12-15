<?php

namespace App\Support\Messaging;

class PhoneNumber
{
    /** Normalize to plain international digits (no "+"); local Ghana numbers become 233XXXXXXXXX. */
    public static function normalize(string $phone): string
    {
        // A field holding several numbers ("020 511 7799 ::: +233 24 481 2971", "0244.../0277...")
        // means the first one, not all their digits run together.
        $parts = preg_split('/[\/,;|&]|:+|\bor\b/i', $phone) ?: [$phone];
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                if (strlen(preg_replace('/\D/', '', $part)) >= 9) {
                    $phone = $part;
                    break;
                }
            }
        }
        $digits = preg_replace('/\D/', '', $phone);

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = '233' . substr($digits, 1);
        }

        return $digits;
    }
}
