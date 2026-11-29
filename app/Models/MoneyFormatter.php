<?php

namespace App\Models;

use Brick\Math\BigDecimal;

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

        $formatted = QuantityFormatter::format((string) BigDecimal::of($value));
        if (! str_contains($formatted, '.')) {
            return $formatted;
        }
        [$integer, $fraction] = explode('.', $formatted, 2);

        return $integer.'.'.str_pad($fraction, 2, '0');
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
