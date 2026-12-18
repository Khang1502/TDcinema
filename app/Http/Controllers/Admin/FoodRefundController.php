<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\FoodFulfillment;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\ShowtimeCancellationIssue;
use App\Models\User;
use App\Services\MembershipService;
use App\Services\PaymentAllocationService;
use App\Support\AssignedCinema;
use App\Support\CashRefundReceipt;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class FoodRefundController extends Controller
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    public function request(Request $request, FoodOrder $foodOrder)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->assertSchemaReady();

        $message = DB::transaction(fn () => $this->requestForOrder(
            $foodOrder, $request->user(), $data['reason']), 3);

        return back()->with('success', $message);
    }

    public function requestForOrder(FoodOrder $foodOrder, User $actor, string $reason): string
    {
            AssignedCinema::foodOrder($actor, $foodOrder);
            $this->assertSchemaReady();
            $captures = $this->paidCapturesForFood($foodOrder->id)
                ->orderBy('id')->lockForUpdate()->get();
            $food = FoodOrder::with('order')->whereKey($foodOrder->id)->lockForUpdate()->firstOrFail();
            AssignedCinema::foodOrder($actor, $food);
            $this->assertUndelivered($food);
            if (RefundRequest::where('food_order_id', $food->id)->exists()) {
                throw ValidationException::withMessages(['refund' => 'Đơn đã có yêu cầu hoàn; không tạo yêu cầu trùng.']);
            }
            if ($captures->count() !== 1) {
                throw ValidationException::withMessages(['refund' => 'Khoản thu bắp nước chưa phân bổ rõ; cần đối soát thủ công.']);
            }
            $payment = $captures->first();
            $this->assertPayment($food, $payment);
            AssignedCinema::payment($actor, $payment);
            $shareCents = $this->allocations->refundableCents($payment, 'food', $food->id);
            RefundRequest::create(['order_id' => $food->order_id, 'ticket_id' => null,
                'food_order_id' => $food->id, 'payment_id' => $payment->id,
                'cinema_id' => $food->order->cinema_id, 'requested_by' => $actor->id,
                'amount' => $shareCents === null ? $payment->amount : MoneyAmount::fromCents($shareCents),
                'status' => 'pending',
                'reason' => $reason, 'cause' => 'food_order_refund']);

            return 'Đã gửi yêu cầu hoàn bắp nước. Đơn vẫn chờ xử lý cho đến khi quản lý duyệt.';
    }

    public function approve(Request $request, RefundRequest $refund, MembershipService $membership)
    {
        $this->assertApprover($request);
        $this->assertSchemaReady();
        $this->assertCinema($request, $refund);

        return DB::transaction(function () use ($request, $refund, $membership) {
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $this->assertFoodTarget($locked);
            $food = FoodOrder::with('order')->whereKey($locked->food_order_id)->lockForUpdate()->firstOrFail();
            AssignedCinema::foodOrder($request->user(), $food);
            AssignedCinema::payment($request->user(), $payment);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này đã được xử lý.']);
            }
            $this->assertUndelivered($food);
            $this->assertPayment($food, $payment);
            $this->assertRefundAmount($locked, $payment);

            $food->update(['status' => 'cancelled']);
            $locked->update(['status' => 'approved', 'approved_by' => $request->user()->id,
                'approved_at' => now()]);
            $membership->reverseForRefund($locked, $request->user());

            return back()->with('success', 'Đã duyệt yêu cầu hoàn bắp nước. Chưa xác nhận tiền đã được trả.');
        }, 3);
    }

    public function reject(Request $request, RefundRequest $refund)
    {
        $this->assertApprover($request);
        $this->assertCinema($request, $refund);
        $data = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        if (! Schema::hasColumns('refund_requests', ['rejected_by', 'rejected_at', 'rejection_reason'])) {
            throw ValidationException::withMessages(['refund' => 'Cần cập nhật cấu trúc dữ liệu trước khi từ chối yêu cầu.']);
        }

        return DB::transaction(function () use ($request, $refund, $data) {
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $this->assertFoodTarget($locked);
            $food = FoodOrder::with('order')->whereKey($locked->food_order_id)->lockForUpdate()->firstOrFail();
            AssignedCinema::foodOrder($request->user(), $food);
            AssignedCinema::payment($request->user(), $payment);
            abort_unless((int) $food->order?->cinema_id === (int) $locked->cinema_id
                && (int) $payment->order_id === (int) $food->order_id, 422);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này đã được xử lý.']);
            }

            $locked->update(['status' => 'rejected', 'rejection_reason' => trim($data['rejection_reason']),
                'rejected_by' => $request->user()->id, 'rejected_at' => now()]);

            return back()->with('success', 'Đã từ chối hoàn bắp nước và lưu lý do. Đơn vẫn còn hiệu lực.');
        }, 3);
    }

    public function settle(Request $request, RefundRequest $refund)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager', 'staff'], true), 403);
        $this->assertSchemaReady();
        $this->assertCinema($request, $refund);
        $data = $request->validate([
            'refund_code' => ['nullable', 'string', 'max:20'],
            'settlement_reference' => ['nullable', 'string', 'max:120'],
            'cash_handed_over' => ['sometimes', 'accepted'],
        ]);

        return DB::transaction(function () use ($request, $refund, $data) {
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            abort_unless($payment->method === 'cash'
                ? $request->user()->role === 'staff'
                : in_array($request->user()->role, ['admin', 'manager'], true), 403);
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $this->assertFoodTarget($locked);
            $food = FoodOrder::with('order')->whereKey($locked->food_order_id)->lockForUpdate()->firstOrFail();
            AssignedCinema::foodOrder($request->user(), $food);
            AssignedCinema::payment($request->user(), $payment);
            if ($locked->status !== 'approved' || $food->status !== 'cancelled') {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu chưa được duyệt hoặc đã xác nhận chi tiền.']);
            }
            $this->assertPayment($food, $payment);
            $this->assertRefundAmount($locked, $payment);
            $reference = trim($data['settlement_reference'] ?? '');
            $shift = null;
            if ($payment->method === 'cash') {
                $shift = CashierShift::where('cashier_id', $request->user()->id)
                    ->where('cinema_id', $locked->cinema_id)->where('active_claim', 1)
                    ->lockForUpdate()->first();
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
            $this->resolveSettledCancellationIssues($food, $request->user()->id, $reference);

            return $payment->method === 'cash'
                ? redirect()->route('admin.refunds.receipt', $locked)->with('success', 'Đã ghi nhận hoàn bắp nước và cấp phiếu chi.')
                : back()->with('success', 'Đã ghi nhận hoàn bắp nước theo chứng từ đã chi.');
        }, 3);
    }

    private function assertSchemaReady(): void
    {
        if (! Schema::hasColumn('refund_requests', 'food_order_id')
            || ! Schema::hasColumn('refund_requests', 'settled_at')) {
            throw ValidationException::withMessages(['refund' => 'Cần cập nhật cấu trúc hoàn bắp nước trước khi thao tác.']);
        }
    }

    private function paidCapturesForFood(int $foodOrderId): Builder
    {
        $hasAllocations = Schema::hasTable('payment_allocations');

        return Payment::where('status', 'paid')->where(function (Builder $query) use ($foodOrderId, $hasAllocations) {
            $query->where('food_order_id', $foodOrderId);
            if ($hasAllocations) $query->orWhereHas('allocations',
                fn (Builder $share) => $share->where('food_order_id', $foodOrderId));
        });
    }

    private function assertApprover(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
    }

    private function assertCinema(Request $request, RefundRequest $refund): void
    {
        $cinemaId = AssignedCinema::id($request->user());
        abort_if($cinemaId && (int) $refund->cinema_id !== $cinemaId, 403);
    }

    private function assertFoodTarget(RefundRequest $refund): void
    {
        abort_unless($refund->food_order_id !== null && $refund->ticket_id === null, 422);
    }

    private function assertUndelivered(FoodOrder $food): void
    {
        $items = FoodOrderItem::where('food_order_id', $food->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($food->status !== 'completed' || $food->fulfilled_at !== null || $items->isEmpty()
            || FoodFulfillment::where('food_order_id', $food->id)->exists()) {
            throw ValidationException::withMessages(['refund' => 'Đơn đã giao hoặc thiếu chi tiết; cần đối soát thủ công.']);
        }
        foreach ($items as $item) {
            if ((int) $item->fulfilled_quantity > 0 || $item->fulfilled_at !== null
                || collect($item->components_snapshot ?? [])->contains(
                    fn ($component) => (int) ($component['fulfilled'] ?? 0) > 0)) {
                throw ValidationException::withMessages(['refund' => 'Đơn đã giao một phần; cần đối soát thủ công.']);
            }
        }
    }

    private function assertPayment(FoodOrder $food, Payment $payment): void
    {
        $captures = $this->paidCapturesForFood($food->id)
            ->orderBy('id')->lockForUpdate()->get(['id']);
        $shareCents = $this->allocations->refundableCents($payment, 'food', $food->id);
        $paidCents = MoneyAmount::toCents((string) $payment->amount);
        abort_unless($captures->count() === 1 && (int) $captures->first()->id === (int) $payment->id
            && $food->order_id !== null && $food->order?->cinema_id !== null
            && (int) $payment->order_id === (int) $food->order_id
            && $payment->status === 'paid'
            && ($shareCents !== null
                ? ($shareCents > 0 && $shareCents <= MoneyAmount::toCents((string) $food->total_price))
                : ((int) $payment->food_order_id === (int) $food->id
                    && $payment->ticket_id === null && $paidCents > 0
                    && $paidCents <= MoneyAmount::toCents((string) $food->total_price))), 422);
    }

    private function assertRefundAmount(RefundRequest $refund, Payment $payment): void
    {
        abort_unless((int) $refund->payment_id === (int) $payment->id
            && (int) $refund->order_id === (int) $payment->order_id
            && (int) $refund->cinema_id === (int) $payment->order?->cinema_id, 422);
        $reserved = RefundRequest::where('payment_id', $payment->id)
            ->whereIn('status', ['approved', 'succeeded'])->orderBy('id')
            ->lockForUpdate()->get(['amount'])->reduce(
                fn (int $sum, $item) => $sum + MoneyAmount::toCents((string) $item->amount), 0);
        $amount = MoneyAmount::toCents((string) $refund->amount);
        $paid = MoneyAmount::toCents((string) $payment->amount);
        $share = $this->allocations->refundableCents($payment, 'food', $refund->food_order_id);
        if ($amount <= 0 || $amount !== ($share ?? $paid)
            || $reserved + ($refund->status === 'pending' ? $amount : 0) > $paid
            || $reserved > $paid) {
            throw ValidationException::withMessages(['refund' => 'Số tiền hoàn không khớp khoản đã thu; cần đối soát.']);
        }
    }

    private function resolveSettledCancellationIssues(FoodOrder $food, int $actorId, string $reference): void
    {
        if (! Schema::hasTable('showtime_cancellation_issue_food_orders')
            || ! Schema::hasColumn('showtime_cancellation_issues', 'resolved_at')) return;

        $issueIds = DB::table('showtime_cancellation_issue_food_orders')
            ->where('food_order_id', $food->id)->pluck('issue_id');
        foreach ($issueIds as $issueId) {
            $issue = ShowtimeCancellationIssue::whereKey($issueId)->lockForUpdate()->first();
            if (! $issue || $issue->status !== 'open' || $issue->kind !== 'food_refund') continue;
            $foodIds = DB::table('showtime_cancellation_issue_food_orders')
                ->where('issue_id', $issue->id)->pluck('food_order_id');
            if ($foodIds->isEmpty()) continue;
            $allPaidBack = $foodIds->every(function ($id) {
                $captures = $this->paidCapturesForFood((int) $id)->get();
                if ($captures->count() !== 1) return false;
                $paid = $this->allocations->refundableCents($captures->first(), 'food', (int) $id)
                    ?? MoneyAmount::toCents((string) $captures->first()->amount);
                $settled = RefundRequest::settled()->where('food_order_id', $id)
                    ->where('payment_id', $captures->first()->id)->pluck('amount')
                    ->reduce(fn (int $sum, $amount) => $sum + MoneyAmount::toCents((string) $amount), 0);
                return $paid > 0 && $settled >= $paid;
            });
            if ($allPaidBack) {
                $issue->update(['status' => 'resolved', 'resolved_at' => now(),
                    'resolved_by' => $actorId, 'resolution_reference' => $reference,
                    'resolution_note' => 'Đã chi hoàn toàn bộ đơn bắp nước liên quan.']);
            }
        }
    }
}
