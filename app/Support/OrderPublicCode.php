<?php

namespace App\Support;

final class OrderPublicCode
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $characters = '';
        for ($index = 0; $index < 12; $index++) {
            $characters .= self::ALPHABET[random_int(0, 31)];
        }

        return 'TD-'.substr($characters, 0, 4).'-'.substr($characters, 4, 4).'-'.substr($characters, 8, 4);
    }

    public static function compactLookup(string $input): ?string
    {
        $compact = strtoupper(preg_replace('/[\s-]+/u', '', trim($input)));

        return preg_match('/^TD[A-Z2-9]{12}$/', $compact) ? $compact : null;
    }
}
