<?php

namespace Tests\Unit;

use App\Payments\VnPayGateway;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class VnPayGatewayTest extends TestCase
{
    private const SECRET = 'qa-only-vnpay-hmac-secret-not-a-merchant-key';

    private function gateway(): VnPayGateway
    {
        return new VnPayGateway('TESTCODE', self::SECRET,
            'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html');
    }

    private function signedNotification(array $changes = []): array
    {
        $fields = array_replace([
            'vnp_TmnCode' => 'TESTCODE', 'vnp_Amount' => '10000000',
            'vnp_CurrCode' => 'VND', 'vnp_TxnRef' => 'TDQA123',
            'vnp_TransactionNo' => '123456789', 'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'Thanh toan ve',
        ], $changes);
        ksort($fields);
        $fields['vnp_SecureHash'] = hash_hmac('sha512', http_build_query($fields, '', '&', PHP_QUERY_RFC1738), self::SECRET);

        return $fields;
    }

    public function test_checkout_url_uses_integer_vnd_and_canonical_hmac_sha512(): void
    {
        $url = $this->gateway()->checkoutUrl('TDQA123', 100000,
            'https://cinema.example/payment/return', '127.0.0.1', 'Thanh toan ve',
            new DateTimeImmutable('2026-12-06 10:00:00', new \DateTimeZone('Asia/Ho_Chi_Minh')),
            new DateTimeImmutable('2026-12-06 10:08:00', new \DateTimeZone('Asia/Ho_Chi_Minh')));
        $this->assertSame('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
            strtok($url, '?'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $fields);
        $hash = $fields['vnp_SecureHash'];
        unset($fields['vnp_SecureHash']);
        $this->assertSame('10000000', $fields['vnp_Amount']);
        $this->assertSame('VND', $fields['vnp_CurrCode']);
        $this->assertSame('20261206100000', $fields['vnp_CreateDate']);
        $this->assertSame('20261206100800', $fields['vnp_ExpireDate']);
        ksort($fields);
        $this->assertSame(hash_hmac('sha512', http_build_query($fields, '', '&', PHP_QUERY_RFC1738), self::SECRET), $hash);
    }

    public function test_signed_success_and_failure_notifications_do_not_issue_payment_themselves(): void
    {
        $success = $this->gateway()->verifyNotification($this->signedNotification());
        $this->assertSame('TDQA123', $success->reference);
        $this->assertSame('123456789', $success->providerTransactionId);
        $this->assertSame(100000, $success->amountVnd);
        $this->assertSame('VND', $success->currency);
        $this->assertTrue($success->successful);

        $failed = $this->gateway()->verifyNotification($this->signedNotification([
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02',
        ]));
        $this->assertFalse($failed->successful);
    }

    public function test_tampered_amount_is_rejected_before_any_business_processing(): void
    {
        $payload = $this->signedNotification();
        $payload['vnp_Amount'] = '20000000';
        $this->expectException(InvalidArgumentException::class);
        $this->gateway()->verifyNotification($payload);
    }

    public function test_signed_wrong_merchant_or_currency_is_rejected(): void
    {
        foreach ([['vnp_TmnCode' => 'WRONGCOD'], ['vnp_CurrCode' => 'USD']] as $change) {
            try {
                $this->gateway()->verifyNotification($this->signedNotification($change));
                $this->fail('Signed payload with wrong merchant or currency must fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_missing_credentials_and_non_positive_amount_are_rejected(): void
    {
        foreach ([['', self::SECRET], ['TESTCODE', '']] as [$code, $secret]) {
            try {
                new VnPayGateway($code, $secret, 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html');
                $this->fail('Missing credentials must fail closed.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([0, -1] as $amount) {
            try {
                $this->gateway()->checkoutUrl('TDQA123', $amount,
                    'https://cinema.example/payment/return', '127.0.0.1', 'Thanh toan ve',
                    new DateTimeImmutable('2026-12-06 10:00:00'),
                    new DateTimeImmutable('2026-12-06 10:08:00'));
                $this->fail('Non-positive amount must fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_signed_malformed_amount_and_missing_success_transaction_id_are_rejected(): void
    {
        foreach ([['vnp_Amount' => '10001'], ['vnp_TransactionNo' => '']] as $change) {
            try {
                $this->gateway()->verifyNotification($this->signedNotification($change));
                $this->fail('Malformed signed notification must not be accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_http_return_url_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->gateway()->checkoutUrl('TDQA123', 100000,
            'http://cinema.example/payment/return', '127.0.0.1', 'Thanh toan ve',
            new DateTimeImmutable('2026-12-06 10:00:00'),
            new DateTimeImmutable('2026-12-06 10:08:00'));
    }

    public function test_expiry_outside_fifteen_minute_window_is_rejected(): void
    {
        $created = new DateTimeImmutable('2026-12-06 10:00:00');
        foreach ([$created, $created->modify('+16 minutes')] as $expires) {
            try {
                $this->gateway()->checkoutUrl('TDQA123', 100000,
                    'https://cinema.example/payment/return', '127.0.0.1', 'Thanh toan ve',
                    $created, $expires);
                $this->fail('Gateway expiry must fit within the seat hold.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
