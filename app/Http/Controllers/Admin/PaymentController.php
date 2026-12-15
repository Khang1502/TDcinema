<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RefundRequest;
use App\Services\RevenueReportService;
use App\Services\PaymentAllocationService;
use App\Support\AssignedCinema;
use App\Support\OrderPublicCode;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    private const RELATIONS = ['ticket.user', 'ticket.showtime.movie', 'ticket.showtime.room.cinema', 'ticket.seat', 'ticket.invoice',
        'foodOrder.user', 'foodOrder.items.foodItem', 'foodOrder.order.cinema', 'order.cinema'];

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $cinemaId = AssignedCinema::id($request->user());
        $this->ensureCinemaFilter($filters, $cinemaId);
        $query = $this->query($filters, $cinemaId);
        // Aggregate payments directly: joining invoices or payment attempts would multiply amounts.
        $summary = (clone $query)->selectRaw("COUNT(*) as total,
            COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) as paid_amount,
            COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount ELSE 0 END), 0) as refunded_amount,
            SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as paid_count,
            SUM(CASE WHEN status = 'refunded' THEN 1 ELSE 0 END) as refunded_count,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_count")->first();
        $settledRefunds = RefundRequest::settled()
            ->whereIn('payment_id', (clone $query)->select('payments.id'))
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as amount')->first();
        $summary->refunded_amount = (float) $summary->refunded_amount + (float) $settledRefunds->amount;
        $summary->refunded_count = (int) $summary->refunded_count + (int) $settledRefunds->count;

        return view('admin.payments.index', [
            'filters' => $filters,
            'summary' => $summary,
            'payments' => $this->ordered($query, $filters['sort'])->with(self::RELATIONS)
                ->withSum(['refundRequests as settled_refund_amount' => fn ($q) => $q->settled()], 'amount')
                ->withSum(['refundRequests as approved_pending_amount' => fn ($q) => $q->where('status', 'approved')], 'amount')
                ->paginate(20)->withQueryString(),
            'cinemas' => Cinema::when($cinemaId, fn ($query) => $query->whereKey($cinemaId))->orderBy('name')->get(['id', 'name']),
            'movies' => Movie::orderBy('title')->get(['id', 'title', 'status']),
            'methods' => PaymentMethod::labels(),
            'statuses' => $this->paymentStatuses(),
        ]);
    }

    public function show(Request $request, Payment $payment)
    {
        AssignedCinema::payment($request->user(), $payment);
        $allocationSchemaReady = Schema::hasTable('payment_allocations');
        $payment->load([...self::RELATIONS, 'refundRequests.requester', 'refundRequests.approver',
            'refundRequests.settler', 'order.tickets.seat', 'order.tickets.showtime.movie',
            'order.foodOrders']);
        if ($allocationSchemaReady) $payment->load(['allocations.allocator',
            'allocations.ticket.seat', 'allocations.foodOrder']);
        else $payment->setRelation('allocations', collect());

        return view('admin.payments.show', [
            'payment' => $payment,
            'filters' => $this->filters($request),
            'relatedPayments' => $this->relatedPayments($payment, AssignedCinema::id($request->user())),
            'methods' => PaymentMethod::labels(),
            'statuses' => $this->paymentStatuses(),
            'allocationSchemaReady' => $allocationSchemaReady,
        ]);
    }

    public function allocate(Request $request, Payment $payment, PaymentAllocationService $allocations)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        AssignedCinema::payment($request->user(), $payment);
        if (! Schema::hasTable('payment_allocations')) {
            throw ValidationException::withMessages(['allocation' => 'Cần cập nhật cấu trúc sổ phân bổ trước khi thao tác.']);
        }
        $data = $request->validate([
            'reference' => ['required', 'string', 'min:3', 'max:120'],
            'note' => ['required', 'string', 'min:10', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.kind' => ['required', Rule::in(['ticket', 'food'])],
            'lines.*.target_id' => ['required', 'integer', 'min:1'],
            'lines.*.amount' => ['nullable', 'string', 'regex:/\A\d+(?:\.\d{1,2})?\z/'],
        ]);
        $lines = collect($data['lines'])->filter(fn ($line) => isset($line['amount'])
            && trim((string) $line['amount']) !== '')->values()->all();
        $allocations->allocate($payment->id, $lines, $request->user(),
            $data['reference'], $data['note']);

        return redirect()->route('admin.payments.show', $payment)
            ->with('success', 'Đã lưu chứng từ phân bổ khoản thu.');
    }

    public function export(Request $request)
    {
        $filters = $this->filters($request);
        $cinemaId = AssignedCinema::id($request->user());
        $this->ensureCinemaFilter($filters, $cinemaId);
        $query = $this->ordered($this->query($filters, $cinemaId), $filters['sort'])->with(self::RELATIONS)
            ->withSum(['refundRequests as settled_refund_amount' => fn ($q) => $q->settled()], 'amount');
        $methodLabels = PaymentMethod::labels();

        return response()->streamDownload(function () use ($query, $methodLabels) {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['Mã giao dịch', 'Mã vé', 'Hóa đơn', 'Khách hàng', 'Email', 'Điện thoại', 'Phim', 'Rạp', 'Phòng', 'Ghế', 'Phương thức', 'Trạng thái', 'Số tiền (VND)', 'Ngày ghi nhận', 'Ngày thanh toán', 'Ngày tạo', 'Đã hoàn mới (VND)'], ',', '"', '');

            foreach ($query->lazy(500) as $payment) {
                $ticket = $payment->ticket;
                $row = [
                    '#'.$payment->id, $ticket ? '#'.$ticket->id : '', $ticket?->invoice?->invoice_code ?? '',
                    $ticket?->user?->name ?? '', $ticket?->user?->email ?? '', $ticket?->user?->phone ?? '',
                    $ticket?->showtime?->movie?->title ?? '', $ticket?->showtime?->room?->cinema?->name ?? '',
                    $ticket?->showtime?->room?->name ?? '', $ticket?->seat ? $ticket->seat->seat_row.$ticket->seat->seat_number : '',
                    $methodLabels[$payment->method] ?? $payment->method,
                    RevenueReportService::STATUSES[$payment->status] ?? $payment->status,
                    number_format((float) $payment->amount, 2, '.', ''),
                    $this->date($payment->paid_at ?? $payment->created_at), $this->date($payment->paid_at), $this->date($payment->created_at),
                    number_format((float) $payment->settled_refund_amount, 2, '.', ''),
                ];
                // Customer-supplied names and emails must remain text when opened in Excel.
                $row = array_map(fn ($value) => preg_match('/^[\s]*[=+\-@]|^[\t\r\n]/u', (string) $value) ? "'".$value : $value, $row);
                fputcsv($stream, $row, ',', '"', '');
            }

            fclose($stream);
        }, 'thanh-toan-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(array_keys($this->paymentStatuses()))],
            'method' => ['nullable', Rule::in(array_keys(PaymentMethod::labels()))],
            'cinema_id' => ['nullable', 'integer', 'exists:cinemas,id'],
            'movie_id' => ['nullable', 'integer', 'exists:movies,id'],
            'ticket_id' => ['nullable', 'integer', 'exists:tickets,id'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => array_filter(['nullable', 'date_format:Y-m-d', $request->filled('from') ? 'after_or_equal:from' : null]),
            'sort' => ['nullable', Rule::in(['latest', 'oldest', 'amount_desc', 'amount_asc'])],
        ]);

        $filters = array_replace(array_fill_keys(['q', 'status', 'method', 'cinema_id', 'movie_id', 'ticket_id', 'from', 'to'], ''),
            array_map(fn ($value) => is_string($value) ? trim($value) : ($value ?? ''), $data));
        $filters['sort'] = $filters['sort'] ?? 'latest';
        if ($filters['sort'] === '') $filters['sort'] = 'latest';

        return $filters;
    }

    private function paymentStatuses(): array
    {
        return array_diff_key(RevenueReportService::STATUSES, ['refund' => true]);
    }

    private function query(array $filters, ?int $assignedCinemaId = null): Builder
    {
        $query = Payment::query();
        if ($assignedCinemaId) {
            $this->scopeCinema($query, $assignedCinemaId);
        }

        foreach (['status', 'method', 'ticket_id'] as $field) {
            if ($filters[$field] !== '') $query->where($field, $filters[$field]);
        }
        if ($filters['cinema_id']) $this->scopeCinema($query, (int) $filters['cinema_id']);
        if ($filters['movie_id']) {
            $movieId = (int) $filters['movie_id'];
            $query->where(fn (Builder $scope) => $scope
                ->whereHas('ticket.showtime', fn ($showtime) => $showtime->where('movie_id', $movieId))
                ->orWhereHas('allocations.ticket.showtime', fn ($showtime) => $showtime->where('movie_id', $movieId))
                ->orWhereHas('allocations.foodOrder.ticket.showtime', fn ($showtime) => $showtime->where('movie_id', $movieId)));
        }

        $recordedAt = DB::raw('COALESCE(payments.paid_at, payments.created_at)');
        if ($filters['from']) $query->whereDate($recordedAt, '>=', $filters['from']);
        if ($filters['to']) $query->whereDate($recordedAt, '<=', $filters['to']);

        if ($filters['q'] !== '') {
            $term = $filters['q'];
            $compactCode = OrderPublicCode::compactLookup($term);
            $query->where(function (Builder $query) use ($term, $compactCode) {
                $number = ltrim($term, '#');
                if (ctype_digit($number)) $query->orWhere('payments.id', $number)->orWhere('ticket_id', $number);
                $query->orWhereHas('ticket.user', fn ($user) => $user->where(function ($user) use ($term) {
                    $user->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')->orWhere('phone', 'like', '%'.$term.'%');
                }))->orWhereHas('ticket.showtime.movie', fn ($movie) => $movie->where('title', 'like', '%'.$term.'%'))
                    ->orWhereHas('ticket.invoice', fn ($invoice) => $invoice->where('invoice_code', 'like', '%'.$term.'%'))
                    ->orWhereHas('ticket', fn ($ticket) => $ticket->where('qr_code', 'like', '%'.$term.'%'))
                    ->orWhereHas('order', function ($orders) use ($term, $compactCode) {
                        $orders->where('public_code', 'like', '%'.$term.'%');
                        if ($compactCode) $orders->orWhereRaw("REPLACE(public_code, '-', '') = ?", [$compactCode]);
                    });
            });
        }

        return $query;
    }

    private function scopeCinema(Builder $query, int $cinemaId): void
    {
        $query->where(function (Builder $query) use ($cinemaId) {
            $query->whereHas('order', fn ($order) => $order->where('cinema_id', $cinemaId))
                ->orWhere(function (Builder $legacy) use ($cinemaId) {
                    $legacy->whereNull('order_id')->where(function (Builder $origin) use ($cinemaId) {
                        $origin->whereHas('ticket.showtime.room', fn ($room) => $room->where('cinema_id', $cinemaId))
                            ->orWhere(function (Builder $foodPayment) use ($cinemaId) {
                                $foodPayment->whereNull('ticket_id')->whereHas('foodOrder', function (Builder $food) use ($cinemaId) {
                                    $food->whereHas('ticket.showtime.room', fn ($room) => $room->where('cinema_id', $cinemaId))
                                        ->orWhere(fn (Builder $standalone) => $standalone->whereNull('ticket_id')
                                            ->whereHas('seller', fn ($seller) => $seller->where('cinema_id', $cinemaId)));
                                });
                            });
                    });
                });
        });
    }

    private function relatedPayments(Payment $payment, ?int $cinemaId)
    {
        $column = $payment->order_id ? 'order_id' : ($payment->ticket_id ? 'ticket_id' : ($payment->food_order_id ? 'food_order_id' : null));
        $query = $column ? Payment::where($column, $payment->{$column}) : Payment::whereKey($payment->id);
        if ($cinemaId) $this->scopeCinema($query, $cinemaId);

        return $query->latest('id')->limit(10)->get();
    }

    private function ensureCinemaFilter(array $filters, ?int $assignedCinemaId): void
    {
        abort_if($assignedCinemaId && $filters['cinema_id'] !== ''
            && (int) $filters['cinema_id'] !== $assignedCinemaId, 403,
            'Không được xem thanh toán của rạp khác.');
    }

    private function ordered(Builder $query, string $sort): Builder
    {
        return match ($sort) {
            'oldest' => $query->orderByRaw('COALESCE(payments.paid_at, payments.created_at) ASC')->orderBy('id'),
            'amount_desc' => $query->orderByDesc('amount')->orderByDesc('id'),
            'amount_asc' => $query->orderBy('amount')->orderBy('id'),
            default => $query->orderByRaw('COALESCE(payments.paid_at, payments.created_at) DESC')->orderByDesc('id'),
        };
    }

    private function date($value): string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : '';
    }
}
