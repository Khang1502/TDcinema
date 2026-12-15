<?php

namespace App\Payments;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

final class VnPayQueryGateway
{
    private const REQUEST_FIELDS = [
        'vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode',
        'vnp_TxnRef', 'vnp_TransactionDate', 'vnp_CreateDate',
        'vnp_IpAddr', 'vnp_OrderInfo',
    ];

    private const RESPONSE_FIELDS = [
        'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message',
        'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount', 'vnp_BankCode',
        'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType',
        'vnp_TransactionStatus', 'vnp_OrderInfo', 'vnp_PromotionCode',
        'vnp_PromotionAmount',
    ];

    public function __construct(
        private readonly string $merchantCode,
        private readonly string $hashSecret,
        private readonly string $queryUrl
    ) {
        if (! preg_match('/\A[A-Za-z0-9]{8}\z/', $merchantCode)
            || trim($hashSecret) === ''
            || ! filter_var($queryUrl, FILTER_VALIDATE_URL)
            || strtolower((string) parse_url($queryUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new InvalidArgumentException('VNPay QueryDr configuration is incomplete or invalid.');
        }
    }

    public function query(
        string $reference,
        int $amountVnd,
        DateTimeImmutable $transactionDate,
        DateTimeImmutable $requestedAt,
        string $serverIp
    ): VerifiedGatewayQuery {
        if (! preg_match('/\A[A-Za-z0-9]{1,100}\z/', $reference)
            || $amountVnd < 1 || $amountVnd > 9999999999
            || ! filter_var($serverIp, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('VNPay QueryDr request is invalid.');
        }
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $fields = [
            'vnp_RequestId' => strtoupper(bin2hex(random_bytes(16))),
            'vnp_Version' => '2.1.0',
            'vnp_Command' => 'querydr',
            'vnp_TmnCode' => $this->merchantCode,
            'vnp_TxnRef' => $reference,
            'vnp_TransactionDate' => $transactionDate->setTimezone($timezone)->format('YmdHis'),
            'vnp_CreateDate' => $requestedAt->setTimezone($timezone)->format('YmdHis'),
            'vnp_IpAddr' => $serverIp,
            'vnp_OrderInfo' => 'Query payment '.$reference,
        ];
        $fields['vnp_SecureHash'] = hash_hmac('sha512', $this->joined($fields, self::REQUEST_FIELDS), $this->hashSecret);

        $response = Http::acceptJson()->asJson()->connectTimeout(3)->timeout(8)
            ->withoutRedirecting()->post($this->queryUrl, $fields);
        if ($response->status() !== 200 || ! is_array($response->json())) {
            throw new RuntimeException('VNPay QueryDr transport failed.');
        }

        return $this->verifyResponse($response->json(), $reference, $amountVnd);
    }

    /** @param array<string, mixed> $payload */
    private function verifyResponse(array $payload, string $reference, int $amountVnd): VerifiedGatewayQuery
    {
        $signature = $payload['vnp_SecureHash'] ?? null;
        if (! is_string($signature) || ! preg_match('/\A[a-f0-9]{128}\z/i', $signature)) {
            throw new InvalidArgumentException('VNPay QueryDr signature is missing or malformed.');
        }
        foreach (self::RESPONSE_FIELDS as $key) {
            if (isset($payload[$key]) && ! is_string($payload[$key]) && ! is_int($payload[$key])) {
                throw new InvalidArgumentException('VNPay QueryDr contains an invalid field.');
            }
        }
        $expected = hash_hmac('sha512', $this->joined($payload, self::RESPONSE_FIELDS), $this->hashSecret);
        if (! hash_equals($expected, strtolower($signature))) {
            throw new InvalidArgumentException('VNPay QueryDr signature does not match.');
        }
        $responseCode = (string) ($payload['vnp_ResponseCode'] ?? '');
        if (($payload['vnp_TmnCode'] ?? null) !== $this->merchantCode
            || ($payload['vnp_TxnRef'] ?? null) !== $reference
            || ($payload['vnp_Command'] ?? null) !== 'querydr'
            || ! preg_match('/\A[0-9]{2}\z/', $responseCode)) {
            throw new InvalidArgumentException('VNPay QueryDr response identity is invalid.');
        }
        if ($responseCode !== '00') {
            return new VerifiedGatewayQuery($reference, $responseCode, 'unknown', null, null);
        }

        $amount = (string) ($payload['vnp_Amount'] ?? '');
        $status = (string) ($payload['vnp_TransactionStatus'] ?? '');
        $transactionId = (string) ($payload['vnp_TransactionNo'] ?? '');
        if (! preg_match('/\A[0-9]{1,12}\z/', $amount)
            || (int) $amount !== $amountVnd * 100
            || ($payload['vnp_TransactionType'] ?? null) !== '01'
            || ! preg_match('/\A[0-9]{2}\z/', $status)
            || ($status === '00' && ! preg_match('/\A[0-9]{1,15}\z/', $transactionId))
            || ($transactionId !== '' && ! preg_match('/\A[0-9]{1,15}\z/', $transactionId))) {
            throw new InvalidArgumentException('VNPay QueryDr payment details are invalid.');
        }
        $paymentStatus = match ($status) {
            '00' => 'success', '01' => 'pending', '02' => 'failed',
            '07' => 'suspected_charge',
            default => 'unknown',
        };

        return new VerifiedGatewayQuery($reference, $responseCode, $paymentStatus,
            $transactionId !== '' ? $transactionId : null, intdiv((int) $amount, 100));
    }

    /** @param array<string, mixed> $fields
     * @param  list<string>  $keys
     */
    private function joined(array $fields, array $keys): string
    {
        return implode('|', array_map(fn (string $key): string => (string) ($fields[$key] ?? ''), $keys));
    }
}
