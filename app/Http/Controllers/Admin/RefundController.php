<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RefundRequest;
use App\Models\CashierShift;
use App\Models\FoodOrder;
use App\Models\Payment;
use App\Models\Ticket;
use App\Support\AssignedCinema;
use App\Support\CashRefundReceipt;
use App\Support\MoneyAmount;
use App\Services\MembershipService;
use App\Services\PaymentAllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    public function reject(Request $request, RefundRequest $refund)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        $cinemaId = AssignedCinema::id($request->user());
        abort_if($cinemaId && (int) $refund->cinema_id !== $cinemaId, 403);
        $data = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        if (! Schema::hasColumns('refund_requests', ['rejected_by', 'rejected_at', 'rejection_reason'])) {
            throw ValidationException::withMessages(['refund' => 'Cần cập nhật cấu trúc dữ liệu trước khi từ chối yêu cầu.']);
        }

        return DB::transaction(function () use ($request, $refund, $data) {
            Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->ticket_id !== null && $locked->food_order_id === null, 422);
            $ticket = Ticket::with('showtime.room')->whereKey($locked->ticket_id)->lockForUpdate()->firstOrFail();
            AssignedCinema::ticket($request->user(), $ticket);
            abort_unless((int) $ticket->showtime?->room?->cinema_id === (int) $locked->cinema_id, 422);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này đã được xử lý.']);
            }
            $locked->update(['status' => 'rejected', 'rejection_reason' => trim($data['rejection_reason']),
                'rejected_by' => $request->user()->id, 'rejected_at' => now()]);

            return back()->with('success', 'Đã từ chối hoàn tiền và lưu lý do. Vé vẫn còn hiệu lực.');
        }, 3);
    }

    public function approve(Request $request, RefundRequest $refund, MembershipService $membership)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        $cinemaId = AssignedCinema::id($request->user());
        abort_if($cinemaId && (int) $refund->cinema_id !== $cinemaId, 403);

        return DB::transaction(function () use ($refund, $request, $membership) {
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            abort_unless($refund->food_order_id === null && $refund->ticket_id !== null, 422);
            if ($refund->status !== 'pending') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này đã được xử lý.']);
            }
            $ticket = Ticket::with('showtime.room')->whereKey($refund->ticket_id)->lockForUpdate()->firstOrFail();
            AssignedCinema::ticket($request->user(), $ticket);
            abort_unless((int) $ticket->showtime?->room?->cinema_id === (int) $refund->cinema_id, 422);
            $showtimeCancellation = $refund->cause === 'showtime_cancelled'
                && $ticket->showtime?->status === 'cancelled';
            if (! in_array($ticket->status, ['pending', 'confirmed'], true)
                || ($ticket->showtime?->start_time <= now() && ! $showtimeCancellation)) {
                throw ValidationException::withMessages(['refund' => 'Vé không còn đủ điều kiện hoàn tiền trước giờ chiếu.']);
            }
            AssignedCinema::payment($request->user(), $payment);
            $paymentCinemaId = $payment->order_id ? $payment->order?->cinema_id
                : $payment->ticket?->showtime?->room?->cinema_id;
            abort_unless((int) $paymentCinemaId === (int) $refund->cinema_id, 422);
            $this->assertPaymentBelongsToTicket($refund, $ticket, $payment);
            $reservedCents = $this->reservedCents($payment->id);
            $refundCents = MoneyAmount::toCents((string) $refund->amount);
            $paidCents = MoneyAmount::toCents((string) $payment->amount);
            if ($payment->status !== 'paid' || $refundCents <= 0 || $reservedCents + $refundCents > $paidCents) {
                throw ValidationException::withMessages(['refund' => 'Khoản thanh toán không đủ điều kiện hoàn.']);
            }
            $ticket->update(['status' => 'cancelled', 'cancellation_reason' => $refund->reason]);
            $refund->update(['status' => 'approved', 'approved_by' => $request->user()->id,
                'approved_at' => now()]);
            $membership->reverseForRefund($refund, $request->user());
            return back()->with('success', 'Đã duyệt hoàn '.number_format($refund->amount, 0, ',', '.').' đ và hủy vé. Chưa xác nhận tiền đã được hoàn.');
        }, 3);
    }

    public function settle(Request $request, RefundRequest $refund)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager', 'staff'], true), 403);
        $cinemaId = AssignedCinema::id($request->user());
        abort_if($cinemaId && (int) $refund->cinema_id !== $cinemaId, 403);
        if (! Schema::hasColumn('refund_requests', 'settled_at')) {
            throw ValidationException::withMessages(['refund' => 'Cần cập nhật cấu trúc dữ liệu trước khi xác nhận đã hoàn tiền.']);
        }
        $data = $request->validate([
            'refund_code' => ['nullable', 'string', 'max:20'],
            'settlement_reference' => ['nullable', 'string', 'max:120'],
            'cash_handed_over' => ['sometimes', 'accepted'],
        ]);

        return DB::transaction(function () use ($refund, $request, $data) {
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            abort_unless($payment->method === 'cash'
                ? $request->user()->role === 'staff'
                : in_array($request->user()->role, ['admin', 'manager'], true), 403);
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->food_order_id === null && $locked->ticket_id !== null, 422);
            $ticket = Ticket::with('showtime.room')->whereKey($locked->ticket_id)->firstOrFail();
            AssignedCinema::ticket($request->user(), $ticket);
            abort_unless((int) $ticket->showtime?->room?->cinema_id === (int) $locked->cinema_id, 422);
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này chưa được duyệt hoặc đã xác nhận chi tiền.']);
            }
            AssignedCinema::payment($request->user(), $payment);
            $paymentCinemaId = $payment->order_id ? $payment->order?->cinema_id
                : $payment->ticket?->showtime?->room?->cinema_id;
            abort_unless((int) $paymentCinemaId === (int) $locked->cinema_id, 422);
            $this->assertPaymentBelongsToTicket($locked, $ticket, $payment);
            if ($payment->status !== 'paid') {
                throw ValidationException::withMessages(['refund' => 'Khoản thanh toán gốc không còn ở trạng thái đã thu.']);
            }
            $reservedCents = $this->reservedCents($payment->id);
            $paidCents = MoneyAmount::toCents((string) $payment->amount);
            if (MoneyAmount::toCents((string) $locked->amount) <= 0 || $reservedCents > $paidCents) {
                throw ValidationException::withMessages(['refund' => 'Tổng tiền hoàn vượt số tiền đã thu; cần đối soát trước khi chi.']);
            }
            $reference = trim($data['settlement_reference'] ?? '');
            $shift = null;
            if ($payment->method === 'cash') {
                $shift = CashierShift::where('cashier_id', $request->user()->id)
                    ->where('cinema_id', $locked->cinema_id)->where('active_claim', 1)->lockForUpdate()->first();
                if (! $shift) {
                    throw ValidationException::withMessages(['shift' => 'Bạn cần tham gia ca thu ngân của rạp này trước khi xác nhận hoàn tiền mặt.']);
                }
                if (! $request->boolean('cash_handed_over')) {
                    throw ValidationException::withMessages(['cash_handed_over' => 'Xác nhận đã trao đủ tiền mặt cho khách trước khi cấp phiếu chi.']);
                }
            } elseif ($reference === '') {
                throw ValidationException::withMessages(['settlement_reference' => 'Nhập mã tham chiếu giao dịch hoàn tiền đã thực hiện.']);
            } elseif (! hash_equals($locked->referenceCode(), trim($data['refund_code'] ?? ''))) {
                throw ValidationException::withMessages(['refund_code' => 'Mã yêu cầu hoàn không khớp. Kiểm tra lại mã hiển thị trước khi xác nhận.']);
            }

            $settledAt = now();
            if ($payment->method === 'cash') $reference = CashRefundReceipt::reference($locked->id, $settledAt);
            $locked->update(['status' => 'succeeded', 'settled_by' => $request->user()->id,
                'settled_at' => $settledAt, 'settlement_reference' => $reference,
                'cashier_shift_id' => $shift?->id]);

            $success = 'Đã ghi nhận tiền hoàn '.number_format($locked->amount, 0, ',', '.').' đ đã được chi.';
            return $payment->method === 'cash'
                ? redirect()->route('admin.refunds.receipt', $locked)->with('success', $success)
                : back()->with('success', $success);
        }, 3);
    }

    private function reservedCents(int $paymentId): int
    {
        $total = 0;
        foreach (RefundRequest::where('payment_id', $paymentId)
            ->whereIn('status', ['approved', 'succeeded'])->orderBy('id')->lockForUpdate()->get(['amount']) as $refund) {
            $total += MoneyAmount::toCents((string) $refund->amount);
        }

        return $total;
    }

    private function assertPaymentBelongsToTicket(RefundRequest $refund, Ticket $ticket, Payment $payment): void
    {
        $allocatedCents = $this->allocations->refundableCents($payment, 'ticket', $ticket->id);
        if ($allocatedCents !== null) {
            abort_unless($payment->order_id !== null
                && $ticket->order_id !== null
                && (int) $payment->order_id === (int) $ticket->order_id
                && (int) $refund->order_id === (int) $payment->order_id
                && MoneyAmount::toCents((string) $refund->amount) === $allocatedCents, 422);
            return;
        }
        // A food capture in the same order is not the amount allocated to this ticket.
        abort_unless($payment->food_order_id === null, 422);
        // Older checkout rows may contain ticket + food in one ticket payment.
        // A separate paid food capture is the only supported proof of a split.
        $unallocatedFood = FoodOrder::whereDoesntHave('paidPayment')
            ->where(function ($query) use ($ticket) {
                $query->where('ticket_id', $ticket->id);
                if ($ticket->order_id !== null) {
                    $query->orWhere('order_id', $ticket->order_id);
                }
            })->exists();
        abort_if($unallocatedFood, 422);
        abort_if(MoneyAmount::toCents((string) $payment->amount)
            > MoneyAmount::toCents((string) $ticket->price), 422);

        if ($payment->order_id !== null) {
            abort_unless($ticket->order_id !== null
                && (int) $ticket->order_id === (int) $payment->order_id
                && (int) $refund->order_id === (int) $payment->order_id, 422);
            // An order association alone does not prove the capture belongs to this seat.
            // Historical shared captures need manual allocation before an individual refund.
            abort_unless((int) $payment->ticket_id === (int) $ticket->id, 422);
        } else {
            abort_unless((int) $payment->ticket_id === (int) $ticket->id, 422);
        }
    }
}
