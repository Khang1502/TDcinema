<?php

namespace App\Services;

use App\Models\FoodOrder;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Showtime;
use App\Models\ShowtimeCancellationIssue;
use App\Models\Ticket;
use App\Support\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShowtimeCancellationService
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    /** @return array{pending_refunds:int,issues:int,unpaid_cancelled:int,already_cancelled:bool} */
    public function cancel(int $showtimeId, ?int $actorId, string $reason): array
    {
        if (! Schema::hasTable('showtime_cancellation_issues')
            || ! Schema::hasColumn('refund_requests', 'cause')) {
            throw ValidationException::withMessages([
                'showtime' => 'Cần cập nhật cấu trúc dữ liệu nghĩa vụ hoàn tiền trước khi hủy suất có vé.',
            ]);
        }

        return DB::transaction(function () use ($showtimeId, $actorId, $reason): array {
            $showtime = Showtime::whereKey($showtimeId)->lockForUpdate()->firstOrFail();
            $alreadyCancelled = $showtime->status === 'cancelled';
            $tickets = Ticket::where('showtime_id', $showtimeId)
                ->orderBy('id')->lockForUpdate()->get();
            $ticketIds = $tickets->pluck('id');
            $orderIds = $tickets->pluck('order_id')->filter()->unique();
            $hasAllocations = Schema::hasTable('payment_allocations');
            $payments = Payment::query()->when($hasAllocations,
                fn ($query) => $query->with('allocations'))->where(function ($query) use ($ticketIds, $orderIds) {
                $query->whereIn('ticket_id', $ticketIds);
                if ($orderIds->isNotEmpty()) {
                    $query->orWhereIn('order_id', $orderIds);
                }
            })->where('status', 'paid')->orderBy('id')->lockForUpdate()->get();
            if (! $hasAllocations) $payments->each(fn ($payment) => $payment->setRelation('allocations', collect()));
            $foodOrders = FoodOrder::where(function ($query) use ($ticketIds, $orderIds) {
                $query->whereIn('ticket_id', $ticketIds);
                if ($orderIds->isNotEmpty()) {
                    $query->orWhere(fn ($orders) => $orders->whereNull('ticket_id')
                        ->whereIn('order_id', $orderIds));
                }
            })->orderBy('id')->lockForUpdate()->get();

            if (! $alreadyCancelled) {
                $showtime->update(['status' => 'cancelled']);
            }

            $result = ['pending_refunds' => 0, 'issues' => 0,
                'unpaid_cancelled' => 0, 'already_cancelled' => $alreadyCancelled];
            foreach ($tickets as $ticket) {
                $ticketPayments = $payments->filter(fn ($payment) => $payment->allocations->contains(
                    fn ($share) => (int) $share->ticket_id === (int) $ticket->id)
                    || ($payment->allocations->isEmpty()
                        && (int) $payment->ticket_id === (int) $ticket->id
                        && $payment->food_order_id === null))->values();
                $relatedFood = $foodOrders->filter(fn ($food) => (int) $food->ticket_id === (int) $ticket->id
                    || ($food->ticket_id === null && $ticket->order_id !== null
                        && (int) $food->order_id === (int) $ticket->order_id));
                $unallocatedFood = $relatedFood->contains(fn ($food) => ! $payments->contains(
                    fn ($payment) => (int) $payment->food_order_id === (int) $food->id
                        || $payment->allocations->contains(
                            fn ($share) => (int) $share->food_order_id === (int) $food->id)));
                foreach ($relatedFood as $food) {
                    $firstTicketForOrder = $food->ticket_id === null
                        ? $tickets->first(fn ($item) => (int) $item->order_id === (int) $food->order_id)
                        : null;
                    if ($food->ticket_id === null && $firstTicketForOrder?->id !== $ticket->id) {
                        continue;
                    }
                    $foodPaid = $payments->contains(fn ($payment) => (int) $payment->food_order_id === (int) $food->id
                        || $payment->allocations->contains(
                            fn ($share) => (int) $share->food_order_id === (int) $food->id))
                        || $ticketPayments->isNotEmpty();
                    if ($food->status === 'completed' && $food->fulfilled_at === null && $foodPaid) {
                        $result['issues'] += $this->issue($showtimeId, $ticket->id, 'food_refund',
                            'Đơn bắp nước đi kèm chưa giao đủ; cần quyết định hoàn riêng và kiểm tra tồn kho.', $food->id);
                    }
                }

                if (in_array($ticket->status, ['used', 'no_show', 'cancelled'], true)) {
                    if ($ticketPayments->isNotEmpty()) {
                        $result['issues'] += $this->issue($showtimeId, $ticket->id, 'ticket_refund',
                            'Vé đã '.($ticket->status === 'used' ? 'check-in' : 'đổi trạng thái').'; cần kiểm tra thủ công trước khi hoàn.');
                    }
                    continue;
                }
                $existingRefund = RefundRequest::where('ticket_id', $ticket->id)
                    ->orderByDesc('id')->first();
                if ($existingRefund) {
                    $existingPayment = $ticketPayments->count() === 1 ? $ticketPayments->first() : null;
                    $existingShare = $existingPayment
                        ? $this->allocations->refundableCents($existingPayment, 'ticket', $ticket->id) : null;
                    if ($existingRefund->status === 'pending'
                        && $ticketPayments->count() === 1
                        && (int) $existingRefund->payment_id === (int) $ticketPayments->first()->id
                        && MoneyAmount::toCents((string) $existingRefund->amount)
                            <= MoneyAmount::toCents((string) $ticket->price)
                        && MoneyAmount::toCents((string) $existingRefund->amount)
                            === ($existingShare ?? MoneyAmount::toCents((string) $existingPayment->amount))
                        && ($existingShare ?? MoneyAmount::toCents((string) $existingPayment->amount))
                            <= MoneyAmount::toCents((string) $ticket->price)
                        && ! $unallocatedFood) {
                        $existingRefund->update(['cause' => 'showtime_cancelled']);
                    } elseif (! in_array($existingRefund->status, ['approved', 'succeeded'], true)) {
                        $result['issues'] += $this->issue($showtimeId, $ticket->id, 'ticket_refund',
                            'Yêu cầu hoàn cũ không đủ căn cứ để duyệt sau hủy suất; cần đối soát.');
                    }
                    continue;
                }
                if ($ticketPayments->isEmpty()) {
                    $orderHasCapture = $ticket->order_id !== null && $payments->contains(
                        fn ($payment) => (int) $payment->order_id === (int) $ticket->order_id);
                    if ($orderHasCapture) {
                        $result['issues'] += $this->issue($showtimeId, $ticket->id, 'ticket_refund',
                            'Lượt đặt có khoản thu nhưng vé này chưa có phân bổ; cần đối soát chứng từ.');
                    } else {
                        $ticket->update(['status' => 'cancelled',
                            'cancellation_reason' => 'Hủy suất chiếu: '.$reason]);
                        $result['unpaid_cancelled']++;
                    }
                    continue;
                }
                if ($ticketPayments->count() !== 1) {
                    $result['issues'] += $this->issue($showtimeId, $ticket->id, 'ticket_refund',
                        'Vé có nhiều khoản đã thu; cần phân bổ trước khi hoàn.');
                    continue;
                }
                $payment = $ticketPayments->first();
                $allocatedCents = $this->allocations->refundableCents($payment, 'ticket', $ticket->id);
                $paidCents = $allocatedCents ?? MoneyAmount::toCents((string) $payment->amount);
                if ($paidCents === 0) {
                    $ticket->update(['status' => 'cancelled',
                        'cancellation_reason' => 'Hủy suất chiếu: '.$reason]);
                    continue;
                }
                if ($paidCents > MoneyAmount::toCents((string) $ticket->price)
                    || ($allocatedCents === null && $unallocatedFood)
                    || ($payment->order_id !== null
                        && (int) $payment->order_id !== (int) $ticket->order_id)) {
                    $result['issues'] += $this->issue($showtimeId, $ticket->id, 'ticket_refund',
                        'Khoản thu vé hoặc bắp nước chưa phân bổ rõ; cần đối soát trước khi hoàn.');
                    continue;
                }
                RefundRequest::create(['order_id' => $ticket->order_id, 'ticket_id' => $ticket->id,
                    'payment_id' => $payment->id, 'cinema_id' => $showtime->room->cinema_id,
                    'requested_by' => $actorId, 'amount' => MoneyAmount::fromCents($paidCents), 'status' => 'pending',
                    'reason' => Str::limit('Hủy suất chiếu: '.$reason, 500, ''),
                    'cause' => 'showtime_cancelled']);
                $result['pending_refunds']++;

            }

            return $result;
        }, 3);
    }

    private function issue(int $showtimeId, int $ticketId, string $kind, string $detail,
        ?int $foodOrderId = null): int
    {
        $issue = ShowtimeCancellationIssue::firstOrCreate(
            ['showtime_id' => $showtimeId, 'ticket_id' => $ticketId, 'kind' => $kind],
            ['status' => 'open', 'detail' => $detail]
        );

        if ($foodOrderId !== null && Schema::hasTable('showtime_cancellation_issue_food_orders')) {
            DB::table('showtime_cancellation_issue_food_orders')->insertOrIgnore([
                'issue_id' => $issue->id, 'food_order_id' => $foodOrderId,
            ]);
        }

        return $issue->wasRecentlyCreated ? 1 : 0;
    }
}
