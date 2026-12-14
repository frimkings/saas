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
        $units = 0;
        $special = [];
        foreach (mb_str_split($message) as $char) {
            if (mb_strpos(self::GSM_BASIC, $char) !== false) {
                $units++;
            } elseif (mb_strpos(self::GSM_EXTENDED, $char) !== false) {
                $units += 2;
            } else {
                $special[$char] = true;
            }
        }

        $unicode = $special !== [];
        $length  = $unicode ? mb_strlen($message) : $units;
        [$single, $perPart] = $unicode ? [70, 67] : [160, 153];
        $parts = $length <= $single ? 1 : (int) ceil($length / $perPart);
        // Characters past the boundary of one part fewer (0 when it already fits one part).
        $over = $parts === 1 ? 0 : $length - ($parts === 2 ? $single : $perPart * ($parts - 1));

        return ['parts' => $parts, 'length' => $length, 'unicode' => $unicode, 'single' => $single,
            'perPart' => $perPart, 'over' => $over, 'special' => array_map('strval', array_keys($special))];
    }
}
