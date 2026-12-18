<?php

namespace App\Services;

use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use App\Payments\OnlineCheckoutRequest;
use App\Support\FoodComponents;
use App\Support\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OnlineOrderFinalizer
{
    public function __construct(
        private readonly BookingHoldService $holds,
        private readonly TicketPricingService $pricing,
        private readonly PromotionService $promotions,
        private readonly MembershipService $membership,
        private readonly InventoryService $inventory
    ) {}

    /** Create the order exactly once after the caller has independently verified payment. */
    public function finalize(OnlineCheckoutRequest $request): Order
    {
        $seatCodes = collect($request->seatCodes)->map(fn ($code) => strtoupper(trim((string) $code)))->values();
        if ($request->userId < 1 || $request->showtimeId < 1
            || $request->amountVnd < 0 || $request->amountVnd > 9999999999
            || $seatCodes->isEmpty() || $seatCodes->count() > (int) config('booking_limits.seats_per_order')
            || $seatCodes->unique()->count() !== $seatCodes->count()
            || ! preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $request->idempotencyKey)
            || ! preg_match('/\A[a-z0-9_-]{1,30}\z/', $request->method)) {
            throw ValidationException::withMessages(['payment' => 'Dữ liệu thanh toán không hợp lệ.']);
        }

        return DB::transaction(function () use ($request, $seatCodes): Order {
            // Locking the showtime serializes competing seat claims before the idempotency check.
            $showtime = Showtime::with(['movie', 'room.cinema'])
                ->lockForUpdate()->findOrFail($request->showtimeId);
            $existing = Order::where('idempotency_key', $request->idempotencyKey)->first();
            if ($existing) {
                $existingSeats = $existing->tickets()->with('seat')->get()
                    ->map(fn ($ticket) => $ticket->seat?->seat_row.$ticket->seat?->seat_number)
                    ->sort()->values()->all();
                if ((int) $existing->user_id !== $request->userId
                    || ! $existing->tickets()->where('showtime_id', $request->showtimeId)->exists()
                    || MoneyAmount::toCents((string) $existing->total_amount) !== $request->amountVnd * 100
                    || $existingSeats !== $seatCodes->sort()->values()->all()
                    || ! $existing->payments()->where('method', $request->method)->exists()) {
                    throw ValidationException::withMessages(['payment' => 'Mã gửi lại thuộc đơn hàng khác.']);
                }

                return $existing;
            }

            if (! $this->holds->matchesToken($request->userId, $showtime->id,
                $seatCodes->all(), $request->holdToken, $request->holdExpiresAt)) {
                throw ValidationException::withMessages(['seats' => 'Lượt giữ ghế đã hết hoặc không còn hợp lệ.']);
            }
            if ($showtime->status !== 'active' || $showtime->movie?->status !== 'now_showing'
                || $showtime->start_time <= now() || $showtime->room?->status !== 'active'
                || $showtime->room?->cinema?->status !== 'active') {
                throw ValidationException::withMessages(['showtime' => 'Suất chiếu đã đóng hoặc phim chưa mở lịch.']);
            }

            $seats = Seat::where('room_id', $showtime->room_id)->where('status', 1)
                ->whereIn(DB::raw('CONCAT(seat_row, seat_number)'), $seatCodes->all())
                ->orderBy('id')->lockForUpdate()->get();
            $seatIds = $seats->mapWithKeys(fn ($seat) => [$seat->seat_row.$seat->seat_number => $seat->id]);
            if ($seatIds->count() !== $seatCodes->count()) {
                throw ValidationException::withMessages(['seats' => 'Ghế đã chọn không còn hợp lệ.']);
            }
            if (Ticket::where('showtime_id', $showtime->id)
                ->whereIn('seat_id', $seatIds->values()->all())->whereNotNull('active_claim')->exists()) {
                throw ValidationException::withMessages(['seats' => 'Ghế đã có người mua. Vui lòng chọn lại ghế.']);
            }

            $member = User::whereKey($request->userId)->lockForUpdate()->firstOrFail();
            $pricingQuotes = $seats->mapWithKeys(fn ($seat) => [
                $seat->seat_row.$seat->seat_number => $this->pricing->quote($showtime, $seat, $member),
            ]);
            $seatPrices = $pricingQuotes->map(fn ($quote) => (int) round($quote['final_price'] / 100));
            $ticketTotal = (float) $seatPrices->sum();

            if (count($request->comboItems) > 100) {
                throw ValidationException::withMessages(['items' => 'Số lượng loại combo không hợp lệ.']);
            }
            $quantities = collect($request->comboItems)->map(fn ($item) => (int) ($item['quantity'] ?? 0));
            if ($quantities->contains(fn ($quantity) => $quantity < 1
                || $quantity > (int) config('booking_limits.quantity_per_food_item'))) {
                throw ValidationException::withMessages(['items' => 'Số lượng combo không hợp lệ.']);
            }
            $products = FoodItem::whereIn('id', $quantities->keys())->where('status', 'available')->where('is_hidden', false)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $quantities->count()) {
                throw ValidationException::withMessages(['items' => 'Combo đã ngừng bán. Vui lòng chọn lại.']);
            }
            foreach ($request->comboItems as $id => $item) {
                try {
                    $quotedPrice = MoneyAmount::toCents((string) ($item['price'] ?? ''));
                } catch (\InvalidArgumentException) {
                    throw ValidationException::withMessages(['items' => 'Giá combo đã xác nhận không hợp lệ.']);
                }
                if ($quotedPrice !== MoneyAmount::toCents((string) $products[$id]->price)) {
                    throw ValidationException::withMessages([
                        'items' => 'Giá vé hoặc ưu đãi đã thay đổi: giá combo đã đổi. Vui lòng xác nhận lại.',
                    ]);
                }
            }
            $comboTotal = $quantities->reduce(fn ($sum, $quantity, $id) => $sum + (float) $products[$id]->price * $quantity, 0);

            $promotion = $request->promotionCode
                ? $this->promotions->findAvailableForUser($request->promotionCode, $member, true,
                    cinemaId: $showtime->room->cinema_id)
                : null;
            $memberLevel = $this->membership->levelFor($member->tierScore());
            $quote = $this->promotions->quote($promotion, $member, $ticketTotal, $comboTotal,
                $showtime->room->cinema_id);
            $redemption = $this->membership->redemptionQuote($member, $request->redeemPoints,
                $quote['amount_due']);
            if ($redemption['points'] > 0) {
                $originalDue = $quote['amount_due'];
                $quote['amount_due'] = $redemption['amount_due'];
                $quote['ticket_due'] = round($quote['amount_due'] * $quote['ticket_due'] / max(1, $originalDue), 2);
                $quote['food_due'] = round($quote['amount_due'] - $quote['ticket_due'], 2);
            }
            if ($quote['amount_due'] !== $request->amountVnd) {
                throw ValidationException::withMessages([
                    'price' => 'Giá vé hoặc ưu đãi đã thay đổi. Vui lòng xem lại số tiền và xác nhận lại.',
                ]);
            }

            $order = Order::create([
                'idempotency_key' => $request->idempotencyKey,
                'user_id' => $member->id, 'cinema_id' => $showtime->room->cinema_id,
                'source' => 'online', 'status' => 'paid',
                'total_amount' => $quote['amount_due'], 'paid_at' => now(),
            ]);
            $recipeSnapshots = $this->inventory->consumeForOrder(
                $showtime->room->cinema_id, $order->id, $quantities->all(), null);

            $tickets = [];
            $paidAmount = 0.0;
            foreach ($seatCodes as $code) {
                $seatPrice = (float) $seatPrices[$code];
                $paymentAmount = count($tickets) === $seatCodes->count() - 1
                    ? round($quote['ticket_due'] - $paidAmount, 2)
                    : round($quote['ticket_due'] * $seatPrice / max(0.01, $ticketTotal), 2);
                $paidCents = MoneyAmount::toCents(number_format($paymentAmount, 2, '.', ''));
                $pricingSnapshot = $pricingQuotes[$code] + [
                    'quoted_vnd' => $seatPrice,
                    'paid_cents' => $paidCents,
                    'discount_cents' => $pricingQuotes[$code]['final_price'] - $paidCents,
                    'order_member_discount_cents' => $quote['member_discount'] * 100,
                    'order_promotion_discount_cents' => $quote['promotion_discount'] * 100,
                    'promotion_code' => $promotion?->code,
                ];
                $ticket = Ticket::create([
                    'order_id' => $order->id, 'user_id' => $member->id,
                    'showtime_id' => $showtime->id, 'seat_id' => $seatIds[$code],
                    'price' => $seatPrice, 'pricing_snapshot' => $pricingSnapshot,
                    'qr_code' => $order->qr_token, 'status' => 'confirmed', 'booked_at' => now(),
                ]);
                $paidAmount += $paymentAmount;
                Payment::create([
                    'order_id' => $order->id, 'ticket_id' => $ticket->id,
                    'amount' => $paymentAmount, 'method' => $request->method,
                    'status' => 'paid', 'paid_at' => now(),
                ]);
                $tickets[] = $ticket;
            }

            $invoice = Invoice::create([
                'order_id' => $order->id, 'user_id' => $member->id,
                'ticket_id' => $tickets[0]->id, 'promotion_id' => $promotion?->id,
                'total_amount' => $quote['amount_due'],
                'invoice_code' => 'INV'.strtoupper(Str::random(8)),
                'membership_level_name' => $quote['member_discount'] > 0 ? $memberLevel?->name : null,
                'membership_discount' => $quote['member_discount'],
                'promotion_discount_amount' => $quote['promotion_discount'],
                'points_redeemed' => $redemption['points'],
                'redemption_discount_amount' => $redemption['discount'],
                'promotion_stacked' => $promotion?->stack_with_membership,
            ]);
            if ($promotion) {
                $this->promotions->consume($promotion, $quote['promotion_discount']);
            }
            $this->membership->redeem($member, $redemption['points'], $order);
            $this->membership->award($invoice);

            if ($comboTotal > 0) {
                $foodOrder = FoodOrder::create([
                    'order_id' => $order->id, 'user_id' => $member->id,
                    'ticket_id' => $tickets[0]->id, 'total_price' => $comboTotal,
                    'pickup_code' => $order->qr_token, 'status' => 'completed',
                ]);
                foreach ($quantities as $id => $quantity) {
                    $product = $products[$id];
                    $foodOrder->items()->create([
                        'food_item_id' => $id, 'quantity' => $quantity,
                        'price' => (float) $product->price,
                        'product_name' => $product->name,
                        'components_snapshot' => FoodComponents::snapshot($product),
                        'recipe_snapshot' => $recipeSnapshots[$id] ?? null,
                        'unit_cost_price' => $product->cost_price,
                    ]);
                }
                Payment::create([
                    'order_id' => $order->id, 'food_order_id' => $foodOrder->id,
                    'amount' => $quote['food_due'], 'method' => $request->method,
                    'status' => 'paid', 'paid_at' => now(),
                ]);
            }

            app(TicketEmailService::class)->scheduleAfterCommit($order->id);

            return $order;
        });
    }
}
