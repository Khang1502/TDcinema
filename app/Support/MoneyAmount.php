<?php

namespace App\Support;

use InvalidArgumentException;

final class MoneyAmount
{
    public static function toCents(string $amount): int
    {
        if (! preg_match('/\A(-?)(\d+)(?:\.(\d{1,2}))?\z/', trim($amount), $parts)) {
            throw new InvalidArgumentException('Invalid decimal money amount.');
        }

        $whole = (int) $parts[2];
        if ($whole > intdiv(PHP_INT_MAX - 99, 100)) {
            throw new InvalidArgumentException('Money amount exceeds integer range.');
        }

        $cents = $whole * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$cents : $cents;
    }

    public static function fromCents(int $cents): string
    {
        $whole = intdiv($cents, 100);
        $fraction = abs($cents % 100);

        return ($cents < 0 ? '-' : '').abs($whole).'.'.str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }

    public static function formatVndCents(int $cents): string
    {
        $negative = $cents < 0;
        $whole = number_format(abs(intdiv($cents, 100)), 0, ',', '.');
        $fraction = abs($cents % 100);

        return ($negative ? '-' : '').$whole
            .($fraction ? ','.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0') : '').' đ';
    }
}
