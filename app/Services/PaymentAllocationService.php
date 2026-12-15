<?php

namespace App\Services;

use App\Models\{FoodOrder, Payment, PaymentAllocation, RefundRequest, Ticket, User};
use App\Support\{AssignedCinema, MoneyAmount};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PaymentAllocationService
{
    public function refundableCents(Payment $payment, string $kind, int $targetId): ?int
    {
        if (! Schema::hasTable('payment_allocations')) return null;
        $allocations = PaymentAllocation::where('payment_id', $payment->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($allocations->isEmpty()) return null;
        if ($payment->status !== 'paid' || $payment->order_id === null
            || $payment->order?->cinema_id === null
            || ! in_array($kind, ['ticket', 'food'], true)) {
            throw ValidationException::withMessages(['refund' => 'Khoản phân bổ không đủ căn cứ để hoàn tiền.']);
        }

        $sum = 0;
        $share = null;
        $seen = [];
        $paid = MoneyAmount::toCents((string) $payment->amount);
        foreach ($allocations as $allocation) {
            $lineKind = $allocation->ticket_id !== null ? 'ticket' : 'food';
            $lineId = (int) ($allocation->ticket_id ?? $allocation->food_order_id);
            $key = $lineKind.':'.$lineId;
            $amount = MoneyAmount::toCents((string) $allocation->amount);
            $target = $lineKind === 'ticket'
                ? Ticket::with('showtime.room')->whereKey($lineId)->first()
                : FoodOrder::with('order', 'ticket.showtime.room')->whereKey($lineId)->first();
            $targetCinema = $lineKind === 'ticket'
                ? $target?->showtime?->room?->cinema_id : $target?->order?->cinema_id;
            $price = $lineKind === 'ticket' ? $target?->price : $target?->total_price;
            if (($allocation->ticket_id === null) === ($allocation->food_order_id === null)
                || $lineId <= 0 || isset($seen[$key]) || $amount <= 0
                || $target === null || (int) $target->order_id !== (int) $payment->order_id
                || (int) $targetCinema !== (int) $payment->order->cinema_id
                || $amount > MoneyAmount::toCents((string) $price)
                || ! $allocation->allocated_by || ! trim((string) $allocation->evidence_reference)
                || ! trim((string) $allocation->evidence_note)
                || $sum > $paid - $amount) {
                throw ValidationException::withMessages(['refund' => 'Chứng từ phân bổ không còn khớp khoản thu; cần đối soát.']);
            }
            $seen[$key] = true;
            $sum += $amount;
            if ($lineKind === $kind && $lineId === $targetId) $share = $amount;
        }
        if ($sum !== $paid || $share === null) {
            throw ValidationException::withMessages(['refund' => 'Không có phần tiền hợp lệ của vé hoặc bắp nước này.']);
        }

        return $share;
    }

    public function allocate(int $paymentId, array $lines, User $actor,
        string $reference, string $note): Collection
    {
        abort_unless(in_array($actor->role, ['admin', 'manager'], true), 403);
        if (! Schema::hasTable('payment_allocations')) {
            throw ValidationException::withMessages(['allocation' => 'Cần cập nhật cấu trúc sổ phân bổ trước khi thao tác.']);
        }
        $reference = trim($reference);
        $note = trim($note);
        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 120
            || mb_strlen($note) < 10 || mb_strlen($note) > 500 || $lines === []) {
            throw ValidationException::withMessages(['allocation' => 'Cần mã chứng từ, diễn giải và các dòng phân bổ hợp lệ.']);
        }

        return DB::transaction(function () use ($paymentId, $lines, $actor, $reference, $note) {
            $payment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            AssignedCinema::payment($actor, $payment);
            if ($payment->status !== 'paid' || $payment->order_id === null
                || $payment->order?->cinema_id === null
                || $payment->allocations()->exists()
                || RefundRequest::where('payment_id', $payment->id)->exists()) {
                throw ValidationException::withMessages(['allocation' => 'Khoản thu đã có phân bổ, hoàn tiền hoặc thiếu căn cứ rạp/đơn.']);
            }

            $paidCents = MoneyAmount::toCents((string) $payment->amount);
            if ($paidCents <= 0) {
                throw ValidationException::withMessages(['allocation' => 'Khoản thu phải lớn hơn 0 đ.']);
            }
            $normalized = [];
            $seen = [];
            $sum = 0;
            foreach ($lines as $line) {
                if (! is_array($line) || ! in_array($line['kind'] ?? null, ['ticket', 'food'], true)
                    || ! filter_var($line['target_id'] ?? null, FILTER_VALIDATE_INT)
                    || ! is_scalar($line['amount'] ?? null)) {
                    throw ValidationException::withMessages(['allocation' => 'Dòng phân bổ không hợp lệ.']);
                }
                $kind = $line['kind'];
                $id = (int) $line['target_id'];
                $key = $kind.':'.$id;
                if ($id <= 0 || isset($seen[$key])) {
                    throw ValidationException::withMessages(['allocation' => 'Mỗi vé hoặc đơn bắp nước chỉ được phân bổ một lần.']);
                }
                $seen[$key] = true;
                try {
                    $cents = MoneyAmount::toCents((string) $line['amount']);
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages(['allocation' => 'Số tiền phân bổ không hợp lệ.']);
                }
                if ($cents <= 0 || $cents > $paidCents || $sum > $paidCents - $cents) {
                    throw ValidationException::withMessages(['allocation' => 'Phân bổ phải dương và không vượt khoản đã thu.']);
                }
                $sum += $cents;
                $normalized[] = ['kind' => $kind, 'target_id' => $id, 'cents' => $cents];
            }
            if ($sum !== $paidCents) {
                throw ValidationException::withMessages(['allocation' => 'Tổng phân bổ phải bằng đúng số tiền đã thu.']);
            }

            if (($payment->ticket_id !== null && ! collect($normalized)->contains(
                fn (array $line) => $line['kind'] === 'ticket' && $line['target_id'] === (int) $payment->ticket_id))
                || ($payment->food_order_id !== null && ! collect($normalized)->contains(
                    fn (array $line) => $line['kind'] === 'food' && $line['target_id'] === (int) $payment->food_order_id))) {
                throw ValidationException::withMessages(['allocation' => 'Đích gốc của khoản thu không nằm trong các dòng phân bổ.']);
            }

            $normalized = collect($normalized)->sortBy([
                ['kind', 'asc'], ['target_id', 'asc'],
            ])->values();
            foreach ($normalized as $line) {
                $kind = $line['kind'];
                $id = $line['target_id'];
                $target = $kind === 'ticket'
                    ? Ticket::with('showtime.room')->whereKey($id)->lockForUpdate()->firstOrFail()
                    : FoodOrder::with('order', 'ticket.showtime.room')->whereKey($id)->lockForUpdate()->firstOrFail();
                $targetCinema = $kind === 'ticket'
                    ? $target->showtime?->room?->cinema_id : $target->order?->cinema_id;
                $price = $kind === 'ticket' ? $target->price : $target->total_price;
                $otherPaid = Payment::where('status', 'paid')->whereKeyNot($payment->id)
                    ->where($kind === 'ticket' ? 'ticket_id' : 'food_order_id', $id)->exists();
                $otherAllocated = PaymentAllocation::where($kind === 'ticket' ? 'ticket_id' : 'food_order_id', $id)->exists();
                $priorRefund = RefundRequest::where($kind === 'ticket' ? 'ticket_id' : 'food_order_id', $id)->exists();
                if ((int) $target->order_id !== (int) $payment->order_id
                    || (int) $targetCinema !== (int) $payment->order->cinema_id
                    || ($kind === 'food' && $target->ticket_id !== null
                        && ((int) $target->ticket?->order_id !== (int) $payment->order_id
                            || (int) $target->ticket?->showtime?->room?->cinema_id !== (int) $targetCinema))
                    || $line['cents'] > MoneyAmount::toCents((string) $price)
                    || $otherPaid || $otherAllocated || $priorRefund) {
                    throw ValidationException::withMessages(['allocation' => 'Vé hoặc bắp nước không khớp khoản thu; cần đối chiếu chứng từ gốc.']);
                }
            }

            return $normalized->map(fn (array $line) => PaymentAllocation::create([
                'payment_id' => $payment->id,
                'ticket_id' => $line['kind'] === 'ticket' ? $line['target_id'] : null,
                'food_order_id' => $line['kind'] === 'food' ? $line['target_id'] : null,
                'amount' => MoneyAmount::fromCents($line['cents']),
                'allocated_by' => $actor->id,
                'evidence_reference' => $reference,
                'evidence_note' => $note,
                'allocated_at' => now(),
            ]));
        }, 3);
    }
}
