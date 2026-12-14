<?php

namespace App\Support\Messaging;

/**
 * Tidy-ups that make an SMS shorter or cheaper without changing what it says: plain characters
 * for special ones (– → -, ₵ → GHS), spacing, date endings, short month names, "&" for "and".
 * Placeholders such as [BRANCH] are left alone.
 */
final class SmsShortener
{
    private const MONTHS = ['January' => 'Jan', 'February' => 'Feb', 'March' => 'Mar', 'April' => 'Apr', 'June' => 'Jun',
        'July' => 'Jul', 'August' => 'Aug', 'September' => 'Sep', 'October' => 'Oct', 'November' => 'Nov', 'December' => 'Dec'];

    private const PHRASES = ['from now to' => 'till', 'from now till' => 'till', 'from now until' => 'till', 'until' => 'till',
        'thank you' => 'thanks', 'and' => '&'];

    public static function shorten(string $text): string
    {
        // Work only on the words between placeholders.
        $pieces = preg_split('/(\[[A-Z_]+\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($pieces as $i => $piece) {
            if ($i % 2 === 0) {
                $pieces[$i] = self::tidy($piece);
            }
        }

        return self::tidySpacing(implode('', $pieces));
    }

    /** One space between words, none before punctuation, no blank lines; used after removing a placeholder too. */
    public static function tidySpacing(string $text): string
    {
        $text = preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = preg_replace('/[ \t]+([,.!?;:])/', '$1', $text);
        $text = preg_replace('/([,.!?;:])(?:\s*\1)+/', '$1', $text);
        $text = preg_replace('/ *\n[ \t\n]*/', "\n", $text);

        return trim($text, " \t\n,");
    }

    private static function tidy(string $piece): string
    {
        // Special characters make every SMS part hold 70 characters instead of 160.
        $piece = strtr($piece, SmsSegments::SWAPS);

        // 31st → 31, 14TH → 14
        $piece = preg_replace('/\b(\d{1,2})(st|nd|rd|th)\b/i', '$1', $piece);

        foreach (self::MONTHS as $long => $short) {
            $piece = preg_replace_callback('/\b' . $long . '\b/i', fn ($m) => self::sameCase($m[0], $short), $piece);
        }
        foreach (self::PHRASES as $long => $short) {
            $piece = preg_replace_callback('/\b' . str_replace(' ', '\s+', $long) . '\b/i', fn ($m) => self::sameCase($m[0], $short), $piece);
        }

        // No space before a comma or full stop; one space after sentence ends ("2027.Call" → "2027. Call").
        $piece = preg_replace('/\s+([,.!?;:])/', '$1', $piece);

        return preg_replace('/([.!?])([A-Z])/', '$1 $2', $piece);
    }

    /** "JANUARY" → "JAN", "January" → "Jan", "january" → "jan". */
    private static function sameCase(string $original, string $replacement): string
    {
        if ($original === mb_strtoupper($original) && preg_match('/[A-Z]/', $original)) {
            return mb_strtoupper($replacement);
        }

        return ctype_upper($original[0]) ? ucfirst($replacement) : lcfirst($replacement);
    }
}
