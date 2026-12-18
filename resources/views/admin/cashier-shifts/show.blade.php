@extends('admin.layouts.app')
@section('title', 'Hoạt động ca thu ngân')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/cashier-shifts.css') }}?v={{ filemtime(public_path('assets/css/admin/cashier-shifts.css')) }}">@endpush
@section('content')
<div class="ad-page shift-page shift-report">
    <header class="ad-heading">
        <div><span class="ad-kicker">{{ $shift->cinema?->name }} · {{ $shift->closed_at ? 'CA ĐÃ ĐÓNG' : 'CA ĐANG MỞ' }}</span><h1>Hoạt động ca #{{ $shift->id }}</h1>
            <p>{{ $shift->cashier?->name ?? 'Nhân viên cũ' }} · Mở {{ $shift->opened_at?->format('H:i d/m/Y') }}@if($shift->closed_at) · Đóng {{ $shift->closed_at->format('H:i d/m/Y') }}@endif</p></div>
        <div class="shift-page__report-actions">
            @if(!$shift->closed_at && (int) $shift->active_claim === 1)
                @if(auth()->user()->hasAdminPermission('tickets.manage'))
                    <a class="ad-button primary" href="{{ route('admin.tickets.create', ['shift_id' => $shift->id]) }}">@include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 17]) Bán vé tại quầy</a>
                @endif
                @if(auth()->user()->hasAdminPermission('food-sales.manage'))
                    <a class="ad-button" href="{{ route('admin.food-orders.create', ['shift_id' => $shift->id]) }}">@include('admin.partials.icon', ['name' => 'popcorn', 'size' => 17]) Bán bắp nước</a>
                @endif
            @endif
            <a class="ad-button" href="{{ route('admin.cashier-shifts.index') }}">← Danh sách ca</a>
        </div>
    </header>

    <section class="ad-panel" aria-labelledby="shift-report-summary">
        <div class="shift-page__head"><div><span class="ad-kicker">{{ $shift->closed_at ? 'ĐỐI SOÁT ĐÃ LƯU' : 'SỐ LIỆU ĐANG CẬP NHẬT' }}</span><h2 id="shift-report-summary">Tổng kết ca</h2></div><span class="ad-badge success">{{ $shift->closed_at ? 'Đã đóng' : 'Đang mở' }}</span></div>
        @if($shift->assignment)<p class="shift-page__note">Khung ca: {{ $shift->assignment->shift_date->format('d/m/Y') }} · {{ substr($shift->assignment->start_time, 0, 5) }}–{{ substr($shift->assignment->end_time, 0, 5) }}</p>@endif
        <dl class="shift-page__figures">
            <div><dt>Tiền đầu ca</dt><dd>{{ number_format($shift->opening_cash, 0, ',', '.') }} đ</dd></div>
            <div><dt>Tiền mặt đã thu</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->cashReceiptsCents()) }}</dd></div>
            <div><dt>Thu qua ngân hàng</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->transferReceiptsCents()) }}</dd></div>
            <div><dt>Hoàn tiền mặt</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->cashRefundsCents()) }}</dd></div>
            <div><dt>Hoàn qua ngân hàng</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($shift->transferRefundsCents()) }}</dd></div>
            <div class="shift-page__expected"><dt>Tiền dự kiến trong két</dt><dd>{{ number_format($expectedCash, 0, ',', '.') }} đ</dd></div>
            <div><dt>Tiền thực đếm</dt><dd>{{ $shift->closed_at ? number_format($shift->closing_cash, 0, ',', '.').' đ' : 'Chưa đóng ca' }}</dd></div>
            <div><dt>Chênh lệch</dt><dd>{{ $shift->closed_at ? number_format($shift->variance, 0, ',', '.').' đ' : '—' }}</dd></div>
            <div><dt>Đơn / vé / bắp nước</dt><dd>{{ $orders->total() }} / {{ $ticketCount }} / {{ $foodOrderCount }}</dd></div>
        </dl>
        @if($shift->closed_at)<p class="shift-page__note">Người đóng ca: {{ $shift->closer?->name ?? 'Không xác định' }}.@if($shift->explanation) Giải trình: {{ $shift->explanation }}@endif</p>@endif
    </section>

    @if(!$shift->closed_at)
        <section class="ad-panel" aria-labelledby="shift-supervisor-close">
            <div class="shift-page__head"><div><span class="ad-kicker">ADMIN / MANAGER</span><h2 id="shift-supervisor-close">Đóng và đối soát ca này</h2></div></div>
            <p class="shift-page__note">Kiểm tiền thực tế tại rạp trước khi đóng ca. Hệ thống lưu người đóng ca và phần giải trình chênh lệch.</p>
            @if($errors->any())<div class="shift-page__errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
            <form class="shift-page__form" method="POST" action="{{ route('admin.cashier-shifts.close', $shift) }}">
                @csrf
                <div class="shift-page__field"><label for="supervisor-closing-cash">Tiền đếm thực tế trong két (đ)</label>
                    <input id="supervisor-closing-cash" name="closing_cash" type="number" inputmode="numeric" min="0" max="999999999" step="1" required value="{{ old('closing_cash') }}"></div>
                <div class="shift-page__field"><label for="supervisor-explanation">Giải trình nếu có chênh lệch</label>
                    <textarea id="supervisor-explanation" name="explanation" maxlength="500" rows="2" placeholder="Ví dụ: thiếu 5.000 đ khi kiểm kê">{{ old('explanation') }}</textarea></div>
                <button class="ad-button primary" type="submit" data-confirm="Đóng ca #{{ $shift->id }} của {{ $shift->cashier?->name }} sau khi đã kiểm tiền thực tế?">Đóng ca và đối soát</button>
            </form>
        </section>
    @endif

    <section class="ad-panel" aria-labelledby="shift-report-orders">
        <div class="shift-page__head"><div><span class="ad-kicker">GIAO DỊCH TẠI QUẦY</span><h2 id="shift-report-orders">Đơn hàng trong ca</h2></div><span class="ad-badge">{{ $orders->total() }} đơn</span></div>
        @if($orders->isEmpty())<div class="shift-page__empty">Chưa có đơn hàng trong ca.</div>@else
            <div class="shift-page__table-wrap"><table><thead><tr><th>Đơn</th><th>Thời gian</th><th>Nội dung</th><th>Thanh toán</th><th>Tổng tiền</th></tr></thead><tbody>
                @foreach($orders as $order)<tr>
                    <td><strong>{{ $order->receiptCode() }}</strong><small>{{ $order->status }}</small>
                        <div class="shift-page__order-links">
                            @if($order->tickets->isNotEmpty() && auth()->user()->hasAdminPermission('tickets.manage'))<a class="shift-page__order-link shift-page__order-link--ticket" href="{{ route('admin.tickets.show', $order->tickets->first()) }}">Xem vé @include('admin.partials.icon', ['name' => 'arrow-right', 'size' => 14])</a>@endif
                            @if($order->foodOrders->isNotEmpty() && auth()->user()->hasAdminPermission('food-sales.manage'))<a class="shift-page__order-link shift-page__order-link--food" href="{{ route('admin.food-orders.show', $order->foodOrders->first()) }}">Xem bắp nước @include('admin.partials.icon', ['name' => 'arrow-right', 'size' => 14])</a>@endif
                        </div></td>
                    <td>{{ $order->paid_at?->format('H:i d/m/Y') ?? $order->created_at?->format('H:i d/m/Y') }}</td>
                    <td>{{ $order->tickets->count() }} vé · {{ $order->foodOrders->count() }} đơn bắp nước
                        @if($order->tickets->isNotEmpty())<small>{{ $order->tickets->pluck('showtime.movie.title')->filter()->unique()->implode(', ') }}</small>@endif
                        @foreach($order->foodOrders as $foodOrder)@foreach($foodOrder->items as $item)<small>{{ $item->quantity }} × {{ $item->product_name ?: 'Sản phẩm bắp nước' }}</small>@endforeach @endforeach
                    </td>
                    <td>@forelse($order->payments as $payment)<span>{{ ['cash' => 'Tiền mặt', 'bank_transfer' => 'Ngân hàng'][$payment->method] ?? $payment->method }} · {{ number_format($payment->amount, 0, ',', '.') }} đ · {{ $payment->status }}</span><br>@empty — @endforelse</td>
                    <td><strong>{{ number_format($order->total_amount, 0, ',', '.') }} đ</strong></td>
                </tr>@endforeach
            </tbody></table></div>{{ $orders->links() }}
        @endif
    </section>

    <section class="ad-panel" aria-labelledby="shift-report-refunds">
        <div class="shift-page__head"><div><span class="ad-kicker">KHOẢN HOÀN & CHỨNG TỪ</span><h2 id="shift-report-refunds">Hoàn tiền trong ca</h2></div><span class="ad-badge">{{ $refunds->total() }} khoản</span></div>
        @if($refunds->isEmpty())<div class="shift-page__empty">Không có khoản hoàn tiền trong ca.</div>@else
            <div class="shift-page__table-wrap"><table><thead><tr><th>Khoản hoàn</th><th>Đối tượng</th><th>Phương thức</th><th>Số tiền</th><th>Trạng thái</th><th>Mã tham chiếu giao dịch hoàn</th></tr></thead><tbody>
                @foreach($refunds as $refund)<tr><td>#{{ $refund->id }}<small>{{ $refund->reason }}</small></td>
                    <td>{{ $refund->ticket_id ? 'Vé #'.$refund->ticket_id : ($refund->food_order_id ? 'Bắp nước #'.$refund->food_order_id : 'Đơn #'.$refund->order_id) }}
                        @if($refund->ticket_id && auth()->user()->hasAdminPermission('tickets.manage'))<a href="{{ route('admin.tickets.show', $refund->ticket_id) }}">Mở vé</a>@endif
                        @if($refund->food_order_id && auth()->user()->hasAdminPermission('food-sales.manage'))<a href="{{ route('admin.food-orders.show', $refund->food_order_id) }}">Mở đơn bắp nước</a>@endif</td>
                    <td>{{ ['cash' => 'Tiền mặt', 'bank_transfer' => 'Ngân hàng'][$refund->payment?->method] ?? ($refund->payment?->method ?? '—') }}</td>
                    <td>{{ number_format($refund->amount, 0, ',', '.') }} đ</td>
                    <td>{{ $refund->status }}</td><td><strong>{{ $refund->settlement_reference ?: 'Chưa có chứng từ' }}</strong>@if(\App\Support\CashRefundReceipt::isIssued($refund))<small><a href="{{ route('admin.refunds.receipt', $refund) }}">Xem phiếu chi</a></small>@endif</td></tr>@endforeach
            </tbody></table></div>{{ $refunds->links() }}
        @endif
    </section>

    <section class="ad-panel" aria-labelledby="shift-report-bank-refunds">
        <div class="shift-page__head"><div><span class="ad-kicker">ĐƠN BÁN TRONG CA</span><h2 id="shift-report-bank-refunds">Hoàn tiền qua ngân hàng</h2></div><span class="ad-badge">{{ $bankRefunds->total() }} khoản</span></div>
        <p class="shift-page__note">Khoản hoàn qua ngân hàng được theo dõi theo đơn đã bán trong ca; tiền chi không trừ vào két tiền mặt của thu ngân.</p>
        @if($bankRefunds->isEmpty())
            <div class="shift-page__empty">Chưa có khoản hoàn ngân hàng cho đơn bán trong ca này.</div>
        @else
            @if($errors->has('refund_code') || $errors->has('settlement_reference') || $errors->has('refund'))
                <div class="shift-page__errors" role="alert">{{ $errors->first('refund_code') ?: ($errors->first('settlement_reference') ?: $errors->first('refund')) }}</div>
            @endif
            <div class="shift-page__bank-refunds">
                @foreach($bankRefunds as $refund)
                    <article class="shift-page__bank-refund">
                        <div class="shift-page__bank-refund-info">
                            <strong>{{ $refund->ticket_id ? 'Vé #'.$refund->ticket_id : ($refund->food_order_id ? 'Bắp nước #'.$refund->food_order_id : 'Đơn #'.$refund->order_id) }}</strong>
                            <span>{{ number_format($refund->amount, 0, ',', '.') }} đ · {{ $refund->status === 'approved' ? 'Đã duyệt, chờ chi tiền' : 'Đã hoàn tiền' }}</span>
                            <span class="shift-page__bank-refund-code">Mã yêu cầu hoàn: <strong>{{ $refund->referenceCode() }}</strong></span>
                            <small>{{ $refund->reason }}</small>
                        </div>
                        @if($refund->status === 'approved' && auth()->user()->hasAdminPermission($refund->ticket_id ? 'tickets.manage' : 'food-sales.manage'))
                            <form class="shift-page__bank-refund-form" method="POST" action="{{ $refund->ticket_id ? route('admin.refunds.settle', $refund) : route('admin.food-refunds.settle', $refund) }}" data-confirm="Chỉ xác nhận khi đã chuyển {{ number_format($refund->amount, 0, ',', '.') }} đ cho khách và có mã giao dịch từ ngân hàng.">
                                @csrf
                                <div class="shift-page__field"><label for="bank-refund-code-{{ $refund->id }}">Nhập lại mã yêu cầu hoàn</label>
                                    <input id="bank-refund-code-{{ $refund->id }}" name="refund_code" type="text" maxlength="20" required autocomplete="off" aria-invalid="{{ $errors->has('refund_code') ? 'true' : 'false' }}" placeholder="{{ $refund->referenceCode() }}"></div>
                                <div class="shift-page__field"><label for="bank-refund-reference-{{ $refund->id }}">Mã giao dịch hoàn do ngân hàng cung cấp</label>
                                    <input id="bank-refund-reference-{{ $refund->id }}" name="settlement_reference" type="text" maxlength="120" required autocomplete="off" placeholder="Nhập mã trên biên lai sau khi chuyển tiền"></div>
                                <button class="ad-button primary" type="submit">Xác nhận đã hoàn</button>
                            </form>
                        @elseif($refund->status === 'succeeded')
                            <div class="shift-page__bank-refund-evidence"><span>Mã tham chiếu giao dịch hoàn</span><strong>{{ $refund->settlement_reference ?: 'Chưa có chứng từ' }}</strong><small>{{ $refund->settled_at?->format('H:i d/m/Y') }} · {{ $refund->settler?->name ?? 'Người xử lý' }}</small></div>
                        @else
                            <span class="shift-page__bank-refund-evidence">Chờ người có quyền xác nhận hoàn tiền.</span>
                        @endif
                    </article>
                @endforeach
            </div>
            {{ $bankRefunds->links() }}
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
