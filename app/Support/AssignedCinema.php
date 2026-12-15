<?php

namespace App\Support;

use App\Models\FoodOrder;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\User;

class AssignedCinema
{
    public static function id(User $user): ?int
    {
        if ($user->role === 'admin') return null;

        abort_unless(in_array($user->role, ['staff', 'manager'], true) && $user->cinema_id, 403,
            'Tài khoản vận hành chưa được phân công rạp.');

        return (int) $user->cinema_id;
    }

    public static function ticket(User $user, Ticket $ticket): void
    {
        $cinemaId = self::id($user);
        if ($cinemaId === null) return;

        abort_unless((int) $ticket->showtime?->room?->cinema_id === $cinemaId, 403,
            'Không được thao tác vé của rạp khác.');
    }

    public static function foodOrder(User $user, FoodOrder $foodOrder): void
    {
        $cinemaId = self::id($user);
        if ($cinemaId === null) return;

        $orderCinemaId = $foodOrder->order_id
            ? $foodOrder->order?->cinema_id
            : ($foodOrder->ticket_id
                ? $foodOrder->ticket?->showtime?->room?->cinema_id
                : $foodOrder->seller?->cinema_id);

        abort_unless((int) $orderCinemaId === $cinemaId, 403,
            'Không được thao tác đơn bắp nước của rạp khác.');
    }

    public static function payment(User $user, Payment $payment): void
    {
        $cinemaId = self::id($user);
        if ($cinemaId === null) return;

        if ($payment->order_id === null && $payment->ticket_id === null && $payment->food_order_id !== null) {
            abort_unless($payment->foodOrder, 403, 'Không xác định được rạp của thanh toán này.');
            self::foodOrder($user, $payment->foodOrder);

            return;
        }

        $paymentCinemaId = $payment->order_id
            ? $payment->order?->cinema_id
            : ($payment->ticket_id ? $payment->ticket?->showtime?->room?->cinema_id : null);
        abort_unless((int) $paymentCinemaId === $cinemaId, 403,
            'Không được xem thanh toán của rạp khác.');
    }
}
