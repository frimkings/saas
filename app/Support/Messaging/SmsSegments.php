<?php

namespace App\Support\Messaging;

class SmsSegments
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    private const GSM_EXTENDED = "^{}\[~]|€\f";

    /** Plain-text stand-ins for the special characters people type most, so a message stays in the cheaper alphabet. */
    public const SWAPS = ['₵' => 'GHS', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...'];

    /** Billable SMS parts: GSM-7 is 160 single / 153 per part, UCS-2 is 70 / 67. */
    public static function count(string $message): int
    {
        return self::analyse($message)['parts'];
    }

    /**
     * How a message is billed: parts, the alphabet it needs, how far it runs past the
     * previous part boundary, and the characters that force the smaller special alphabet.
     *
     * @return array{parts: int, length: int, unicode: bool, single: int, perPart: int, over: int, special: list<string>}
     */
    public static function analyse(string $message): array
    {
        $m = self::measure($message);
        $length = $m['unicode'] ? $m['chars'] : $m['units'];
        $parts = self::parts($length, $m['unicode']);
        [$single, $perPart] = $m['unicode'] ? [70, 67] : [160, 153];
        // Characters past the boundary of one part fewer (0 when it already fits one part).
        $over = $parts === 1 ? 0 : $length - ($parts === 2 ? $single : $perPart * ($parts - 1));

        return ['parts' => $parts, 'length' => $length, 'unicode' => $m['unicode'], 'single' => $single,
            'perPart' => $perPart, 'over' => $over, 'special' => $m['special']];
    }

    /**
     * The raw sizes of a piece of text: GSM units (extended characters count 2), characters, and
     * whether it needs the special alphabet. Pieces add up, so a shared message is measured once.
     *
     * @return array{units: int, chars: int, unicode: bool, special: list<string>}
     */
    public static function measure(string $text): array
    {
        static $basic = null, $extended = null;
        $basic ??= array_flip(mb_str_split(self::GSM_BASIC));
        $extended ??= array_flip(mb_str_split(self::GSM_EXTENDED));

        $units = 0; $chars = 0; $special = [];
        foreach ($text === '' ? [] : mb_str_split($text) as $char) {
            $chars++;
            if (isset($basic[$char])) {
                $units++;
            } elseif (isset($extended[$char])) {
                $units += 2;
            } else {
                $special[$char] = true;
            }
        }

        return ['units' => $units, 'chars' => $chars, 'unicode' => $special !== [], 'special' => array_map('strval', array_keys($special))];
    }

    /**
     * The message split where its last SMS part begins: [what fits in one part fewer, what spills over].
     * A message that fits one SMS has nothing spilling.
     *
     * @return array{0: string, 1: string}
     */
    public static function spill(string $message): array
    {
        $a = self::analyse($message);
        if ($a['parts'] === 1) {
            return [$message, ''];
        }

        $limit = $a['parts'] === 2 ? $a['single'] : $a['perPart'] * ($a['parts'] - 1);
        $extended = array_flip(mb_str_split(self::GSM_EXTENDED));
        $used = 0;
        $chars = mb_str_split($message);
        foreach ($chars as $i => $char) {
            $used += ! $a['unicode'] && isset($extended[$char]) ? 2 : 1;
            if ($used > $limit) {
                return [implode('', array_slice($chars, 0, $i)), implode('', array_slice($chars, $i))];
            }
        }

        return [$message, ''];
    }

    /** Billable parts for a length: GSM units, or characters when the special alphabet is needed. */
    public static function parts(int $length, bool $unicode): int
    {
        [$single, $perPart] = $unicode ? [70, 67] : [160, 153];

        return $length <= $single ? 1 : (int) ceil($length / $perPart);
    }
}
