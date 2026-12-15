<?php

namespace App\Support;

final class VietQrBankDirectory
{
    /** @return array<int, string> BIN => bank name (PHP casts numeric keys to integers). */
    public static function all(): array
    {
        static $banks;

        if ($banks === null) {
            $rows = json_decode(file_get_contents(resource_path('data/vietqr-banks.json')), true, flags: JSON_THROW_ON_ERROR);
            $banks = [];
            foreach ($rows as $row) {
                $banks[(string) $row['bin']] = (string) $row['name'];
            }
            asort($banks, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $banks;
    }

    public static function supports(?string $bin): bool
    {
        return $bin !== null && array_key_exists($bin, self::all());
    }
}
