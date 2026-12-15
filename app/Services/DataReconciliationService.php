<?php

namespace App\Services;

use App\Support\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DataReconciliationService
{
    private const TABLES = ['orders', 'tickets', 'seats', 'rooms', 'showtimes', 'movies', 'cinemas', 'users', 'payments', 'invoices', 'food_orders'];

    public function report(): array
    {
        if (DB::getDriverName() === 'mysql') {
            $isolation = DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level;
            if (! in_array(strtoupper($isolation), ['REPEATABLE-READ', 'SERIALIZABLE'], true)) {
                throw new RuntimeException('Đối soát cần transaction isolation REPEATABLE READ hoặc SERIALIZABLE để có snapshot nhất quán.');
            }
        }

        return DB::transaction(fn () => $this->buildReport());
    }

    private function buildReport(): array
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Thiếu bảng {$table}; cần đối chiếu migration trước khi chạy báo cáo.");
            }
        }
        foreach (['tickets', 'food_orders', 'payments', 'invoices'] as $table) {
            if (! Schema::hasColumn($table, 'order_id')) {
                throw new RuntimeException("Thiếu {$table}.order_id; cần đối chiếu migration trước khi chạy báo cáo.");
            }
        }
        if (! Schema::hasColumn('payments', 'food_order_id')) {
            throw new RuntimeException('Thiếu payments.food_order_id; cần đối chiếu migration trước khi chạy báo cáo.');
        }

        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $invoiceCents = 0;
        $invoiceByOrder = [];
        DB::table('invoices')->select('id', 'order_id', 'total_amount')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$invoiceCents, &$invoiceByOrder): void {
                foreach ($rows as $row) {
                    $cents = MoneyAmount::toCents((string) $row->total_amount);
                    $invoiceCents += $cents;
                    if ($row->order_id !== null) {
                        $invoiceByOrder[$row->order_id] = ($invoiceByOrder[$row->order_id] ?? 0) + $cents;
                    }
                }
            });

        $paidCents = 0;
        $paidByOrder = [];
        DB::table('payments')->select('id', 'order_id', 'amount')->where('status', 'paid')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$paidCents, &$paidByOrder, &$invoiceByOrder): void {
                foreach ($rows as $row) {
                    $cents = MoneyAmount::toCents((string) $row->amount);
                    $paidCents += $cents;
                    if ($row->order_id !== null && array_key_exists($row->order_id, $invoiceByOrder)) {
                        $paidByOrder[$row->order_id] = ($paidByOrder[$row->order_id] ?? 0) + $cents;
                    }
                }
            });

        ksort($invoiceByOrder, SORT_NUMERIC);
        $mismatches = [];
        $withoutPaid = [];
        $withinOneCent = [];
        foreach ($invoiceByOrder as $orderId => $invoiced) {
            if (! array_key_exists($orderId, $paidByOrder)) {
                $withoutPaid[] = (int) $orderId;
                continue;
            }

            $difference = $invoiced - $paidByOrder[$orderId];
            if (abs($difference) > 1) {
                $mismatches[] = [
                    'order_id' => (int) $orderId,
                    'invoice_cents' => $invoiced,
                    'paid_cents' => $paidByOrder[$orderId],
                    'difference_cents' => $difference,
                ];
            } elseif ($difference !== 0) {
                $withinOneCent[] = (int) $orderId;
            }
        }

        return [
            'driver' => DB::getDriverName(),
            'counts' => $counts,
            'amounts' => [
                'paid_total_cents' => $paidCents,
                'paid_total' => MoneyAmount::fromCents($paidCents),
                'invoice_total_cents' => $invoiceCents,
                'invoice_total' => MoneyAmount::fromCents($invoiceCents),
            ],
            'issues' => [
                'tickets_without_order' => $this->nullReference('tickets', 'order_id'),
                'food_orders_without_order' => $this->nullReference('food_orders', 'order_id'),
                'payments_without_order' => $this->nullReference('payments', 'order_id'),
                'invoices_without_order' => $this->nullReference('invoices', 'order_id'),
                'tickets_missing_seat' => $this->missingReference('tickets', 'seat_id', 'seats'),
                'tickets_missing_showtime' => $this->missingReference('tickets', 'showtime_id', 'showtimes'),
                'tickets_missing_user' => $this->missingReference('tickets', 'user_id', 'users'),
                'tickets_missing_order' => $this->missingReference('tickets', 'order_id', 'orders'),
                'seats_missing_room' => $this->missingReference('seats', 'room_id', 'rooms'),
                'rooms_missing_cinema' => $this->missingReference('rooms', 'cinema_id', 'cinemas'),
                'showtimes_missing_room' => $this->missingReference('showtimes', 'room_id', 'rooms'),
                'showtimes_missing_movie' => $this->missingReference('showtimes', 'movie_id', 'movies'),
                'food_orders_missing_ticket' => $this->missingReference('food_orders', 'ticket_id', 'tickets'),
                'food_orders_without_cinema_anchor' => $this->unanchoredFoodOrders(),
                'food_orders_missing_order' => $this->missingReference('food_orders', 'order_id', 'orders'),
                'food_orders_missing_user' => $this->missingReference('food_orders', 'user_id', 'users'),
                'payments_missing_ticket' => $this->missingReference('payments', 'ticket_id', 'tickets'),
                'payments_missing_food_order' => $this->missingReference('payments', 'food_order_id', 'food_orders'),
                'payments_missing_order' => $this->missingReference('payments', 'order_id', 'orders'),
                'invoices_missing_ticket' => $this->missingReference('invoices', 'ticket_id', 'tickets'),
                'invoices_missing_order' => $this->missingReference('invoices', 'order_id', 'orders'),
                'invoices_missing_user' => $this->missingReference('invoices', 'user_id', 'users'),
                'orders_missing_user' => $this->missingReference('orders', 'user_id', 'users'),
                'orders_missing_cinema' => $this->missingReference('orders', 'cinema_id', 'cinemas'),
                'invoice_paid_mismatches' => $mismatches,
                'invoice_without_paid_payment' => $withoutPaid,
                'invoice_paid_within_one_cent' => $withinOneCent,
            ],
            'engines' => $this->engines(),
        ];
    }

    private function nullReference(string $table, string $column): array
    {
        $query = DB::table($table)->whereNull($column);

        return [
            'count' => (clone $query)->count(),
            'ids' => (clone $query)->orderBy('id')->limit(100)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    private function missingReference(string $table, string $column, string $target): array
    {
        $query = DB::table("{$table} as source")
            ->leftJoin("{$target} as target", "source.{$column}", '=', 'target.id')
            ->whereNotNull("source.{$column}")
            ->whereNull('target.id');

        return [
            'count' => (clone $query)->count(),
            'ids' => (clone $query)->orderBy('source.id')->limit(100)->pluck('source.id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    private function unanchoredFoodOrders(): array
    {
        $query = DB::table('food_orders')->whereNull('order_id')->whereNull('ticket_id');

        return [
            'count' => (clone $query)->count(),
            'ids' => (clone $query)->orderBy('id')->limit(100)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    private function engines(): array
    {
        if (DB::getDriverName() !== 'mysql') {
            return [];
        }

        return DB::table('information_schema.TABLES')
            ->select('TABLE_NAME', 'ENGINE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', array_merge(self::TABLES, ['refund_requests', 'cashier_shifts']))
            ->get()
            ->mapWithKeys(fn ($row) => [$row->TABLE_NAME => $row->ENGINE])
            ->all();
    }
}
