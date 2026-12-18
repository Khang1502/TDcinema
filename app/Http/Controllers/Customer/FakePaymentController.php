<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Showtime;
use App\Models\Order;
use App\Payments\OnlineCheckoutRequest;
use App\Services\BookingService;
use App\Services\BookingHoldService;
use App\Services\OnlineOrderFinalizer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\View\View as ViewContract;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class FakePaymentController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly BookingHoldService $bookingHoldService,
        private readonly OnlineOrderFinalizer $finalizer
    ) {
    }

    /**
     * Nhận redirect từ cổng thanh toán (fake hoặc demo) và hiển thị trang xác nhận.
     */
    public function return(Request $request): ViewContract
    {
        abort_unless($request->hasValidSignature() && $request->query('resultCode') === '0', 403);

        $signature = (string) $request->query('signature', '');
        if (session('booking.pending_payment.mode') !== 'demo') {
            $receipt = session('booking.last_receipt');
            abort_unless(is_array($receipt)
                && hash_equals((string) ($receipt['signature'] ?? ''), $signature)
                && (int) ($receipt['user_id'] ?? 0) === (int) Auth::id(), 403);
            $order = Order::whereKey($receipt['order_id'])->where('user_id', Auth::id())->firstOrFail();
            $showtime = Showtime::with(['movie', 'room.cinema'])->findOrFail($receipt['showtime_id']);
            $receiptCode = $order->publicReceiptCode();
            $qrSvg = $receiptCode ? QrCode::format('svg')->encoding('UTF-8')->size(200)->margin(1)->generate($receiptCode) : null;

            return view('frontend.booking.confirm', [
                'success' => true, 'message' => 'Thanh toán mô phỏng thành công.', 'demoPayment' => true,
                'showtime' => $showtime, 'selectedSeats' => collect($receipt['seats']),
                'ticketTotal' => $receipt['ticket_total'], 'comboTotal' => $receipt['combo_total'],
                'grandTotal' => $order->total_amount, 'promoDiscount' => $receipt['promo_discount'],
                'appliedPromoCode' => $receipt['promo_code'], 'pointsEarned' => $receipt['points_earned'],
                'pointsRedeemed' => $receipt['points_redeemed'] ?? 0,
                'redemptionDiscount' => $receipt['redemption_discount'] ?? 0,
                'bookingCode' => $receiptCode, 'foodPickupCode' => $order->foodOrders()->exists() ? $receiptCode : null,
                'orderId' => $order->id,
                'qrUrl' => $qrSvg ? 'data:image/svg+xml;base64,'.base64_encode($qrSvg) : null,
            ]);
        }

        abort_unless(\App\Models\PaymentMethod::demoAvailable(), 503,
            'Thanh toán mô phỏng đang tắt. Chưa phát hành vé.');

        $pending = session('booking.pending_payment', []);
        abort_unless(hash_equals((string) ($pending['return_signature'] ?? ''), $signature), 403);
        if (! empty($pending['idempotency_key'])) {
            $existing = Order::where('idempotency_key', $pending['idempotency_key'])
                ->where('user_id', Auth::id())->first();
            if ($existing) return $this->existingOrderView($existing, $signature);
        }

        $resultCode = (string) $request->query('resultCode', '');
        $message    = urldecode($request->query('message', 'Thanh toán thất bại.'));

        // extraData: showtime_id=...&seats=A1,A2&combo_total=...
        $extra = [];
        parse_str($request->query('extraData', ''), $extra);

        $showtime = null;
        $selectedSeats = collect();
        $ticketTotal = 0;
        $comboTotal = 0.0;

        if (!empty($extra['showtime_id'])) {
            $showtime = Showtime::with(['movie', 'room.cinema'])->find($extra['showtime_id']);
        }

        $selectedSeats = $this->bookingService->parseSeatCodes($extra['seats'] ?? '');
        $sessionSeats = $this->bookingService->parseSeatCodes(session('booking.seats', ''));
        $activeHold = $showtime ? $this->bookingHoldService->active($showtime->id) : null;
        $hasValidSession = $activeHold !== null
            && (int) ($pending['showtime_id'] ?? 0) === $showtime?->id
            && $sessionSeats->isNotEmpty()
            && $selectedSeats->isNotEmpty()
            && $this->bookingService->areSameSeatCodes($sessionSeats, $selectedSeats);

        if ($hasValidSession) {
            $selectedSeats = $sessionSeats;
            $comboTotal = (float) ($pending['combo_total'] ?? session('booking.combo_total', $comboTotal));
        }
        $comboItems = $hasValidSession ? ($pending['combo_items'] ?? session('booking.combo_items', [])) : [];

        if ($showtime) {
            $ticketTotal = $this->bookingService->calculateTicketTotal($showtime, $selectedSeats);
        }

        $grandTotal = $ticketTotal + $comboTotal;
        $promoDiscount = 0;
        $appliedPromoCode = '';
        $pointsEarned = 0;
        $foodPickupCode = null;

        $success = $resultCode === '0';
        if ($success && (!$hasValidSession || !Auth::check())) {
            $success = false;
            $message = 'Phiên đặt vé đã hết hoặc chưa đăng nhập.';
        }

        $bookingCode = null;

        // Nếu thành công và có showtime + ghế => ghi xuống DB (demo)
        if ($success && $showtime && $selectedSeats->isNotEmpty() && Auth::check()) {
            try {
                if (! isset($pending['quoted_amount']) || empty($pending['idempotency_key'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payment' => 'Phiên thanh toán không còn hợp lệ.',
                    ]);
                }
                $order = $this->finalizer->finalize(new OnlineCheckoutRequest(
                    (int) Auth::id(), $showtime->id, $selectedSeats->all(),
                    $comboItems, ($pending['promo_code'] ?? '') ?: null,
                    (int) $pending['quoted_amount'], (string) $pending['idempotency_key'],
                    (string) $pending['method'], (string) ($activeHold['token'] ?? ''),
                    (int) ($activeHold['expires_at'] ?? 0),
                    (int) ($pending['redeem_points'] ?? 0)
                ));
                session()->forget('promotion.preferred_code');
                return $this->existingOrderView($order, $signature);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $success = false;
                $message = $exception->getMessage();
                $promoDiscount = 0;
                $grandTotal = $ticketTotal + $comboTotal;
                $appliedPromoCode = '';
                $pointsEarned = 0;
                $bookingCode = null;
            } catch (QueryException $exception) {
                $isSeatClaimConflict = str_contains($exception->getMessage(), 'tickets_active_showtime_seat_unique')
                    || str_contains($exception->getMessage(), 'tickets.showtime_id, tickets.seat_id, tickets.active_claim');
                if (! $isSeatClaimConflict) throw $exception;
                $success = false;
                $message = 'Ghế vừa được khách khác mua. Vui lòng chọn lại ghế.';
                $promoDiscount = 0;
                $grandTotal = $ticketTotal + $comboTotal;
                $appliedPromoCode = '';
                $pointsEarned = 0;
                $bookingCode = null;
            }
        }

        return view('frontend.booking.confirm', [
            'success'       => $success,
            'message'       => $message,
            'demoPayment'   => ($pending['mode'] ?? '') === 'demo',
            'showtime'      => $showtime,
            'selectedSeats' => $selectedSeats,
            'ticketTotal'   => $ticketTotal,
            'comboTotal'    => $comboTotal,
            'grandTotal'    => $grandTotal,
            'promoDiscount' => $promoDiscount,
            'appliedPromoCode' => $appliedPromoCode,
            'pointsEarned'  => $pointsEarned,
            'pointsRedeemed' => 0,
            'redemptionDiscount' => 0,
            'bookingCode'   => $bookingCode,
            'foodPickupCode'=> $foodPickupCode,
            'qrUrl'         => null,
        ]);
    }

    private function existingOrderView(Order $order, string $signature): ViewContract
    {
        $order->load(['tickets.seat', 'tickets.showtime.movie', 'tickets.showtime.room.cinema',
            'foodOrders', 'invoices.promotion']);
        $showtime = $order->tickets->first()?->showtime;
        abort_unless($showtime, 403);

        $selectedSeats = $order->tickets->map(fn ($ticket) => $ticket->seat?->seat_row.$ticket->seat?->seat_number);
        $ticketTotal = (float) $order->tickets->sum('price');
        $comboTotal = (float) $order->foodOrders->sum('total_price');
        $invoice = $order->invoices->first();
        $pointsRedeemed = (int) ($invoice?->points_redeemed ?? 0);
        $redemptionDiscount = (float) ($invoice?->redemption_discount_amount ?? 0);
        $promoDiscount = max(0, $ticketTotal + $comboTotal - (float) $order->total_amount - $redemptionDiscount);
        $appliedPromoCode = $invoice?->promotion?->code
            ?? ((float) ($invoice?->membership_discount ?? 0) > 0 ? $invoice?->membership_level_name : '');
        $pointsEarned = (int) ($invoice?->points_earned ?? 0);
        $receiptCode = $order->publicReceiptCode();
        $qrSvg = $receiptCode ? QrCode::format('svg')->encoding('UTF-8')->size(200)->margin(1)->generate($receiptCode) : null;

        $this->bookingHoldService->release();
        session()->put('booking.last_receipt', [
            'signature' => $signature, 'order_id' => $order->id, 'user_id' => Auth::id(),
            'showtime_id' => $showtime->id, 'seats' => $selectedSeats->all(),
            'ticket_total' => $ticketTotal, 'combo_total' => $comboTotal,
            'promo_discount' => $promoDiscount, 'promo_code' => $appliedPromoCode,
            'points_earned' => $pointsEarned,
            'points_redeemed' => $pointsRedeemed, 'redemption_discount' => $redemptionDiscount,
        ]);

        return view('frontend.booking.confirm', [
            'success' => true, 'message' => 'Thanh toán mô phỏng thành công.', 'demoPayment' => true,
            'showtime' => $showtime, 'selectedSeats' => $selectedSeats,
            'ticketTotal' => $ticketTotal, 'comboTotal' => $comboTotal,
            'grandTotal' => $order->total_amount, 'promoDiscount' => $promoDiscount,
            'appliedPromoCode' => $appliedPromoCode, 'pointsEarned' => $pointsEarned,
            'pointsRedeemed' => $pointsRedeemed, 'redemptionDiscount' => $redemptionDiscount,
            'bookingCode' => $receiptCode, 'foodPickupCode' => $order->foodOrders->isNotEmpty() ? $receiptCode : null,
            'orderId' => $order->id,
            'qrUrl' => $qrSvg ? 'data:image/svg+xml;base64,'.base64_encode($qrSvg) : null,
        ]);
    }
}
