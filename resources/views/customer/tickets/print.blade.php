<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Vé điện tử {{ $publicCode }} · TD Cinema</title>
    <link rel="stylesheet" href="{{ asset('assets/css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/frontend/ticket-print.css') }}?v={{ filemtime(public_path('assets/css/frontend/ticket-print.css')) }}">
</head>
<body>
    <main class="ticket-document">
        <nav class="ticket-document__actions" aria-label="Thao tác với vé">
            <a href="{{ route('customer.tickets') }}">← Lịch sử vé</a>
            <button type="button" onclick="window.print()">In / lưu PDF</button>
        </nav>

        <article class="ticket-paper" aria-labelledby="ticket-title">
            <header class="ticket-paper__header">
                <div>
                    <span class="ticket-paper__brand">TD CINEMA</span>
                    <h1 id="ticket-title">Vé điện tử</h1>
                    <p>Xuất trình QR khi check-in hoặc lưu bản vé này để xem lại thông tin đơn.</p>
                </div>
                <div class="ticket-paper__code">
                    <span>Mã lượt đặt</span>
                    <strong>{{ $publicCode }}</strong>
                </div>
            </header>

            @foreach($tickets->groupBy('showtime_id') as $screeningTickets)
                @php($showtime = $screeningTickets->first()->showtime)
                <section class="ticket-paper__screening" aria-label="Suất chiếu {{ $showtime->movie?->title }}">
                    <img class="ticket-paper__poster" src="{{ $showtime->movie?->posterUrl() ?? asset('assets/images/ui/movie-placeholder.svg') }}" alt="Poster {{ $showtime->movie?->title ?? 'phim' }}">
                    <div class="ticket-paper__screening-info">
                        <h2>{{ $showtime->movie?->title ?? 'Vé xem phim' }}</h2>
                        <dl class="ticket-paper__facts">
                            <div><dt>Rạp</dt><dd>{{ $showtime->room?->cinema?->name ?? 'Chưa có thông tin' }}</dd></div>
                            <div><dt>Phòng</dt><dd>{{ $showtime->room?->name ?? 'Chưa có thông tin' }}</dd></div>
                            <div><dt>Suất chiếu</dt><dd>{{ $showtime->start_time->format('H:i · d/m/Y') }}</dd></div>
                        </dl>
                    </div>
                </section>
                <section class="ticket-paper__seats" aria-label="Ghế trong lượt đặt">
                    <h3>Ghế đã thanh toán</h3>
                    <div class="ticket-paper__seat-list">
                        @foreach($screeningTickets as $ticket)
                            <span class="ticket-paper__seat {{ $ticket->status === 'used' ? 'ticket-paper__seat--used' : '' }}">
                                <strong>{{ $ticket->seat->seat_row }}{{ $ticket->seat->seat_number }}</strong>
                                <span>{{ $ticket->status === 'used' ? 'Đã check-in' : 'Chưa check-in' }}</span>
                            </span>
                        @endforeach
                    </div>
                </section>
            @endforeach

            @if($foodOrders->isNotEmpty())
                <section class="ticket-paper__food" aria-labelledby="ticket-food-title">
                    <h3 id="ticket-food-title">Bắp nước đi kèm</h3>
                    @foreach($foodOrders as $foodOrder)
                        <ul>
                            @foreach($foodOrder->items as $item)
                                <li><span>{{ $item->quantity }} × {{ $item->displayName() }}</span><span>Đã giao {{ (int) $item->fulfilled_quantity }}/{{ $item->quantity }}</span></li>
                            @endforeach
                        </ul>
                    @endforeach
                </section>
            @endif

            <div class="ticket-paper__qr-grid">
                @if($qrDataUri)
                    <section class="ticket-paper__qr" aria-labelledby="ticket-checkin-title">
                        <h3 id="ticket-checkin-title">QR check-in vé</h3>
                        <img src="{{ $qrDataUri }}" alt="QR check-in lượt đặt {{ $publicCode }}" width="220" height="220">
                        <p>{{ $readyCount }} ghế còn chờ check-in.</p>
                    </section>
                @else
                    <p class="ticket-paper__notice">Vé đã check-in; mã QR check-in không còn hiệu lực.</p>
                @endif
                @if($foodQrDataUri)
                    <section class="ticket-paper__qr ticket-paper__qr--food" aria-labelledby="ticket-pickup-title">
                        <h3 id="ticket-pickup-title">QR nhận bắp nước</h3>
                        <img src="{{ $foodQrDataUri }}" alt="QR nhận bắp nước lượt đặt {{ $publicCode }}" width="180" height="180">
                        <p>Đưa mã này cho nhân viên quầy bắp nước.</p>
                    </section>
                @endif
            </div>
            <footer class="ticket-paper__footer">
                <p><span>Tổng đơn lúc thanh toán</span><strong>{{ number_format((float) $order->total_amount, 0, ',', '.') }} đ</strong></p>
                <small>Bản in chỉ liệt kê vé và bắp nước còn hiệu lực. Khoản hoàn hoặc hủy một phần được cập nhật trong lịch sử tài khoản.</small>
            </footer>
        </article>
    </main>
    @if(request()->boolean('save'))
        <script>window.addEventListener('load', () => window.print());</script>
    @endif
</body>
</html>
