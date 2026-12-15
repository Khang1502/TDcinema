@php
    $finalized = $attempt->status === 'finalized' && $attempt->order;
    $pending = in_array($attempt->status, ['pending', 'verified'], true);
    $title = match (true) {
        $finalized => 'Thanh toán đã xác nhận',
        $pending => 'Đang xác minh thanh toán',
        $attempt->status === 'refund_required' => 'Cần hỗ trợ hoàn tiền',
        $attempt->status === 'failed' => 'Thanh toán không thành công',
        default => 'Lượt thanh toán không còn hiệu lực',
    };
@endphp
<!DOCTYPE html>
<html lang="vi">
<head>
    @include('shared.notification-assets')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @include('shared.page-assets')
    <title>{{ $title }} · TD Cinema</title>
    <link rel="stylesheet" href="{{ asset('assets/css/booking/vnpay-return.css') }}?v={{ filemtime(public_path('assets/css/booking/vnpay-return.css')) }}">
</head>
<body>
    <main class="payment-status">
        <a class="payment-status__brand" href="{{ route('home') }}">TD Cinema</a>
        <section class="payment-status__card" aria-labelledby="payment-status-title">
            <span class="payment-status__eyebrow">ĐẶT VÉ TRỰC TUYẾN</span>
            <h1 id="payment-status-title">{{ $title }}</h1>
            @if($finalized)
                <p>Giao dịch đã được cổng thanh toán xác nhận và vé của bạn đã được phát hành.</p>
                @if($attempt->order->publicReceiptCode())
                    <p class="payment-status__reference">Mã lượt đặt <strong>{{ $attempt->order->publicReceiptCode() }}</strong></p>
                @else
                    <p class="payment-status__reference">Mã lượt đặt chưa sẵn sàng. Vui lòng liên hệ rạp để kiểm tra.</p>
                @endif
            @elseif($pending)
                <p>Chúng tôi đang chờ xác nhận trực tiếp từ cổng thanh toán. Vui lòng kiểm tra lại sau; màn hình chuyển hướng này không xác nhận tiền đã về.</p>
            @elseif($attempt->status === 'refund_required')
                <p>Cổng thanh toán đã báo thu tiền nhưng đơn chưa thể phát hành vé. Vui lòng liên hệ rạp và cung cấp mã giao dịch bên dưới để được đối soát, hoàn tiền.</p>
            @elseif($attempt->status === 'failed')
                <p>Cổng thanh toán chưa ghi nhận giao dịch thành công. Không có vé nào được phát hành từ lượt này.</p>
            @else
                <p>Lượt thanh toán này đã hết hạn hoặc được thay thế. Hãy kiểm tra đơn của bạn trước khi thử lại.</p>
            @endif
            <dl class="payment-status__details">
                <div><dt>Phim</dt><dd>{{ $attempt->showtime?->movie?->title ?? 'Vé xem phim' }}</dd></div>
                <div><dt>Số tiền</dt><dd>{{ number_format($attempt->amount_vnd, 0, ',', '.') }} đ</dd></div>
                <div><dt>Mã đối soát</dt><dd>{{ $attempt->reference }}</dd></div>
            </dl>
            <div class="payment-status__actions">
                @if($finalized)
                    <a class="payment-status__primary" href="{{ route('customer.tickets') }}">Xem vé của tôi</a>
                @else
                    <a class="payment-status__primary" href="{{ route('home') }}">Về trang chủ</a>
                @endif
                @if($pending)
                    <a class="payment-status__secondary" href="{{ route('booking.payment.vnpay.return', ['vnp_TxnRef' => $attempt->reference]) }}">Kiểm tra lại trạng thái</a>
                @endif
            </div>
        </section>
    </main>
@include('shared.notifications')
</body>
</html>
