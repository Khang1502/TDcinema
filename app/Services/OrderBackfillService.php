<?php

namespace App\Services;

use App\Models\FoodOrder;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Support\MoneyAmount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderBackfillService
{
    public function run(bool $dryRun = true): array
    {
        $summary = [
            'unlinked_tickets' => Ticket::whereNull('order_id')->count(),
            'unlinked_food_orders' => FoodOrder::whereNull('order_id')->count(),
            'unlinked_payments' => Payment::whereNull('order_id')->count(),
            'unlinked_invoices' => Invoice::whereNull('order_id')->count(),
            'paid_amount_before' => MoneyAmount::fromCents($this->paidTotalCents()),
            'orders_created' => 0,
        ];

        if ($dryRun) {
            return ['mode' => 'dry-run', 'preview' => 'counts-only'] + $summary;
        }

        $summary['amount_mismatches'] = 0;

        return DB::transaction(function () use ($summary) {
            while ($first = Ticket::with('showtime.room')->whereNull('order_id')->orderBy('id')->first()) {
                $query = Ticket::with('showtime.room')->whereNull('order_id')
                    ->where('showtime_id', $first->showtime_id);
                if (filled($first->qr_code)) {
                    $query->where('qr_code', $first->qr_code);
                } else {
                    $query->whereKey($first->id);
                }
                $tickets = $query->orderBy('id')->lockForUpdate()->get();
                $ticketIds = $tickets->modelKeys();
                if ($tickets->pluck('user_id')->unique()->count() > 1) {
                    throw new RuntimeException("Mã vé cũ gắn nhiều khách hàng: {$first->id}.");
                }

                $foodOrders = FoodOrder::whereNull('order_id')->whereIn('ticket_id', $ticketIds)
                    ->orderBy('id')->lockForUpdate()->get();
                $foodCodes = $foodOrders->pluck('pickup_code')->filter()->unique();
                if ($foodCodes->count() > 1) {
                    throw new RuntimeException("Lượt vé cũ có nhiều mã nhận đồ: {$first->id}; cần đối soát thủ công.");
                }
                $foodIds = $foodOrders->modelKeys();
                $payments = Payment::whereNull('order_id')->where(function ($query) use ($ticketIds, $foodIds) {
                    $query->whereIn('ticket_id', $ticketIds)->orWhereIn('food_order_id', $foodIds);
                })->orderBy('id')->lockForUpdate()->get();
                $invoices = Invoice::whereNull('order_id')->whereIn('ticket_id', $ticketIds)
                    ->orderBy('id')->lockForUpdate()->get();
                if ($invoices->count() > 1) {
                    throw new RuntimeException("Lượt vé cũ có nhiều hóa đơn: {$first->id}; cần đối soát thủ công.");
                }

                $paidPayments = $payments->where('status', 'paid');
                $paidCents = $this->sumCents($paidPayments, 'amount');
                $amountCents = $invoices->first()
                    ? MoneyAmount::toCents((string) $invoices->first()->total_amount)
                    : ($paidCents > 0 ? $paidCents : $this->sumCents($tickets, 'price') + $this->sumCents($foodOrders, 'total_price'));
                if ($invoices->isNotEmpty() && abs($amountCents - $paidCents) > 1 && $paidPayments->isNotEmpty()) {
                    $summary['amount_mismatches']++;
                }

                $order = Order::create([
                    'user_id' => $first->user_id,
                    'sold_by' => $first->sold_by,
                    'cinema_id' => $first->showtime?->room?->cinema_id,
                    'source' => $first->sales_channel === 'counter' ? 'counter' : 'online',
                    'status' => $this->status($payments), 'total_amount' => MoneyAmount::fromCents($amountCents),
                    'paid_at' => $payments->firstWhere('status', 'paid')?->paid_at,
                    'legacy_ticket_code' => $first->qr_code,
                    'legacy_food_code' => $foodCodes->first(),
                ]);
                Ticket::whereIn('id', $ticketIds)->update(['order_id' => $order->id, 'qr_code' => $order->qr_token]);
                FoodOrder::whereIn('id', $foodIds)->update(['order_id' => $order->id, 'pickup_code' => $order->qr_token]);
                Payment::whereIn('id', $payments->modelKeys())->update(['order_id' => $order->id]);
                Invoice::whereIn('id', $invoices->modelKeys())->update(['order_id' => $order->id]);
                $summary['orders_created']++;
            }

            while ($food = FoodOrder::with('seller')->whereNull('order_id')->orderBy('id')->first()) {
                $payments = Payment::whereNull('order_id')->where('food_order_id', $food->id)
                    ->orderBy('id')->lockForUpdate()->get();
                $paidCents = $this->sumCents($payments->where('status', 'paid'), 'amount');
                $order = Order::create([
                    'user_id' => $food->user_id,
                    'sold_by' => $food->sold_by,
                    'cinema_id' => $food->seller?->cinema_id,
                    'source' => $food->sold_by ? 'counter' : 'online',
                    'status' => $this->status($payments),
                    'total_amount' => MoneyAmount::fromCents($paidCents > 0 ? $paidCents : MoneyAmount::toCents((string) $food->total_price)),
                    'paid_at' => $payments->firstWhere('status', 'paid')?->paid_at,
                    'legacy_food_code' => $food->pickup_code,
                ]);
                $food->update(['order_id' => $order->id, 'pickup_code' => $order->qr_token]);
                Payment::whereIn('id', $payments->modelKeys())->update(['order_id' => $order->id]);
                $summary['orders_created']++;
            }

            $summary['paid_amount_after'] = MoneyAmount::fromCents($this->paidTotalCents());
            if ($summary['paid_amount_before'] !== $summary['paid_amount_after']) {
                throw new RuntimeException('Tổng tiền đã thanh toán thay đổi trong quá trình chuyển dữ liệu.');
            }
            $summary['orphan_payments'] = Payment::whereNull('order_id')->count();
            $summary['orphan_invoices'] = Invoice::whereNull('order_id')->count();

            return ['mode' => 'write'] + $summary;
        });
    }

    private function status(Collection $payments): string
    {
        if ($payments->contains('status', 'paid')) return 'paid';
        if ($payments->contains('status', 'refunded')) return 'refunded';

        return 'pending';
    }

    private function paidTotalCents(): int
    {
        $total = 0;
        foreach (Payment::where('status', 'paid')->select('id', 'amount')->lazyById(500) as $payment) {
            $total += MoneyAmount::toCents((string) $payment->amount);
        }

        return $total;
    }

    private function sumCents(iterable $rows, string $column): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total += MoneyAmount::toCents((string) $row->{$column});
        }

        return $total;
    }
}
