<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Models\Showtime;
use App\Models\PaymentMethod;
use App\Models\FoodItem;
use App\Models\Seat;
use App\Models\Ticket;
use App\Services\BookingService;
use App\Services\BookingHoldService;
use App\Services\PromotionService;
use App\Services\MembershipService;
use App\Services\PaymentAttemptService;
use App\Services\InventoryAvailabilityService;
use App\Payments\VnPayGateway;
use App\Support\MoneyAmount;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly BookingHoldService $bookingHoldService,
        private readonly PromotionService $promotionService,
        private readonly MembershipService $membership
    ) {
    }

    /**
     * Bước 4: Thanh toán.
     */
    public function payment(Showtime $showtime): ViewContract|RedirectResponse
    {
        abort_unless($showtime->status === 'active' && $showtime->movie?->status === 'now_showing', 404);
        $tz = 'Asia/Ho_Chi_Minh';
        $showtime->load(['movie', 'room.cinema']);

        $hold = $this->bookingHoldService->active($showtime->id);
        $selectedSeats = collect($hold['seats'] ?? []);

        // Không có ghế -> quay lại bước chọn ghế
        if ($selectedSeats->isEmpty()) {
            return redirect()->route('booking.checkout', $showtime);
        }

        $ticketPrice = (float) ($showtime->base_price ?? 0);
        $ticketTotal = $this->bookingService->calculateTicketTotal($showtime, $selectedSeats, auth()->user());
        $comboItems = session('booking.combo_items', []);
        if (request()->query->has('items')) {
            $selection = request()->validate([
                'items' => ['required', 'array', 'max:100'],
                'items.*' => ['integer', 'min:0', 'max:'.config('booking_limits.quantity_per_food_item')],
            ]);
            $quantities = collect($selection['items'])->filter(fn ($quantity) => (int) $quantity > 0);
            $comboItems = $quantities->mapWithKeys(fn ($quantity, $id) => [$id => ['quantity' => (int) $quantity]])->all();
        } elseif (request()->query('combo_total') === '0') {
            $comboItems = [];
        }
        $quantities = collect($comboItems)->map(fn ($item) => (int) ($item['quantity'] ?? 0))
            ->filter(fn ($quantity) => $quantity > 0);
        $products = FoodItem::whereIn('id', $quantities->keys())->where('status', 'available')->where('is_hidden', false)->get()->keyBy('id');
        if ($products->count() !== $quantities->count()
            || $quantities->contains(fn ($quantity) => $quantity > (int) config('booking_limits.quantity_per_food_item'))) {
            throw ValidationException::withMessages(['items' => 'Có sản phẩm không còn bán hoặc vượt số lượng. Vui lòng chọn lại combo.']);
        }
        try {
            app(InventoryAvailabilityService::class)->assertAvailable((int) $showtime->room->cinema_id, $quantities->all());
        } catch (ValidationException $exception) {
            session()->forget(['booking.combo_items', 'booking.combo_total']);
            return redirect()->route('booking.combo', $showtime)->with('error', $exception->getMessage());
        }
        $comboItems = $quantities->mapWithKeys(fn ($quantity, $id) => [$id => [
            'quantity' => $quantity, 'price' => (float) $products[$id]->price,
        ]])->all();
        $comboTotal = $quantities->reduce(fn ($sum, $quantity, $id) => $sum + (float) $products[$id]->price * $quantity, 0);
        session()->put('booking.combo_items', $comboItems);

        // Lưu state tạm vào session để dùng cho bước thanh toán
        session()->put('booking.seats', $selectedSeats->implode(','));
        session()->put('booking.combo_total', $comboTotal);

        // Bảng giá và thứ tự mã dùng cùng quy tắc với giao dịch cuối.
        $memberDiscount = $this->membership->discount(auth()->user(), $ticketTotal + $comboTotal);
        $availablePromos = Promotion::available()->eligibleFor(auth()->user())->orderBy('end_date')->get()
            ->filter(fn ($promotion) => $promotion->appliesTo($ticketTotal + $comboTotal, $showtime->room->cinema_id, $memberDiscount))
            ->sort(fn ($a, $b) => ($b->priority <=> $a->priority)
                ?: ($b->discountForOrder($ticketTotal + $comboTotal, $memberDiscount)
                    <=> $a->discountForOrder($ticketTotal + $comboTotal, $memberDiscount))
                ?: ($a->id <=> $b->id))->values();
        $selectedCode = session('booking.promo_code', session('promotion.preferred_code', ''));
        $appliedPromo = $availablePromos->first(fn ($promotion) => strcasecmp($promotion->code, $selectedCode) === 0);
        $memberLevel = $this->membership->levelFor(auth()->user()->tierScore());
        $quote = $this->promotionService->quote($appliedPromo, auth()->user(), $ticketTotal, $comboTotal, $showtime->room->cinema_id);
        $promoDiscount = $quote['total_discount'];
        if ($appliedPromo) session()->put('booking.promo_code', $appliedPromo->code);
        else session()->forget('booking.promo_code');

        $paymentMethods = PaymentMethod::availableOnline()->get()->map(fn ($method) => [
            'key'=>$method->code, 'label'=>$method->name, 'description'=>$method->description,
            'instructions'=>$method->instructions, 'badge'=>$method->badge, 'demo'=>$method->isDemo(),
            'logo'=>$method->logoUrl(),
        ]);

        return view('frontend.booking.payment', [
            'showtime'       => $showtime,
            'selectedSeats'  => $selectedSeats,
            'ticketPrice'    => $ticketPrice,
            'ticketTotal'    => $ticketTotal,
            'comboTotal'     => $comboTotal,
            'holdExpiresAt'  => $hold['expires_at'] ?? null,
            'paymentMethods' => $paymentMethods,
            'availablePromos'=> $availablePromos,
            'appliedPromo'   => $appliedPromo,
            'promoDiscount'  => $promoDiscount,
            'amountDue'      => $quote['amount_due'],
            'memberLevel'    => $memberLevel,
            'memberDiscount' => $memberDiscount,
            'membershipSettings' => $this->membership->settings(),
            'momoDemo'       => $paymentMethods->contains('key', 'momo'),
            'startTime'      => Carbon::parse($showtime->start_time)->setTimezone($tz)->format('H:i'),
            'startDate'      => Carbon::parse($showtime->start_time)->setTimezone($tz)->translatedFormat('l, d/m/Y'),
        ]);
    }

    /** Direct MoMo route uses the same internal simulation as every online method. */
    public function momoPayment(Request $request, Showtime $showtime): RedirectResponse
    {
        if (! PaymentMethod::onlineEnabled('momo')) {
            return redirect()->route('booking.payment', $showtime)
                ->with('error', 'Phương thức MoMo đang tạm dừng. Vui lòng chọn phương thức khác.');
        }

        $request->merge(['payment_method' => 'momo']);

        return $this->processPayment($request, $showtime);
    }

    /** Confirm the selected method through the internal demo flow. */
    public function processPayment(Request $request, Showtime $showtime)
    {
        abort_unless($showtime->status === 'active' && $showtime->movie?->status === 'now_showing', 404);
        $activeHold = $this->bookingHoldService->active($showtime->id);
        if (! $activeHold) {
            return redirect()->route('booking.checkout', $showtime)
                ->with('error', 'Thời gian giữ ghế đã hết. Vui lòng chọn lại ghế.');
        }

        $data = $request->validate(['payment_method' => ['required', Rule::in(PaymentMethod::onlineCodes())], 'promo_code' => ['nullable', 'string', 'max:50'], 'quoted_amount' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:10000000']],
            ['payment_method.in'=>'Phương thức đã tạm dừng hoặc không hợp lệ. Vui lòng chọn lại.']);
        $code = strtoupper(trim($data['promo_code'] ?? ''));
        $promotion = null;
        if ($code) {
            try {
                $promotion = $this->promotionService->findAvailableForUser($code, $request->user(), cinemaId: $showtime->room?->cinema_id);
                $code = $promotion->code;
            } catch (\Illuminate\Validation\ValidationException $exception) {
                return redirect()->route('booking.payment', $showtime)->with('error', $exception->getMessage());
            }
        }
        $ticketTotal = $this->bookingService->calculateTicketTotal(
            $showtime, collect($activeHold['seats'] ?? []), $request->user());
        $realVnpay = $data['payment_method'] === 'vnpay' && PaymentMethod::realVnpayAvailable();
        if ($realVnpay && ($showtime->start_time <= now()
            || $showtime->room?->status !== 'active'
            || $showtime->room?->cinema?->status !== 'active')) {
            return redirect()->route('booking.payment', $showtime)
                ->with('error', 'Suất chiếu hoặc rạp đã đóng. Vui lòng chọn lại lịch chiếu.');
        }
        $comboItems = [];
        if ($realVnpay) {
            try {
                [$comboItems, $comboTotal] = $this->realComboSnapshot();
            } catch (ValidationException $exception) {
                return redirect()->route('booking.payment', $showtime)->with('error', $exception->getMessage());
            }
        } else {
            $comboTotal = (float) session('booking.combo_total', 0);
        }
        try {
            $selectedCombos = $realVnpay ? $comboItems : session('booking.combo_items', []);
            app(InventoryAvailabilityService::class)->assertAvailable(
                (int) $showtime->room->cinema_id,
                collect($selectedCombos)->mapWithKeys(fn ($item, $id) => [(int) $id => (int) ($item['quantity'] ?? 0)])->all()
            );
        } catch (ValidationException $exception) {
            session()->forget(['booking.combo_items', 'booking.combo_total']);
            return redirect()->route('booking.combo', $showtime)->with('error', $exception->getMessage());
        }
        try {
            $quote = $this->promotionService->quote($promotion, $request->user(), $ticketTotal,
                $comboTotal, $showtime->room?->cinema_id);
            $redemption = $this->membership->redemptionQuote($request->user(),
                (int) ($data['redeem_points'] ?? 0), $quote['amount_due']);
        } catch (ValidationException $exception) {
            return redirect()->route('booking.payment', $showtime)->with('error', $exception->getMessage());
        }
        if (isset($data['quoted_amount']) && (int) $data['quoted_amount'] !== $redemption['amount_due']) {
            return redirect()->route('booking.payment', $showtime)
                ->with('error', 'Giá vé hoặc ưu đãi đã thay đổi. Vui lòng xem lại số tiền và xác nhận lại.');
        }
        if ($realVnpay) {
            if ($redemption['points'] > 0 || ! isset($data['quoted_amount']) || $quote['amount_due'] < 1) {
                return redirect()->route('booking.payment', $showtime)
                    ->with('error', 'Đơn hàng không cần thu tiền qua VNPay. Vui lòng chọn lại phương thức thanh toán.');
            }
            $seatCodes = collect($activeHold['seats'])->map(fn ($code) => strtoupper((string) $code));
            $seatIds = Seat::where('room_id', $showtime->room_id)->where('status', 1)->get()
                ->filter(fn (Seat $seat) => $seatCodes->contains($seat->seat_row.$seat->seat_number))
                ->pluck('id');
            if ($seatIds->count() !== $seatCodes->count()
                || Ticket::where('showtime_id', $showtime->id)
                    ->whereIn('seat_id', $seatIds)->whereNotNull('active_claim')->exists()) {
                return redirect()->route('booking.payment', $showtime)
                    ->with('error', 'Ghế đã được bán hoặc không còn khả dụng. Vui lòng chọn lại ghế.');
            }
            try {
                $attempt = app(PaymentAttemptService::class)->open($request->user(), $activeHold,
                    $quote['amount_due'], $comboItems, $code ?: null);
                $gateway = new VnPayGateway(
                    (string) config('payments.vnpay.merchant_code'),
                    (string) config('payments.vnpay.hash_secret'),
                    (string) config('payments.vnpay.payment_url')
                );
                $returnUrl = rtrim((string) config('app.url'), '/')
                    .route('booking.payment.vnpay.return', absolute: false);
                $createdAt = DateTimeImmutable::createFromInterface(now());
                $expiresAt = DateTimeImmutable::createFromInterface($attempt->expires_at);
                $url = $gateway->checkoutUrl($attempt->reference, $attempt->amount_vnd,
                    $returnUrl, (string) $request->ip(), 'TD Cinema dat ve '.$attempt->reference,
                    $createdAt, $expiresAt);

                return redirect()->away($url);
            } catch (\InvalidArgumentException|ValidationException $exception) {
                return redirect()->route('booking.payment', $showtime)->with('error', $exception->getMessage());
            }
        }
        $method = $data['payment_method'];
        $previous = session('booking.pending_payment', []);
        $idempotencyKey = (int) ($previous['showtime_id'] ?? 0) === $showtime->id
            && ($previous['hold_token'] ?? null) === $activeHold['token']
            ? ($previous['idempotency_key'] ?? (string) Str::uuid())
            : (string) Str::uuid();
        session()->put('booking.pending_payment', [
            'showtime_id' => $showtime->id, 'promo_code' => $code, 'method' => $method, 'mode' => 'demo',
            'hold_token' => $activeHold['token'], 'idempotency_key' => $idempotencyKey,
            'combo_total' => $comboTotal,
            'quoted_amount' => $redemption['amount_due'],
            'redeem_points' => $redemption['points'],
            'combo_items' => session('booking.combo_items', []),
        ]);
        return $this->demoPaymentReturn($showtime, $code);
    }

    /** Re-read live menu prices before sending a customer to a provider that can charge money. */
    private function realComboSnapshot(): array
    {
        $selected = session('booking.combo_items', []);
        if (! is_array($selected) || count($selected) > 100) {
            throw ValidationException::withMessages(['items' => 'Combo không hợp lệ. Vui lòng chọn lại.']);
        }
        if ($selected === []) {
            return [[], 0.0];
        }
        $products = FoodItem::whereIn('id', array_keys($selected))->where('status', 'available')->where('is_hidden', false)
            ->get()->keyBy('id');
        if ($products->count() !== count($selected)) {
            throw ValidationException::withMessages(['items' => 'Combo đã ngừng bán. Vui lòng chọn lại.']);
        }
        $snapshot = [];
        $totalCents = 0;
        foreach ($selected as $id => $item) {
            $quantity = $item['quantity'] ?? null;
            if (! ctype_digit((string) $id) || (int) $id < 1
                || ! is_int($quantity) || $quantity < 1
                || $quantity > (int) config('booking_limits.quantity_per_food_item')) {
                throw ValidationException::withMessages(['items' => 'Số lượng combo không hợp lệ.']);
            }
            try {
                $currentCents = MoneyAmount::toCents((string) $products[$id]->price);
                $selectedCents = MoneyAmount::toCents((string) ($item['price'] ?? ''));
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['items' => 'Giá combo không hợp lệ.']);
            }
            if ($currentCents !== $selectedCents) {
                throw ValidationException::withMessages(['items' => 'Giá combo đã thay đổi. Vui lòng xem lại số tiền và xác nhận lại.']);
            }
            $snapshot[$id] = ['quantity' => $quantity, 'price' => MoneyAmount::fromCents($currentCents)];
            $totalCents += $currentCents * $quantity;
        }

        return [$snapshot, $totalCents / 100];
    }

    private function demoPaymentReturn(Showtime $showtime, string $code): RedirectResponse
    {
        $extra = http_build_query([
            'showtime_id' => $showtime->id,
            'seats'       => session('booking.seats', ''),
            'combo_total' => session('booking.combo_total', 0),
            'promo_code'  => $code,
        ]);

        $url = URL::temporarySignedRoute('booking.payment.return', now()->addMinutes(10), [
            'resultCode' => 0,
            'message'    => 'Thanh toán mô phỏng thành công. Không có tiền được trừ từ tài khoản của bạn.',
            'extraData'  => $extra,
        ]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);
        session()->put('booking.pending_payment.return_signature', $parameters['signature']);

        return redirect()->to($url);
    }
}
