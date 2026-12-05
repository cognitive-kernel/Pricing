<?php
declare(strict_types=1);

namespace App\\Support;

final class NumberFormatter
{
    public static function money(mixed $value, int $maxDecimals = 2): string
    {
        $number = (float) ($value ?? 0);
        if (!is_finite($number)) {
            return '0';
        }

        $formatted = number_format($number, max(0, min(8, $maxDecimals)), '.', ',');
        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        return $formatted === '-0' ? '0' : $formatted;
    }
}
