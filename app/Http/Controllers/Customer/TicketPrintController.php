<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\FoodOrder;
use App\Models\Order;
use App\Models\Ticket;
use App\Support\FoodPickupQr;
use Illuminate\Http\Response;

class TicketPrintController extends Controller
{
    public function __invoke(Order $order): Response
    {
        abort_unless((int) $order->user_id === (int) auth()->id() && $order->status === 'paid', 404);
        $publicCode = $order->publicReceiptCode();
        abort_unless($publicCode, 404);

        $tickets = Ticket::query()->where('order_id', $order->id)
            ->where('user_id', $order->user_id)
            ->whereIn('status', ['confirmed', 'used'])->wherePaidCapture()
            ->whereHas('seat')->whereHas('showtime')
            ->with(['seat', 'showtime.movie', 'showtime.room.cinema'])
            ->orderBy('id')->get()
            ->filter(fn (Ticket $ticket) => $ticket->status === 'used'
                || ($ticket->showtime->status === 'active' && $ticket->showtime->end_time > now()))
            ->values();
        abort_if($tickets->isEmpty(), 404);

        $foodOrders = FoodOrder::query()->where('order_id', $order->id)
            ->where('user_id', $order->user_id)
            ->where('status', 'completed')->paid()->with('items')->get();
        $readyCount = $tickets->where('status', 'confirmed')->count();
        $pickupReady = $foodOrders->contains(fn (FoodOrder $food) => $food->fulfilled_at === null);
        $qrDataUri = $readyCount ? FoodPickupQr::dataUri($publicCode, 220) : null;
        $foodQrDataUri = $pickupReady ? FoodPickupQr::dataUri($publicCode, 180) : null;

        return response()->view('customer.tickets.print', compact(
            'order', 'publicCode', 'tickets', 'foodOrders', 'readyCount', 'qrDataUri', 'foodQrDataUri'
        ))->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
