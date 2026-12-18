@forelse($items as $staffRequest)
    <article class="staff-request-item">
        <div class="staff-request-item__meta"><span>{{ $staffRequest->food_order_id ? 'Bắp nước' : 'Vé' }} #{{ $staffRequest->food_order_id ?: $staffRequest->ticket_id }}</span><time datetime="{{ $staffRequest->created_at?->toIso8601String() }}">{{ $staffRequest->created_at?->format('H:i · d/m/Y') }}</time></div>
        <strong>{{ $staffRequest->status === 'pending' ? 'Chờ duyệt' : 'Chờ xác nhận hoàn tiền' }} · {{ number_format((float) $staffRequest->amount, 0, ',', '.') }} đ</strong>
        <p>{{ $staffRequest->requester?->name ?? 'Người gửi' }} · {{ $staffRequest->cinema?->name ?? 'Rạp chưa xác định' }}</p>
        <a href="{{ app(\App\Support\StaffRequestInbox::class)->url($staffRequest) }}">Mở để xử lý <span aria-hidden="true">→</span></a>
    </article>
@empty
    <p class="staff-request-empty">Chưa có yêu cầu nào cần xử lý.</p>
@endforelse
