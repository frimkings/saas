<?php

namespace App\Support;

/**
 * Every CSV export writes its rows through here, so a value someone typed (a patient name from the public
 * booking page, a note, a supplier) cannot run as a spreadsheet formula when staff open the file in Excel or
 * Sheets (security review 2026-12-06). Numbers and phone numbers such as -50 or +233 24 000 0000 stay as
 * they are; anything else starting with = + - @ or a tab/return gets a leading apostrophe.
 */
final class Csv
{
    /** @param resource $handle */
    public static function put($handle, array $row): int|false
    {
        return fputcsv($handle, array_map([self::class, 'cell'], $row), escape: '\\');
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }
        if (! preg_match('/^[=+\-@\t\r]/', $value)) {
            return $value;
        }
        // A plain number or phone number cannot carry a formula.
        if (preg_match('/^[+\-]?[0-9][0-9\s().,\/-]*$/', $value)) {
            return $value;
        }
        // ="001" is how exports keep leading zeros (employee IDs): a fixed text, nothing to run.
        if (preg_match('/^="[0-9A-Za-z .\/-]*"$/', $value)) {
            return $value;
        }

        return "'".$value;
    }
}
