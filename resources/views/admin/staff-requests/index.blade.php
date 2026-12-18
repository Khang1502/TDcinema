@extends('admin.layouts.app')
@section('title', 'Yêu cầu')
@section('content')
<div class="staff-requests-page">
    <header class="staff-requests-page__heading">
        <div><span>VẬN HÀNH · CẦN XỬ LÝ</span><h2>Yêu cầu</h2><p>Yêu cầu hủy vé và hoàn bắp nước đang chờ duyệt hoặc chờ xác nhận đã hoàn tiền.</p></div>
        <strong>{{ $requests->total() }} yêu cầu</strong>
    </header>
    <div class="staff-requests-page__list">
        @forelse($requests as $staffRequest)
            <article class="staff-requests-page__card">
                <div class="staff-requests-page__card-main">
                    <span class="staff-requests-page__type">{{ $staffRequest->food_order_id ? 'HOÀN BẮP NƯỚC' : 'HỦY VÉ' }}</span>
                    <h3>{{ $staffRequest->food_order_id ? 'Đơn bắp nước #'.$staffRequest->food_order_id : 'Vé #'.$staffRequest->ticket_id }}</h3>
                    <p>{{ $staffRequest->requester?->name ?? 'Người gửi' }} · {{ $staffRequest->cinema?->name ?? 'Rạp chưa xác định' }} · {{ $staffRequest->created_at?->format('H:i · d/m/Y') }}</p>
                    <p class="staff-requests-page__reason">Lý do: {{ $staffRequest->reason }}</p>
                </div>
                <div class="staff-requests-page__card-action">
                    <span class="staff-requests-page__state {{ $staffRequest->status === 'approved' ? 'is-approved' : '' }}">{{ $staffRequest->status === 'pending' ? 'Chờ duyệt' : 'Chờ xác nhận hoàn tiền' }}</span>
                    <strong>{{ number_format((float) $staffRequest->amount, 0, ',', '.') }} đ</strong>
                    <a href="{{ $staffRequestInbox->url($staffRequest) }}">Mở để xử lý <span aria-hidden="true">→</span></a>
                </div>
            </article>
        @empty
            <div class="staff-requests-page__empty">Chưa có yêu cầu nào cần xử lý.</div>
        @endforelse
    </div>
    {{ $requests->links() }}
</div>
@endsection
