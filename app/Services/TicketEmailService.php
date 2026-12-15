<?php

namespace App\Services;

use App\Mail\TicketConfirmationMail;
use App\Models\Order;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class TicketEmailService
{
    public function scheduleAfterCommit(int $orderId): void
    {
        DB::afterCommit(function () use ($orderId): void {
            try {
                $order = Order::find($orderId);
                if ($order) {
                    $this->send($order);
                }
            } catch (\Throwable $exception) {
                Log::warning('Ticket email failed after payment', [
                    'order_id' => $orderId, 'exception' => $exception,
                ]);
            }
        });
    }

    public function send(Order $order): bool
    {
        $order->loadMissing('user');
        if ($order->status !== 'paid' || ! $order->user?->email || ! $order->publicReceiptCode()) {
            return false;
        }

        $tickets = Ticket::query()->where('order_id', $order->id)
            ->where('status', 'confirmed')->wherePaidCapture()
            ->whereHas('showtime', fn ($showtime) => $showtime->where('status', 'active')
                ->where('end_time', '>', now()))
            ->with(['seat', 'showtime.movie', 'showtime.room.cinema'])
            ->orderBy('id')->get();
        if ($tickets->isEmpty()) {
            return false;
        }

        $order->setRelation('foodOrders', $order->foodOrders()
            ->where('status', 'completed')->paid()->with('items')->get());
        Mail::to($order->user->email)->send(new TicketConfirmationMail($order, $tickets));

        return true;
    }
}
