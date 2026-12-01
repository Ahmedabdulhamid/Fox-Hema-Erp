<?php

namespace App\Models;

class MoneyFormatter
{
    /** Presentation only; never pass formatted values to calculations or inputs. */
    public static function format(?string $value, string $currency = 'EGP'): string
    {
        return $value === null || $value === '' ? "\u{2014}" : $currency.' '.self::amount($value);
    }

    public static function amount(?string $value): string
    {
        if ($value === null || $value === '') {
            return "\u{2014}";
        }

        return QuantityFormatter::format($value);
    }

    /** Unit prices and valuation costs retain financially significant sub-cent precision. */
    public static function precise(?string $value, string $currency = 'EGP'): string
    {
        if ($value === null || $value === '') {
            return "\u{2014}";
        }

        return $currency.' '.self::amount($value);
    }
}
