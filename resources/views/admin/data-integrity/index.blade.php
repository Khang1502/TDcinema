@extends('admin.layouts.app')
@section('title', 'Đối soát dữ liệu')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/data-integrity.css') }}?v={{ filemtime(public_path('assets/css/admin/data-integrity.css')) }}">@endpush
@section('content')
@php
    $issueLabels = [
        'tickets_without_order' => 'Vé chưa gắn đơn hàng',
        'food_orders_without_order' => 'Đơn bắp nước chưa gắn đơn hàng',
        'payments_without_order' => 'Thanh toán chưa gắn đơn hàng',
        'invoices_without_order' => 'Hóa đơn chưa gắn đơn hàng',
        'tickets_missing_seat' => 'Vé tham chiếu ghế không tồn tại',
        'tickets_missing_showtime' => 'Vé tham chiếu suất chiếu không tồn tại',
        'tickets_missing_user' => 'Vé tham chiếu khách hàng không tồn tại',
        'tickets_missing_order' => 'Vé tham chiếu đơn hàng không tồn tại',
        'seats_missing_room' => 'Ghế tham chiếu phòng không tồn tại',
        'rooms_missing_cinema' => 'Phòng tham chiếu rạp không tồn tại',
        'showtimes_missing_room' => 'Suất chiếu tham chiếu phòng không tồn tại',
        'showtimes_missing_movie' => 'Suất chiếu tham chiếu phim không tồn tại',
        'food_orders_missing_ticket' => 'Đơn bắp nước tham chiếu vé không tồn tại',
        'food_orders_without_cinema_anchor' => 'Đơn bắp nước thiếu rạp nguồn',
        'food_orders_missing_order' => 'Đơn bắp nước tham chiếu đơn hàng không tồn tại',
        'food_orders_missing_user' => 'Đơn bắp nước tham chiếu khách hàng không tồn tại',
        'payments_missing_ticket' => 'Thanh toán tham chiếu vé không tồn tại',
        'payments_missing_food_order' => 'Thanh toán tham chiếu đơn bắp nước không tồn tại',
        'payments_missing_order' => 'Thanh toán tham chiếu đơn hàng không tồn tại',
        'invoices_missing_ticket' => 'Hóa đơn tham chiếu vé không tồn tại',
        'invoices_missing_order' => 'Hóa đơn tham chiếu đơn hàng không tồn tại',
        'invoices_missing_user' => 'Hóa đơn tham chiếu khách hàng không tồn tại',
        'orders_missing_user' => 'Đơn hàng tham chiếu khách hàng không tồn tại',
        'orders_missing_cinema' => 'Đơn hàng tham chiếu rạp không tồn tại',
    ];
    $referenceIssues = collect($issueLabels)->map(fn ($label, $key) => [
        'label' => $label, 'count' => $report['issues'][$key]['count'] ?? 0,
        'ids' => $report['issues'][$key]['ids'] ?? [],
    ])->filter(fn ($issue) => $issue['count'] > 0)->values();
    $moneyFromCents = fn ($cents) => number_format($cents / 100, 2, ',', '.').' đ';
    $mismatches = $report['issues']['invoice_paid_mismatches'];
    $unpaid = $report['issues']['invoice_without_paid_payment'];
    $oneCent = $report['issues']['invoice_paid_within_one_cent'];
    $issueCount = $referenceIssues->sum('count') + count($mismatches) + count($unpaid) + count($oneCent);
@endphp
<div class="ad-page integrity-page">
    <header class="ad-heading">
        <div><span class="ad-kicker">TD CINEMA · KIỂM TRA DỮ LIỆU</span><h1>Đối soát dữ liệu</h1><p>Ảnh chụp chỉ đọc của đơn hàng, hóa đơn, thanh toán và các liên kết lịch sử.</p></div>
        <div class="ad-actions"><a class="ad-button" href="{{ route('admin.payments.index') }}">Xem giao dịch</a><a class="ad-button primary" href="{{ route('admin.data-integrity.index') }}">Kiểm tra lại</a></div>
    </header>
    <section class="integrity-summary" aria-label="Tổng quan đối soát">
        <article><span>Khoản đã thu</span><strong>{{ $moneyFromCents($report['amounts']['paid_total_cents']) }}</strong></article>
        <article><span>Tổng hóa đơn</span><strong>{{ $moneyFromCents($report['amounts']['invoice_total_cents']) }}</strong></article>
        <article class="{{ $issueCount ? 'has-issues' : '' }}"><span>Lượt phát hiện cần kiểm tra</span><strong>{{ number_format($issueCount, 0, ',', '.') }}</strong></article>
    </section>
    <p class="integrity-note">Hai tổng tiền có thể thuộc các tập giao dịch khác nhau; hãy kiểm tra từng đơn bên dưới trước khi kết luận chênh lệch. Trang này không tự sửa chứng từ hoặc thay đổi doanh thu.</p>
    <section class="ad-panel integrity-section">
        <h2>Hóa đơn và thanh toán lệch nhau <span>{{ count($mismatches) }}</span></h2>
        @if(count($mismatches))
            <div class="integrity-table-wrap"><table class="integrity-table"><thead><tr><th>Đơn hàng</th><th>Hóa đơn</th><th>Đã thu</th><th>Chênh lệch</th></tr></thead><tbody>
            @foreach($mismatches as $row)<tr><td>#{{ $row['order_id'] }}</td><td>{{ $moneyFromCents($row['invoice_cents']) }}</td><td>{{ $moneyFromCents($row['paid_cents']) }}</td><td>{{ $moneyFromCents($row['difference_cents']) }}</td></tr>@endforeach
            </tbody></table></div>
        @else<p class="integrity-empty">Không có đơn lệch quá 0,01 đ.</p>@endif
    </section>
    <section class="ad-panel integrity-section">
        <h2>Hóa đơn chưa có khoản thu thành công <span>{{ count($unpaid) }}</span></h2>
        @if(count($unpaid))<p>Mã đơn hàng: <strong>{{ collect($unpaid)->map(fn ($id) => '#'.$id)->implode(', ') }}</strong></p>@else<p class="integrity-empty">Không có.</p>@endif
    </section>
    @if(count($oneCent))
        <section class="ad-panel integrity-section">
            <h2>Chênh lệch đúng 0,01 đ <span>{{ count($oneCent) }}</span></h2>
            <p>Mã đơn hàng: <strong>{{ collect($oneCent)->map(fn ($id) => '#'.$id)->implode(', ') }}</strong>. Kiểm tra quy tắc làm tròn trước khi điều chỉnh.</p>
        </section>
    @endif
    <section class="ad-panel integrity-section">
        <h2>Liên kết dữ liệu cần kiểm tra <span>{{ $referenceIssues->sum('count') }}</span></h2>
        @forelse($referenceIssues as $issue)
            <div class="integrity-issue"><div><strong>{{ $issue['label'] }}</strong><small>ID bản ghi: {{ implode(', ', $issue['ids']) }}{{ $issue['count'] > count($issue['ids']) ? '…' : '' }}</small></div><b>{{ $issue['count'] }}</b></div>
        @empty<p class="integrity-empty">Không có liên kết thiếu hoặc tham chiếu không tồn tại.</p>@endforelse
    </section>
    <p class="integrity-note">Chỉ chỉnh sửa bản ghi cũ sau khi đối chiếu vé, chứng từ thu và giao dịch hoàn tương ứng. Dữ liệu ghế hoặc phòng lịch sử không nên xóa chỉ để làm sạch báo cáo.</p>
</div>
@endsection
