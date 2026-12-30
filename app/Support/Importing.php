<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/** State and value helpers shared by the spreadsheet importers. */
class Importing
{
    private static bool $active = false;

    /** True while an import (or its trial run) is saving: FBR reporting and alerts stay quiet. */
    public static function active(): bool
    {
        return self::$active;
    }

    public static function during(callable $callback): mixed
    {
        $was = self::$active;
        self::$active = true;
        try {
            return $callback();
        } finally {
            self::$active = $was;
        }
    }

    /** Excel serial numbers and the usual Pakistani spellings: 2026-12-31, 31-12-2026, 31/12/2026, 31.12.2026, 31-Dec-2026, 31 Dec 2026. */
    public static function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
        }
        $value = trim((string) $value);
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y', 'd-M-Y', 'd M Y', 'd-M-y', 'Y/m/d', 'Y-m-d H:i:s'] as $format) {
            try {
                $d = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (\Throwable) {
                continue;
            }
            // Rejects rolled-over dates such as 31-02-2026.
            if ($d && $d->format($format) === $value) {
                return $d->startOfDay();
            }
        }

        return null;
    }

    /** yes / no / true / 1 / ہاں … → bool; blank → $default. */
    public static function yes(mixed $value, bool $default = false): bool
    {
        if ($value === null || trim((string) $value) === '') {
            return $default;
        }

        return in_array(mb_strtolower(trim((string) $value)), ['yes', 'y', 'true', '1', 'on', 'haan', 'han', 'ہاں', 'جی'], true);
    }

    public static function isYesNo(mixed $value): bool
    {
        return $value === null || trim((string) $value) === ''
            || in_array(mb_strtolower(trim((string) $value)), ['yes', 'y', 'true', '1', 'on', 'no', 'n', 'false', '0', 'off', 'haan', 'han', 'nahi', 'ہاں', 'جی', 'نہیں'], true);
    }

    /** Text cell: numbers Excel stored as 1.0 come back as "1"; codes keep leading zeros only if typed as text. */
    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    public static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = is_string($value) ? str_replace([',', ' ', 'Rs.', 'Rs', 'PKR'], '', $value) : $value;

        return is_numeric($v) ? (float) $v : null;
    }

    /** Turns a heading such as "Unit* (pcs, kg …)" into the key the importers use ("unit"). */
    public static function key(string $heading): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(preg_replace('/\*|\(.*?\)/', '', $heading))), '_');
    }
}
