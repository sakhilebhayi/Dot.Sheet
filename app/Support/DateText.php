<?php

namespace App\Support;

/**
 * A date as people write it, read as the spreadsheet's date number (days since 30 December 1899, the way Excel and
 * the formula engine count). Two ways of writing are read: year first (2026-03-05) and day first with slashes
 * (5/3/2026, the South African order). Anything else, or a date that does not exist, is not a date.
 */
final class DateText
{
    public static function serial(string $value): ?int
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? (int) (gmmktime(0, 0, 0, $month, $day, $year) / 86400) + 25569 : null;
    }
}
