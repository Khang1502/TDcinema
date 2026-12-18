<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RefundRequest;
use App\Support\AssignedCinema;
use App\Support\CashRefundReceipt;
use Illuminate\Http\Request;

class RefundReceiptController extends Controller
{
    public function __invoke(Request $request, RefundRequest $refund)
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role, ['admin', 'manager', 'staff'], true), 403);
        $permission = $refund->food_order_id ? 'food-sales.manage' : 'tickets.manage';
        abort_unless($actor->hasAdminPermission($permission), 403);
        $cinemaId = AssignedCinema::id($actor);
        abort_if($cinemaId && (int) $refund->cinema_id !== $cinemaId, 403);

        $refund->load([
            'cinema', 'payment', 'order.user', 'ticket.user', 'ticket.seat',
            'ticket.showtime.movie', 'foodOrder.user', 'foodOrder.items',
            'requester', 'approver', 'settler',
        ]);
        abort_unless(CashRefundReceipt::isIssued($refund), 404);

        return view('admin.refunds.receipt', ['refund' => $refund]);
    }
}
