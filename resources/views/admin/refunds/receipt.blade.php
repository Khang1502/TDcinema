@extends('admin.layouts.app')
@section('title', 'Phiếu chi hoàn tiền')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/cash-refund-receipt.css') }}?v={{ filemtime(public_path('assets/css/admin/cash-refund-receipt.css')) }}">@endpush
@section('content')
@php
    $isFood = (bool) $refund->food_order_id;
    $backUrl = $isFood ? route('admin.food-orders.show', $refund->food_order_id) : route('admin.tickets.show', $refund->ticket_id);
    $customer = $refund->ticket?->user?->name ?? $refund->foodOrder?->user?->name ?? $refund->order?->user?->name ?? 'Khách vãng lai';
    $originalCode = $refund->order?->receiptCode() ?? $refund->ticket?->receiptCode() ?? $refund->foodOrder?->receiptCode();
@endphp
<div class="cash-receipt-page">
    <div class="cash-receipt-page__actions">
        <a href="{{ $backUrl }}">← Quay lại {{ $isFood ? 'đơn bắp nước' : 'chi tiết vé' }}</a>
        <button type="button" onclick="window.print()">@include('admin.partials.icon', ['name' => 'printer', 'size' => 18]) In / lưu PDF phiếu chi</button>
    </div>
    <article class="cash-receipt" aria-labelledby="cash-receipt-title">
        <header class="cash-receipt__head">
            <div><span class="cash-receipt__brand">TD CINEMA</span><small>{{ $refund->cinema?->name ?? 'Hệ thống rạp TD Cinema' }}</small><small>{{ $refund->cinema?->address }}</small></div>
            <div class="cash-receipt__head-right"><span>CHỨNG TỪ NỘI BỘ</span><strong id="cash-receipt-title">PHIẾU CHI HOÀN TIỀN</strong><small>Tiền mặt · Đã xác nhận chi</small></div>
        </header>
        <div class="cash-receipt__code"><span>MÃ PHIẾU CHI</span><strong>{{ $refund->settlement_reference }}</strong><small>Ngày chi: {{ $refund->settled_at?->format('H:i · d/m/Y') }}</small></div>
        <dl class="cash-receipt__details">
            <div><dt>Người nhận tiền</dt><dd>{{ $customer }}</dd></div>
            <div><dt>Nội dung</dt><dd>Hoàn tiền {{ $isFood ? 'đơn bắp nước #'.$refund->food_order_id : 'vé #'.$refund->ticket_id }}</dd></div>
            @if($refund->ticket?->showtime?->movie)<div><dt>Phim</dt><dd>{{ $refund->ticket->showtime->movie->title }}@if($refund->ticket->seat) · Ghế {{ $refund->ticket->seat->seat_row }}{{ $refund->ticket->seat->seat_number }}@endif</dd></div>@endif
            @if($isFood && $refund->foodOrder?->items?->isNotEmpty())<div><dt>Sản phẩm</dt><dd>{{ $refund->foodOrder->items->map(fn ($item) => $item->quantity.'× '.$item->displayName())->implode(', ') }}</dd></div>@endif
            <div><dt>Mã giao dịch gốc</dt><dd>{{ $originalCode ?: 'Thanh toán #'.$refund->payment_id }}</dd></div>
            <div><dt>Lý do hoàn</dt><dd>{{ $refund->reason }}</dd></div>
            <div><dt>Người gửi yêu cầu</dt><dd>{{ $refund->requester?->name ?? 'Không xác định' }}</dd></div>
            <div><dt>Người duyệt</dt><dd>{{ $refund->approver?->name ?? 'Không xác định' }}</dd></div>
            <div><dt>Người xác nhận chi</dt><dd>{{ $refund->settler?->name ?? 'Không xác định' }}@if($refund->cashier_shift_id) · Ca #{{ $refund->cashier_shift_id }}@endif</dd></div>
        </dl>
        <div class="cash-receipt__amount"><span>SỐ TIỀN ĐÃ CHI</span><strong>{{ number_format((float) $refund->amount, 0, ',', '.') }} đ</strong></div>
        <div class="cash-receipt__signatures"><div><strong>Người chi tiền</strong><span>(Ký và ghi rõ họ tên)</span></div><div><strong>Người nhận tiền</strong><span>(Ký và ghi rõ họ tên)</span></div></div>
        <p class="cash-receipt__note">Mã phiếu do hệ thống cấp khi người xử lý xác nhận đã trao tiền mặt. Lưu bản có chữ ký người nhận để đối soát việc giao tiền thực tế.</p>
    </article>
</div>
@endsection
