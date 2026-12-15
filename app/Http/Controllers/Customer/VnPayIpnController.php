<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Payments\VnPayGateway;
use App\Services\PaymentNotificationService;
use App\Services\VerifiedPaymentFinalizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class VnPayIpnController extends Controller
{
    public function __construct(
        private readonly PaymentNotificationService $notifications,
        private readonly VerifiedPaymentFinalizationService $finalization
    ) {}

    /** VNPay calls this server-to-server; a browser return never finalizes an order. */
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $gateway = new VnPayGateway(
                (string) config('payments.vnpay.merchant_code'),
                (string) config('payments.vnpay.hash_secret'),
                (string) config('payments.vnpay.payment_url')
            );
        } catch (InvalidArgumentException) {
            return response()->json(['RspCode' => '99', 'Message' => 'Merchant configuration unavailable'], 503);
        }

        try {
            $notification = $gateway->verifyNotification($request->query());
        } catch (InvalidArgumentException) {
            return $this->reply('97', 'Invalid signature or notification');
        }

        $attempt = PaymentAttempt::where('reference', $notification->reference)->first();
        if (! $attempt) {
            return $this->reply('01', 'Order not found');
        }
        if ($attempt->amount_vnd !== $notification->amountVnd
            || $attempt->currency !== $notification->currency) {
            return $this->reply('04', 'Invalid amount or currency');
        }
        try {
            $recorded = $this->notifications->recordWithOutcome($notification);
            $attempt = $recorded['attempt'];
            if ($attempt->status === 'verified') {
                $this->finalization->finalize($attempt->id);
            }
        } catch (ValidationException $exception) {
            report($exception);

            return $this->reply('99', 'Notification conflict');
        } catch (Throwable $exception) {
            report($exception);

            return $this->reply('99', 'Processing failed');
        }

        return $recorded['already_recorded'] ? $this->reply('02', 'Order already confirmed')
            : $this->reply('00', 'Confirm success');
    }

    private function reply(string $code, string $message): JsonResponse
    {
        return response()->json(['RspCode' => $code, 'Message' => $message]);
    }
}
