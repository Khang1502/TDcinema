@extends('admin.layouts.app')
@section('title', 'Hoạt động ca thu ngân')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/cashier-shifts.css') }}?v={{ filemtime(public_path('assets/css/admin/cashier-shifts.css')) }}">@endpush
@section('content')
<div class="ad-page shift-page shift-report">
    <header class="ad-heading">
        <div><span class="ad-kicker">{{ $shift->cinema?->name }} · CA ĐÃ ĐÓNG</span><h1>Hoạt động ca #{{ $shift->id }}</h1>
            <p>{{ $shift->cashier?->name ?? 'Nhân viên cũ' }} · {{ $shift->opened_at?->format('H:i d/m/Y') }}–{{ $shift->closed_at?->format('H:i d/m/Y') }}</p></div>
        <a class="ad-button" href="{{ route('admin.cashier-shifts.index') }}">← Danh sách ca</a>
    </header>

    <section class="ad-panel" aria-labelledby="shift-report-summary">
        <div class="shift-page__head"><div><span class="ad-kicker">ĐỐI SOÁT ĐÃ LƯU</span><h2 id="shift-report-summary">Tổng kết ca</h2></div><span class="ad-badge success">Đã đóng</span></div>
        @if($shift->assignment)<p class="shift-page__note">Lịch phân công: {{ $shift->assignment->shift_date->format('d/m/Y') }} · {{ substr($shift->assignment->start_time, 0, 5) }}–{{ substr($shift->assignment->end_time, 0, 5) }}</p>@endif
        <dl class="shift-page__figures">
            <div><dt>Tiền đầu ca</dt><dd>{{ number_format($shift->opening_cash, 0, ',', '.') }} đ</dd></div>
            <div><dt>Tiền mặt đã thu</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->cashReceiptsCents()) }}</dd></div>
            <div><dt>Chuyển khoản đã thu</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->transferReceiptsCents()) }}</dd></div>
            <div><dt>Hoàn tiền mặt</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->cashRefundsCents()) }}</dd></div>
            <div><dt>Hoàn chuyển khoản</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->transferRefundsCents()) }}</dd></div>
            <div class="shift-page__expected"><dt>Tiền dự kiến trong két</dt><dd>{{ number_format($shift->expected_cash, 0, ',', '.') }} đ</dd></div>
            <div><dt>Tiền thực đếm</dt><dd>{{ number_format($shift->closing_cash, 0, ',', '.') }} đ</dd></div>
            <div><dt>Chênh lệch</dt><dd>{{ number_format($shift->variance, 0, ',', '.') }} đ</dd></div>
            <div><dt>Đơn / vé / bắp nước</dt><dd>{{ $orders->total() }} / {{ $ticketCount }} / {{ $foodOrderCount }}</dd></div>
        </dl>
        <p class="shift-page__note">Người đóng ca: {{ $shift->closer?->name ?? 'Không xác định' }}.@if($shift->explanation) Giải trình: {{ $shift->explanation }}@endif</p>
    </section>

    <section class="ad-panel" aria-labelledby="shift-report-orders">
        <div class="shift-page__head"><div><span class="ad-kicker">GIAO DỊCH TẠI QUẦY</span><h2 id="shift-report-orders">Đơn hàng trong ca</h2></div><span class="ad-badge">{{ $orders->total() }} đơn</span></div>
        @if($orders->isEmpty())<div class="shift-page__empty">Chưa có đơn hàng trong ca.</div>@else
            <div class="shift-page__table-wrap"><table><thead><tr><th>Đơn</th><th>Thời gian</th><th>Nội dung</th><th>Thanh toán</th><th>Tổng tiền</th></tr></thead><tbody>
                @foreach($orders as $order)<tr>
                    <td><strong>{{ $order->receiptCode() }}</strong><small>{{ $order->status }}</small></td>
                    <td>{{ $order->paid_at?->format('H:i d/m/Y') ?? $order->created_at?->format('H:i d/m/Y') }}</td>
                    <td>{{ $order->tickets->count() }} vé · {{ $order->foodOrders->count() }} đơn bắp nước
                        @if($order->tickets->isNotEmpty())<small>{{ $order->tickets->pluck('showtime.movie.title')->filter()->unique()->implode(', ') }}</small>@endif
                        @foreach($order->foodOrders as $foodOrder)@foreach($foodOrder->items as $item)<small>{{ $item->quantity }} × {{ $item->product_name ?: 'Sản phẩm bắp nước' }}</small>@endforeach @endforeach
                    </td>
                    <td>@forelse($order->payments as $payment)<span>{{ ['cash' => 'Tiền mặt', 'bank_transfer' => 'Chuyển khoản'][$payment->method] ?? $payment->method }} · {{ number_format($payment->amount, 0, ',', '.') }} đ · {{ $payment->status }}</span><br>@empty — @endforelse</td>
                    <td><strong>{{ number_format($order->total_amount, 0, ',', '.') }} đ</strong></td>
                </tr>@endforeach
            </tbody></table></div>{{ $orders->links() }}
        @endif
    </section>

    <section class="ad-panel" aria-labelledby="shift-report-refunds">
        <div class="shift-page__head"><div><span class="ad-kicker">KHOẢN HOÀN & CHỨNG TỪ</span><h2 id="shift-report-refunds">Hoàn tiền trong ca</h2></div><span class="ad-badge">{{ $refunds->total() }} khoản</span></div>
        @if($refunds->isEmpty())<div class="shift-page__empty">Không có khoản hoàn tiền trong ca.</div>@else
            <div class="shift-page__table-wrap"><table><thead><tr><th>Khoản hoàn</th><th>Đối tượng</th><th>Phương thức</th><th>Số tiền</th><th>Trạng thái / chứng từ</th></tr></thead><tbody>
                @foreach($refunds as $refund)<tr><td>#{{ $refund->id }}<small>{{ $refund->reason }}</small></td>
                    <td>{{ $refund->ticket_id ? 'Vé #'.$refund->ticket_id : ($refund->food_order_id ? 'Bắp nước #'.$refund->food_order_id : 'Đơn #'.$refund->order_id) }}</td>
                    <td>{{ ['cash' => 'Tiền mặt', 'bank_transfer' => 'Chuyển khoản'][$refund->payment?->method] ?? ($refund->payment?->method ?? '—') }}</td>
                    <td>{{ number_format($refund->amount, 0, ',', '.') }} đ</td>
                    <td>{{ $refund->status }}<small>{{ $refund->settlement_reference ?: 'Chưa có chứng từ' }}</small></td></tr>@endforeach
            </tbody></table></div>{{ $refunds->links() }}
        @endif
    </section>

    <div class="shift-page__activity-grid">
        <section class="ad-panel" aria-labelledby="shift-report-checkins"><div class="shift-page__head"><h2 id="shift-report-checkins">Soát vé bởi thu ngân</h2><span class="ad-badge">{{ $checkins->total() }}</span></div>
            @forelse($checkins as $checkin)<div class="shift-page__activity"><strong>{{ $checkin->ticket?->showtime?->movie?->title ?? 'Vé #'.$checkin->ticket_id }}</strong><span>Ghế {{ $checkin->ticket?->seat?->seat_row }}{{ $checkin->ticket?->seat?->seat_number }} · {{ $checkin->checked_in_at?->format('H:i d/m/Y') }}</span></div>@empty<div class="shift-page__empty">Không có lượt soát vé bởi thu ngân trong ca.</div>@endforelse
            {{ $checkins->links() }}</section>
        <section class="ad-panel" aria-labelledby="shift-report-food"><div class="shift-page__head"><h2 id="shift-report-food">Giao bắp nước bởi thu ngân</h2><span class="ad-badge">{{ $fulfillments->total() }}</span></div>
            @forelse($fulfillments as $fulfillment)<div class="shift-page__activity"><strong>{{ $fulfillment->quantity }} × {{ $fulfillment->item?->product_name ?: 'Sản phẩm bắp nước' }}</strong><span>Đơn #{{ $fulfillment->order_id }} · {{ $fulfillment->fulfilled_at?->format('H:i d/m/Y') }}</span></div>@empty<div class="shift-page__empty">Không có lượt giao bắp nước bởi thu ngân trong ca.</div>@endforelse
            {{ $fulfillments->links() }}</section>
    </div>
</div>
@endsection
