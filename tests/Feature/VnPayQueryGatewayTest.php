<?php

namespace Tests\Feature;

use App\Payments\VnPayQueryGateway;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class VnPayQueryGatewayTest extends TestCase
{
    private const SECRET = 'qa-only-querydr-secret';

    private const URL = 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction';

    private const RESPONSE_FIELDS = [
        'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message',
        'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount', 'vnp_BankCode',
        'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType',
        'vnp_TransactionStatus', 'vnp_OrderInfo', 'vnp_PromotionCode',
        'vnp_PromotionAmount',
    ];

    private function gateway(): VnPayQueryGateway
    {
        return new VnPayQueryGateway('TESTCODE', self::SECRET, self::URL);
    }

    private function signedResponse(array $changes = []): array
    {
        $fields = array_replace([
            'vnp_ResponseId' => 'RESP123', 'vnp_Command' => 'querydr',
            'vnp_ResponseCode' => '00', 'vnp_Message' => 'Success',
            'vnp_TmnCode' => 'TESTCODE', 'vnp_TxnRef' => 'TDQUERY1',
            'vnp_Amount' => '12000000', 'vnp_BankCode' => 'NCB',
            'vnp_PayDate' => '20261206100500', 'vnp_TransactionNo' => '123456789',
            'vnp_TransactionType' => '01', 'vnp_TransactionStatus' => '00',
            'vnp_OrderInfo' => 'Thanh toan ve',
        ], $changes);
        $data = implode('|', array_map(fn ($key) => (string) ($fields[$key] ?? ''), self::RESPONSE_FIELDS));
        $fields['vnp_SecureHash'] = hash_hmac('sha512', $data, self::SECRET);

        return $fields;
    }

    private function query(): \App\Payments\VerifiedGatewayQuery
    {
        return $this->gateway()->query('TDQUERY1', 120000,
            new DateTimeImmutable('2026-12-06 10:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')),
            new DateTimeImmutable('2026-12-06 10:06:00', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '127.0.0.1');
    }

    public function test_request_is_signed_and_successful_response_is_verified(): void
    {
        Http::fake([self::URL => Http::response($this->signedResponse(), 200)]);
        $result = $this->query();

        $this->assertSame('TDQUERY1', $result->reference);
        $this->assertSame('success', $result->paymentStatus);
        $this->assertSame('123456789', $result->providerTransactionId);
        $this->assertSame(120000, $result->amountVnd);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $data = implode('|', array_map(fn ($key) => (string) $body[$key], [
                'vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode',
                'vnp_TxnRef', 'vnp_TransactionDate', 'vnp_CreateDate',
                'vnp_IpAddr', 'vnp_OrderInfo',
            ]));

            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $body['vnp_TransactionDate'] === '20261206100000'
                && $body['vnp_CreateDate'] === '20261206100600'
                && $body['vnp_Command'] === 'querydr'
                && $body['vnp_SecureHash'] === hash_hmac('sha512', $data, self::SECRET);
        });
    }

    public function test_signed_pending_or_query_not_found_does_not_report_payment_success(): void
    {
        Http::fakeSequence()
            ->push($this->signedResponse(['vnp_TransactionStatus' => '01']), 200)
            ->push($this->signedResponse([
                'vnp_ResponseCode' => '91', 'vnp_TransactionStatus' => '',
                'vnp_TransactionNo' => '', 'vnp_Amount' => '',
            ]), 200);
        $this->assertSame('pending', $this->query()->paymentStatus);
        $this->assertSame('unknown', $this->query()->paymentStatus);
    }

    public function test_tampered_or_mismatched_signed_response_is_rejected(): void
    {
        $tampered = $this->signedResponse();
        $tampered['vnp_Amount'] = '13000000';
        $payloads = [$tampered, $this->signedResponse(['vnp_TmnCode' => 'WRONGCOD']),
            $this->signedResponse(['vnp_TxnRef' => 'OTHERREF']),
            $this->signedResponse(['vnp_Amount' => '13000000']),
            $this->signedResponse(['vnp_TransactionType' => '02'])];
        $responses = Http::fakeSequence();
        foreach ($payloads as $payload) {
            $responses->push($payload, 200);
        }
        foreach ($payloads as $_) {
            try {
                $this->query();
                $this->fail('QueryDr response was accepted despite a mismatch.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_missing_credentials_or_http_endpoint_fail_closed(): void
    {
        foreach ([['', self::URL], [self::SECRET, 'http://sandbox.vnpayment.vn/query']] as [$secret, $url]) {
            try {
                new VnPayQueryGateway('TESTCODE', $secret, $url);
                $this->fail('Invalid QueryDr configuration was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertNothingSent();
    }

    public function test_http_error_or_redirect_never_becomes_a_payment_result(): void
    {
        Http::fakeSequence()->push('gateway unavailable', 503)
            ->push('', 302, ['Location' => 'https://example.com/other']);
        foreach ([1, 2] as $_) {
            try {
                $this->query();
                $this->fail('A transport failure was accepted as a payment result.');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertSentCount(2);
    }
}
