<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\FoodFulfillment;
use App\Models\FoodOrder;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Ticket;
use App\Models\TicketCheckin;
use App\Support\AssignedCinema;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CashierShiftReportController extends Controller
{
    public function __invoke(Request $request, CashierShift $shift): View
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['admin', 'manager'], true)
            && $user->hasAdminPermission('cashier-shifts.manage'), 403);
        $assignedCinemaId = AssignedCinema::id($user);
        abort_if($assignedCinemaId !== null && (int) $shift->cinema_id !== $assignedCinemaId, 403);
        $shift->load(['cashier', 'closer', 'cinema', 'assignment']);
        $activityEnd = $shift->closed_at ?? now();
        $orderIds = Order::where('cashier_shift_id', $shift->id)->select('id');
        $orders = $shift->orders()->with(['tickets.showtime.movie', 'foodOrders.items', 'payments'])
            ->orderBy('id')->paginate(15, ['*'], 'orders_page');
        $refunds = RefundRequest::with(['order', 'ticket', 'foodOrder', 'payment', 'settler'])
            ->where('cashier_shift_id', $shift->id)->orderBy('id')
            ->paginate(10, ['*'], 'refunds_page');
        // Bank refunds are confirmed by a manager outside the cashier's cash drawer.
        // Keep them linked to the shift that sold the order for review, without
        // counting them as cash payouts made during this shift.
        $bankRefunds = RefundRequest::with(['ticket', 'foodOrder', 'payment', 'settler'])
            ->whereIn('order_id', Order::where('cashier_shift_id', $shift->id)->select('id'))
            ->whereIn('status', ['approved', 'succeeded'])
            ->whereHas('payment', fn ($payment) => $payment->where('method', 'bank_transfer'))
            ->orderByRaw("CASE WHEN status = 'approved' THEN 0 ELSE 1 END")
            ->orderByDesc('id')->paginate(10, ['*'], 'bank_refunds_page');
        $checkins = TicketCheckin::with(['ticket.seat', 'ticket.showtime.movie', 'order'])
            ->where('checked_in_by', $shift->cashier_id)
            ->whereBetween('checked_in_at', [$shift->opened_at, $activityEnd])
            ->where(function ($query) use ($shift) {
                $query->whereHas('order', fn ($orders) => $orders->where('cinema_id', $shift->cinema_id))
                    ->orWhereHas('ticket.showtime.room', fn ($rooms) => $rooms->where('cinema_id', $shift->cinema_id));
            })->orderBy('id')->paginate(10, ['*'], 'checkins_page');
        $fulfillments = FoodFulfillment::with(['item', 'order'])
            ->where('fulfilled_by', $shift->cashier_id)
            ->whereBetween('fulfilled_at', [$shift->opened_at, $activityEnd])
            ->where(function ($query) use ($shift) {
                $query->where('cinema_id', $shift->cinema_id)
                    ->orWhereHas('order', fn ($orders) => $orders->where('cinema_id', $shift->cinema_id));
            })->orderBy('id')->paginate(10, ['*'], 'fulfillments_page');

        return view('admin.cashier-shifts.show', [
            'shift' => $shift,
            'expectedCash' => $shift->closed_at ? $shift->expected_cash : $shift->expectedCash(),
            'orders' => $orders,
            'refunds' => $refunds,
            'bankRefunds' => $bankRefunds,
            'checkins' => $checkins,
            'fulfillments' => $fulfillments,
            'ticketCount' => Ticket::whereIn('order_id', $orderIds)->count(),
            'foodOrderCount' => FoodOrder::whereIn('order_id', $orderIds)->count(),
        ]);
    }
}
