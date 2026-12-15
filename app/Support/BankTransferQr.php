<?php

namespace App\Support;

use App\Models\PaymentMethod;
use InvalidArgumentException;

final class BankTransferQr
{
    public static function imageUrl(PaymentMethod $method, int $amount, string $saleToken): string
    {
        if (! $method->transferReady() || $amount <= 0) {
            throw new InvalidArgumentException('Chuyển khoản chưa khả dụng hoặc số tiền không hợp lệ.');
        }

        $reference = self::reference($saleToken);
        $path = rawurlencode($method->bank_bin).'-'.rawurlencode($method->bank_account).'-compact2.svg';
        $query = http_build_query([
            'amount' => $amount,
            'addInfo' => $reference,
            'accountName' => trim($method->bank_account_name),
        ], '', '&', PHP_QUERY_RFC3986);

        return 'https://img.vietqr.io/image/'.$path.'?'.$query;
    }

    public static function reference(string $saleToken): string
    {
        return 'TDCINEMA'.strtoupper(substr(str_replace('-', '', $saleToken), 0, 12));
    }
}
