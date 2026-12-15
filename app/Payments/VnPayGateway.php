<?php

namespace App\Payments;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class VnPayGateway implements PaymentGateway
{
    public function __construct(
        private readonly string $merchantCode,
        private readonly string $hashSecret,
        private readonly string $paymentUrl
    ) {
        if (! preg_match('/\A[A-Za-z0-9]{8}\z/', $merchantCode)
            || trim($hashSecret) === ''
            || ! $this->isHttpsUrl($paymentUrl)) {
            throw new InvalidArgumentException('VNPay merchant configuration is incomplete or invalid.');
        }
    }

    public function checkoutUrl(
        string $reference,
        int $amountVnd,
        string $returnUrl,
        string $customerIp,
        string $description,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt
    ): string {
        if (! preg_match('/\A[A-Za-z0-9]{1,100}\z/', $reference)
            || $amountVnd < 1 || $amountVnd > 9999999999
            || ! $this->isHttpsUrl($returnUrl)
            || ! filter_var($customerIp, FILTER_VALIDATE_IP)
            || trim($description) === '' || strlen($description) > 255
            || $expiresAt <= $createdAt
            || $expiresAt > $createdAt->modify('+15 minutes')) {
            throw new InvalidArgumentException('VNPay checkout request is invalid.');
        }

        $created = $createdAt->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'));
        $fields = [
            'vnp_Version' => '2.1.0', 'vnp_Command' => 'pay',
            'vnp_TmnCode' => $this->merchantCode,
            'vnp_Amount' => (string) ($amountVnd * 100), 'vnp_CurrCode' => 'VND',
            'vnp_TxnRef' => $reference, 'vnp_OrderInfo' => trim($description),
            'vnp_OrderType' => 'other', 'vnp_Locale' => 'vn',
            'vnp_ReturnUrl' => $returnUrl, 'vnp_IpAddr' => $customerIp,
            'vnp_CreateDate' => $created->format('YmdHis'),
            'vnp_ExpireDate' => $expiresAt->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('YmdHis'),
        ];
        $query = $this->canonicalQuery($fields);

        return $this->paymentUrl.'?'.$query.'&vnp_SecureHash='
            .hash_hmac('sha512', $query, $this->hashSecret);
    }

    public function verifyNotification(array $payload): VerifiedGatewayNotification
    {
        $signature = $payload['vnp_SecureHash'] ?? null;
        if (! is_string($signature) || ! preg_match('/\A[a-f0-9]{128}\z/i', $signature)) {
            throw new InvalidArgumentException('VNPay signature is missing or malformed.');
        }
        $fields = [];
        foreach ($payload as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'vnp_')
                || in_array($key, ['vnp_SecureHash', 'vnp_SecureHashType'], true)) {
                continue;
            }
            if (! is_string($value) && ! is_int($value)) {
                throw new InvalidArgumentException('VNPay notification contains an invalid field.');
            }
            $fields[$key] = (string) $value;
        }
        $expected = hash_hmac('sha512', $this->canonicalQuery($fields), $this->hashSecret);
        if (! hash_equals($expected, strtolower($signature))) {
            throw new InvalidArgumentException('VNPay signature does not match.');
        }

        $amount = $fields['vnp_Amount'] ?? '';
        $reference = $fields['vnp_TxnRef'] ?? '';
        $response = $fields['vnp_ResponseCode'] ?? '';
        $status = $fields['vnp_TransactionStatus'] ?? '';
        $transactionId = $fields['vnp_TransactionNo'] ?? null;
        $successful = $response === '00' && $status === '00';
        if (($fields['vnp_TmnCode'] ?? null) !== $this->merchantCode
            || ($fields['vnp_CurrCode'] ?? null) !== 'VND'
            || ! preg_match('/\A[A-Za-z0-9]{1,100}\z/', $reference)
            || ! preg_match('/\A[0-9]{1,12}\z/', $amount)
            || ((int) $amount) < 100 || ((int) $amount) % 100 !== 0
            || ! preg_match('/\A[0-9]{2}\z/', $response)
            || ! preg_match('/\A[0-9]{2}\z/', $status)
            || ($successful && (! is_string($transactionId)
                || ! preg_match('/\A[0-9]{1,15}\z/', $transactionId)))
            || ($transactionId !== null && ! preg_match('/\A[0-9]{1,15}\z/', $transactionId))) {
            throw new InvalidArgumentException('VNPay notification fields are invalid.');
        }

        return new VerifiedGatewayNotification($reference, $transactionId,
            intdiv((int) $amount, 100), 'VND', $successful, $response, $status);
    }

    private function canonicalQuery(array $fields): string
    {
        ksort($fields, SORT_STRING);

        return http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
    }

    private function isHttpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }
}
