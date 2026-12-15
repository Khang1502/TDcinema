<?php

namespace App\Services;

use App\Models\Cinema;
use App\Models\Movie;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RevenueReportService
{
    public const METHODS = ['cash' => 'Tiền mặt', 'bank_transfer' => 'Chuyển khoản', 'complimentary' => 'Đơn 0 đ (ưu đãi)', 'momo' => 'MoMo', 'vnpay' => 'VNPay'];
    public const STATUSES = ['paid' => 'Đã thanh toán', 'refunded' => 'Đã hoàn tiền', 'refund' => 'Khoản hoàn đã chi', 'failed' => 'Thất bại'];

    public function payments(array $filters): Builder
    {
        $receipts = DB::table('payments')->select('payments.id', 'payments.ticket_id', 'payments.food_order_id');
        // A legacy capture larger than its anchor ticket and shared by the order
        // has no defensible per-movie amount until a manager records evidence.
        $receipts->whereNotIn('payments.id', $this->unallocatedSharedCaptureIds());
        if (Schema::hasColumn('payments', 'order_id')) {
            $receipts->addSelect('payments.order_id');
        } else {
            $receipts->selectRaw('NULL as order_id');
        }
        $receipts->addSelect('payments.amount', 'payments.method', 'payments.status', 'payments.paid_at', 'payments.created_at');
        if (Schema::hasTable('payment_allocations')) {
            $receipts->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('payment_allocations')
                ->whereColumn('payment_allocations.payment_id', 'payments.id'));
            $allocatedTickets = DB::table('payment_allocations')
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->whereNotNull('payment_allocations.ticket_id')
                ->select('payments.id', 'payment_allocations.ticket_id')
                ->selectRaw('NULL as food_order_id');
            Schema::hasColumn('payments', 'order_id')
                ? $allocatedTickets->addSelect('payments.order_id')
                : $allocatedTickets->selectRaw('NULL as order_id');
            $allocatedTickets->addSelect('payment_allocations.amount',
                    'payments.method', 'payments.status', 'payments.paid_at', 'payments.created_at');
            $receipts->unionAll($allocatedTickets);
        }
        $source = $receipts;
        if (Schema::hasTable('refund_requests') && Schema::hasColumn('refund_requests', 'settled_at')) {
            $refunds = DB::table('refund_requests')
                ->join('payments as original', 'original.id', '=', 'refund_requests.payment_id')
                ->where('refund_requests.status', 'succeeded')->where('original.status', 'paid')
                ->whereNotNull('refund_requests.settled_at')->whereNotNull('refund_requests.settled_by')
                ->whereNotNull('refund_requests.settlement_reference')
                ->where('refund_requests.settlement_reference', '<>', '')
                ->selectRaw("-refund_requests.id as id, refund_requests.ticket_id, NULL as food_order_id,
                    refund_requests.order_id, refund_requests.amount, original.method, 'refund' as status,
                    refund_requests.settled_at as paid_at, refund_requests.settled_at as created_at");
            $source->unionAll($refunds);
        }

        return $this->scope(DB::query()->fromSub($source, 'payments')
            ->join('tickets', 'tickets.id', '=', 'payments.ticket_id')
            ->leftJoin('showtimes', 'showtimes.id', '=', 'tickets.showtime_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'showtimes.room_id'), $filters)
            ->leftJoin('movies', 'movies.id', '=', 'showtimes.movie_id')
            ->leftJoin('cinemas', 'cinemas.id', '=', 'rooms.cinema_id')
            ->whereBetween(DB::raw('COALESCE(payments.paid_at, payments.created_at)'), [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59']);
    }

    private function scope(Builder $query, array $filters): Builder
    {
        return $query->when($filters['movie_id'], fn ($q, $id) => $q->where('showtimes.movie_id', $id))
            ->when($filters['cinema_id'], fn ($q, $id) => $q->where('rooms.cinema_id', $id));
    }

    private function unallocatedSharedCaptureIds(): Builder
    {
        $ids = DB::table('payments as candidate')
            ->join('tickets as anchor', 'anchor.id', '=', 'candidate.ticket_id')
            ->whereIn('candidate.status', ['paid', 'refunded'])
            ->where(function (Builder $query) {
                $query->whereNotNull('candidate.food_order_id');
                if (Schema::hasColumn('payments', 'order_id')) {
                    $query->orWhere(fn (Builder $shared) => $shared
                        ->whereNotNull('candidate.order_id')
                        ->where(fn (Builder $amount) => $amount
                            ->whereColumn('candidate.amount', '>', 'anchor.price')
                            ->orWhereNotExists(fn (Builder $other) => $other->selectRaw('1')
                                ->from('payments as other_payment')
                                ->leftJoin('tickets as other_ticket', 'other_ticket.id', '=', 'other_payment.ticket_id')
                                ->whereColumn('other_payment.id', '<>', 'candidate.id')
                                ->whereIn('other_payment.status', ['paid', 'refunded'])
                                ->where(fn (Builder $sameOrder) => $sameOrder
                                    ->whereColumn('other_payment.order_id', 'candidate.order_id')
                                    ->orWhereColumn('other_ticket.order_id', 'candidate.order_id'))))
                        ->where(fn (Builder $targets) => $targets
                            ->whereExists(fn (Builder $food) => $food->selectRaw('1')
                                ->from('food_orders')->whereColumn('food_orders.order_id', 'candidate.order_id'))
                            ->orWhereExists(fn (Builder $tickets) => $tickets->selectRaw('1')
                                ->from('tickets as another')->whereColumn('another.order_id', 'candidate.order_id')
                                ->whereColumn('another.id', '<>', 'candidate.ticket_id'))));
                }
            });
        if (Schema::hasTable('payment_allocations')) {
            $ids->whereNotExists(fn (Builder $lines) => $lines->selectRaw('1')
                ->from('payment_allocations')->whereColumn('payment_allocations.payment_id', 'candidate.id'));
        }

        return $ids->select('candidate.id');
    }

    public function unallocatedSharedPayments(array $filters): Builder
    {
        $query = DB::table('payments')
            ->whereIn('payments.id', $this->unallocatedSharedCaptureIds())
            ->leftJoin('tickets as anchor', 'anchor.id', '=', 'payments.ticket_id')
            ->leftJoin('showtimes as anchor_showtime', 'anchor_showtime.id', '=', 'anchor.showtime_id')
            ->leftJoin('rooms as anchor_room', 'anchor_room.id', '=', 'anchor_showtime.room_id');
        $hasOrders = Schema::hasTable('orders') && Schema::hasColumn('payments', 'order_id');
        if ($hasOrders) $query->leftJoin('orders as source_order', 'source_order.id', '=', 'payments.order_id');
        if ($filters['cinema_id']) {
            $cinema = $hasOrders ? 'COALESCE(source_order.cinema_id, anchor_room.cinema_id)' : 'anchor_room.cinema_id';
            $query->whereRaw($cinema.' = ?', [$filters['cinema_id']]);
        }
        // The anchor movie is not proof that the entire capture belongs to it.
        if ($filters['movie_id']) $query->whereRaw('1 = 0');

        return $query->whereBetween(DB::raw('COALESCE(payments.paid_at, payments.created_at)'),
            [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59']);
    }

    private function metrics(): string
    {
        // Legacy refunded payments contain both their original receipt and refund.
        // Settled refunds are separate rows dated when money was paid back.
        return "COUNT(DISTINCT payments.id) as transactions,
            COALESCE(SUM(CASE WHEN payments.status IN ('paid','refunded') THEN payments.amount ELSE 0 END),0) as received,
            COALESCE(SUM(CASE WHEN payments.status IN ('refunded','refund') THEN payments.amount ELSE 0 END),0) as refunded,
            COALESCE(SUM(CASE WHEN payments.status = 'paid' THEN payments.amount WHEN payments.status = 'refund' THEN -payments.amount ELSE 0 END),0) as revenue,
            COUNT(DISTINCT CASE WHEN payments.status IN ('paid','refunded','refund') THEN tickets.id END) as settled_tickets,
            COUNT(DISTINCT CASE WHEN payments.status = 'paid' AND tickets.status IN ('confirmed','used','no_show') THEN tickets.id END) as sold_tickets,
            COUNT(DISTINCT CASE WHEN payments.status = 'paid' AND tickets.status = 'used' THEN tickets.id END) as used_tickets,
            COUNT(DISTINCT CASE WHEN payments.status = 'paid' THEN payments.id END) as paid_transactions,
            COUNT(DISTINCT CASE WHEN payments.status IN ('refunded','refund') THEN payments.id END) as refunded_transactions,
            COUNT(DISTINCT CASE WHEN payments.status = 'failed' THEN payments.id END) as failed_transactions";
    }

    public function build(array $filters): array
    {
        $base = $this->payments($filters);
        $summary = (array) (clone $base)->selectRaw($this->metrics())->first();
        foreach ($summary as $key => $value) $summary[$key] = (float) ($value ?? 0);

        // Operational counts use the date the ticket was booked, rather than the payment date.
        $bookings = $this->scope(DB::table('tickets')
            ->leftJoin('showtimes', 'showtimes.id', '=', 'tickets.showtime_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'showtimes.room_id'), $filters)
            ->whereBetween(DB::raw('COALESCE(tickets.booked_at, tickets.created_at)'), [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->selectRaw("COUNT(*) as booked_tickets, SUM(CASE WHEN tickets.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_tickets, SUM(CASE WHEN tickets.status = 'no_show' THEN 1 ELSE 0 END) as no_show_tickets, SUM(CASE WHEN tickets.status = 'pending' THEN 1 ELSE 0 END) as pending_tickets")->first();
        foreach ((array) $bookings as $key => $value) $summary[$key] = (int) ($value ?? 0);

        // Use a semi-join: multiple payment attempts must not multiply a combo order.
        $settledIds = (clone $base)->whereIn('payments.status', ['paid', 'refunded'])->select('tickets.id');
        $food = DB::table('food_orders')->where('status', 'completed')->whereIn('ticket_id', $settledIds)
            ->selectRaw('COUNT(*) as combo_orders, COALESCE(SUM(total_price),0) as combo_value')->first();
        $summary += (array) $food;

        // Food payments, including combos sold with online/counter tickets, are separate from ticket revenue.
        $standaloneFood = $this->standaloneFoodPayments($filters);
        $summary['food_orders'] = (clone $standaloneFood)->where('payments.status', 'paid')->count();
        $foodAmounts = (clone $standaloneFood)->selectRaw("COALESCE(SUM(CASE WHEN payments.status IN ('paid','refunded') THEN payments.amount ELSE 0 END),0) as received,
            COALESCE(SUM(CASE WHEN payments.status IN ('refunded','refund') THEN payments.amount ELSE 0 END),0) as refunded")->first();
        $summary['food_received'] = (float) $foodAmounts->received;
        $summary['food_refunded'] = (float) $foodAmounts->refunded;
        $summary['food_revenue'] = $summary['food_received'] - $summary['food_refunded'];
        $summary['total_revenue'] = $summary['revenue'] + $summary['food_revenue'];
        $unallocated = $this->unallocatedSharedPayments($filters)
            ->selectRaw("COUNT(*) as captures,
                COALESCE(SUM(CASE WHEN payments.status IN ('paid','refunded') THEN payments.amount ELSE 0 END),0) as received,
                COALESCE(SUM(CASE WHEN payments.status = 'refunded' THEN payments.amount ELSE 0 END),0) as refunded")
            ->first();
        $summary['unallocated_captures'] = (int) $unallocated->captures;
        $summary['unallocated_received'] = (float) $unallocated->received;
        $summary['unallocated_refunded'] = (float) $unallocated->refunded;
        $summary['unallocated_revenue'] = $summary['unallocated_received'] - $summary['unallocated_refunded'];
        $foodMetrics = "COALESCE(SUM(CASE WHEN payments.status IN ('paid','refunded') THEN payments.amount ELSE 0 END),0) as received,
            COALESCE(SUM(CASE WHEN payments.status IN ('refunded','refund') THEN payments.amount ELSE 0 END),0) as refunded,
            COALESCE(SUM(CASE WHEN payments.status = 'paid' THEN payments.amount WHEN payments.status = 'refund' THEN -payments.amount ELSE 0 END),0) as revenue,
            COUNT(DISTINCT CASE WHEN payments.status = 'paid' THEN payments.id END) as paid_transactions,
            COUNT(DISTINCT CASE WHEN payments.status IN ('refunded','refund') THEN payments.id END) as refunded_transactions";
        $foodDaily = (clone $standaloneFood)
            ->selectRaw('DATE(COALESCE(payments.paid_at,payments.created_at)) as date, '.$foodMetrics)
            ->groupBy('date')->orderBy('date')->get();
        $foodMethods = (clone $standaloneFood)->select('payments.method')
            ->selectRaw($foodMetrics)->groupBy('payments.method')->orderByDesc('revenue')->get();
        $foodCinemaColumn = Schema::hasColumn('payments', 'order_id') && Schema::hasTable('orders')
            ? 'COALESCE(orders.cinema_id, food_rooms.cinema_id, sellers.cinema_id)'
            : 'COALESCE(food_rooms.cinema_id, sellers.cinema_id)';
        $foodCinemas = (clone $standaloneFood)->selectRaw($foodCinemaColumn.' as id, '.$foodMetrics)
            ->groupByRaw($foodCinemaColumn)->orderByDesc('revenue')->get();
        $foodCinemaNames = Cinema::whereIn('id', $foodCinemas->pluck('id')->filter())
            ->pluck('name', 'id');
        $foodCinemas->each(fn ($row) => $row->name = $foodCinemaNames[$row->id] ?? 'Chưa xác định rạp');

        $movieStats = (clone $base)->select('showtimes.movie_id as id')->selectRaw($this->metrics())->groupBy('showtimes.movie_id')->get()->keyBy('id');
        $cinemaStats = (clone $base)->select('rooms.cinema_id as id')->selectRaw($this->metrics())->groupBy('rooms.cinema_id')->get()->keyBy('id');
        $empty = array_fill_keys(['received', 'refunded', 'revenue', 'sold_tickets', 'used_tickets', 'settled_tickets', 'transactions'], 0);
        $movies = Movie::when($filters['movie_id'], fn ($q, $id) => $q->whereKey($id))->get(['id','title','status'])->map(fn ($movie) => array_merge($empty, $movie->toArray(), (array) ($movieStats[$movie->id] ?? [])));
        $cinemas = Cinema::when($filters['cinema_id'], fn ($q, $id) => $q->whereKey($id))->get(['id','name','city','status'])->map(fn ($cinema) => array_merge($empty, $cinema->toArray(), (array) ($cinemaStats[$cinema->id] ?? [])));
        // Preserve unassigned historical revenue in the totals, if a relation is missing.
        if (isset($movieStats[''])) $movies->push(array_merge($empty, (array) $movieStats[''], ['id'=>null,'title'=>'Phim không còn thông tin','status'=>'inactive']));
        if (isset($cinemaStats[''])) $cinemas->push(array_merge($empty, (array) $cinemaStats[''], ['id'=>null,'name'=>'Rạp không còn thông tin','city'=>'','status'=>'inactive']));
        if (! $filters['cinema_id'] && $foodCinemas->contains(fn ($foodCinema) => $foodCinema->id === null)
            && ! $cinemas->contains(fn ($cinema) => $cinema['id'] === null)) {
            $cinemas->push(array_merge($empty, ['id' => null, 'name' => 'Chưa xác định rạp',
                'city' => '', 'status' => 'inactive']));
        }
        $movies = $movies->sortBy([['revenue','desc'], ['received','desc'], ['title','asc']])->values();
        $cinemas = $cinemas->sortBy([['revenue','desc'], ['received','desc'], ['name','asc']])->values();
        $daily = (clone $base)->selectRaw('DATE(COALESCE(payments.paid_at,payments.created_at)) as date, '.$this->metrics())
            ->groupBy('date')->orderBy('date')->get();
        $methods = (clone $base)->select('payments.method')->selectRaw($this->metrics())->groupBy('payments.method')->orderByDesc('revenue')->get();
        $matrix = (clone $base)->select('showtimes.movie_id','rooms.cinema_id','movies.title','cinemas.name')
            ->selectRaw($this->metrics())->groupBy('showtimes.movie_id','rooms.cinema_id','movies.title','cinemas.name')->orderByDesc('revenue')->get();

        return compact('summary', 'movies', 'cinemas', 'daily', 'methods', 'matrix',
            'foodDaily', 'foodMethods', 'foodCinemas');
    }

    public function standaloneFoodPayments(array $filters): Builder
    {
        $hasSharedOrders = Schema::hasColumn('payments', 'order_id') && Schema::hasTable('orders');
        $receipts = DB::table('payments')->select('payments.id', 'payments.ticket_id', 'payments.food_order_id');
        $hasSharedOrders ? $receipts->addSelect('payments.order_id') : $receipts->selectRaw('NULL as order_id');
        $receipts->addSelect('payments.amount', 'payments.method', 'payments.status', 'payments.paid_at', 'payments.created_at');
        if (Schema::hasTable('payment_allocations')) {
            $receipts->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('payment_allocations')
                ->whereColumn('payment_allocations.payment_id', 'payments.id'));
            $allocatedFood = DB::table('payment_allocations')
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->whereNotNull('payment_allocations.food_order_id')
                ->select('payments.id')
                ->selectRaw('NULL as ticket_id')
                ->addSelect('payment_allocations.food_order_id');
            $hasSharedOrders ? $allocatedFood->addSelect('payments.order_id')
                : $allocatedFood->selectRaw('NULL as order_id');
            $allocatedFood->addSelect('payment_allocations.amount', 'payments.method', 'payments.status',
                    'payments.paid_at', 'payments.created_at');
            $receipts->unionAll($allocatedFood);
        }
        if (Schema::hasTable('refund_requests') && Schema::hasColumn('refund_requests', 'food_order_id')
            && Schema::hasColumn('refund_requests', 'settled_at')) {
            $refunds = DB::table('refund_requests')
                ->join('payments as original', 'original.id', '=', 'refund_requests.payment_id')
                ->whereNotNull('refund_requests.food_order_id')
                ->where('refund_requests.status', 'succeeded')->where('original.status', 'paid')
                ->whereNotNull('refund_requests.settled_at')->whereNotNull('refund_requests.settled_by')
                ->whereNotNull('refund_requests.settlement_reference')
                ->where('refund_requests.settlement_reference', '<>', '')
                ->selectRaw("-refund_requests.id as id, NULL as ticket_id, refund_requests.food_order_id,
                    refund_requests.order_id, refund_requests.amount, original.method, 'refund' as status,
                    refund_requests.settled_at as paid_at, refund_requests.settled_at as created_at");
            $receipts->unionAll($refunds);
        }
        $query = DB::query()->fromSub($receipts, 'payments')
            ->leftJoin('food_orders', 'food_orders.id', '=', 'payments.food_order_id')
            ->leftJoin('tickets as food_tickets', 'food_tickets.id', '=', 'food_orders.ticket_id')
            ->leftJoin('showtimes as food_showtimes', 'food_showtimes.id', '=', 'food_tickets.showtime_id')
            ->leftJoin('rooms as food_rooms', 'food_rooms.id', '=', 'food_showtimes.room_id')
            ->leftJoin('users as sellers', 'sellers.id', '=', 'food_orders.sold_by');
        if ($hasSharedOrders) {
            $query->leftJoin('orders', 'orders.id', '=', 'payments.order_id');
        }

        return $query->whereNull('payments.ticket_id')->whereNotNull('payments.food_order_id')
            ->when($filters['movie_id'], fn ($query, $movieId) => $query->whereExists(fn ($linked) => $linked
                ->selectRaw('1')->from('tickets')
                ->join('showtimes', 'showtimes.id', '=', 'tickets.showtime_id')
                ->whereColumn('tickets.id', 'food_orders.ticket_id')
                ->where('showtimes.movie_id', $movieId)))
            ->when($filters['cinema_id'], function ($query, $cinemaId) use ($hasSharedOrders) {
                if ($hasSharedOrders) {
                    $query->where(fn ($scope) => $scope->where('orders.cinema_id', $cinemaId)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('payments.order_id')
                            ->where(fn ($origin) => $origin->where('food_rooms.cinema_id', $cinemaId)
                                ->orWhere('sellers.cinema_id', $cinemaId))));
                } else {
                    $query->where(fn ($origin) => $origin->where('food_rooms.cinema_id', $cinemaId)
                        ->orWhere('sellers.cinema_id', $cinemaId));
                }
            })
            ->whereBetween(DB::raw('COALESCE(payments.paid_at, payments.created_at)'), [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->whereIn('payments.status', ['paid', 'refunded', 'refund']);
    }

    public function details(array $filters): Builder
    {
        return $this->payments($filters)->leftJoin('users', 'users.id', '=', 'tickets.user_id')
            ->leftJoin('seats', 'seats.id', '=', 'tickets.seat_id')
            ->leftJoin('orders', 'orders.id', '=', 'tickets.order_id')
            ->select('payments.id','payments.ticket_id','payments.amount','payments.method','payments.status',
                'tickets.status as ticket_status','tickets.price','movies.title as movie_title',
                'cinemas.name as cinema_name','rooms.name as room_name','showtimes.start_time','users.name as customer_name',
                'seats.seat_row','seats.seat_number')
            ->selectRaw('COALESCE(orders.public_code, tickets.qr_code) as qr_code')
            ->selectRaw('COALESCE(payments.paid_at,payments.created_at) as recorded_at')
            ->orderByDesc('recorded_at')->orderByDesc('payments.id');
    }
}
