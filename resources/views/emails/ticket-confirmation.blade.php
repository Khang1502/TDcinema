<!doctype html>
<html lang="vi">
<head><meta charset="utf-8"><title>Xác nhận đặt vé TD Cinema</title></head>
<body style="font-family:Arial,sans-serif;color:#14213d;line-height:1.5;max-width:640px;margin:auto;padding:24px">
    <h1 style="font-size:24px">Vé xem phim của bạn đã được xác nhận</h1>
    <p>Xin chào {{ $order->user->name }},</p>
    <p>Đơn hàng <strong>{{ $order->publicReceiptCode() }}</strong> đã thanh toán. Mã này dùng để check-in các ghế còn lại trong lượt đặt.</p>
    @php($showtime = $tickets->first()->showtime)
    <h2 style="font-size:20px">{{ $showtime->movie?->title ?? 'Vé xem phim' }}</h2>
    <p>
        Rạp: <strong>{{ $showtime->room?->cinema?->name }}</strong><br>
        Phòng: <strong>{{ $showtime->room?->name }}</strong><br>
        Suất chiếu: <strong>{{ $showtime->start_time?->format('H:i d/m/Y') }}</strong><br>
        Ghế: <strong>{{ $tickets->map(fn ($ticket) => $ticket->seat?->seat_row.$ticket->seat?->seat_number)->implode(', ') }}</strong><br>
        Trạng thái: <strong>Đã thanh toán · Chưa check-in</strong>
    </p>
    @if($order->foodOrders->isNotEmpty())
        <h2 style="font-size:18px">Bắp nước đi kèm</h2>
        <ul>
            @foreach($order->foodOrders as $foodOrder)
                @foreach($foodOrder->items as $item)
                    <li>{{ $item->quantity }} × {{ $item->product_name ?: $item->foodItem?->name }}</li>
                @endforeach
            @endforeach
        </ul>
    @endif
    <p>Tổng đơn lúc thanh toán: <strong>{{ number_format((float) $order->total_amount, 0, ',', '.') }} đ</strong></p>
    <p>Email này chỉ liệt kê vé và bắp nước còn hiệu lực. Nếu đã hoàn hoặc hủy một phần đơn, xem trạng thái và số tiền thực tế trong lịch sử tài khoản.</p>
    <p><a href="{{ route('customer.tickets') }}" style="display:inline-block;padding:12px 18px;background:#1674d2;color:#fff;text-decoration:none;border-radius:6px">Xem mã QR và vé điện tử</a></p>
    <p>Nếu nút không mở được, vào tài khoản TD Cinema và chọn “Lịch sử đặt vé”.</p>
</body>
</html>
