<?php

namespace App\Models;

use InvalidArgumentException;

class QuantityFormatter
{
    /** Display only: keep the application's Latin digits in both English and Arabic. */
    public static function format(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $formatted = self::formatInput($value);
        if ($formatted === null) {
            return '—';
        }
        $sign = str_starts_with($formatted, '-') ? '-' : '';
        [$integer, $fraction] = array_pad(explode('.', ltrim($formatted, '-'), 2), 2, '');
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer);

        return $sign.$integer.($fraction === '' ? '' : '.'.$fraction);
    }

    public static function formatInput(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/D', $value = (string) $value, $parts)) {
            throw new InvalidArgumentException('Quantity input requires a plain decimal string.');
        }
        $integer = ltrim($parts[2], '0') ?: '0';
        $fraction = rtrim($parts[3] ?? '', '0');
        $sign = $parts[1] === '-' && ($integer !== '0' || $fraction !== '') ? '-' : '';

        return $sign.$integer.($fraction === '' ? '' : '.'.$fraction);
    }
}
