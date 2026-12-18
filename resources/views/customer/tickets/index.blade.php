<x-app-layout page-title="Vé của tôi">
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/frontend/profile.css') }}?v={{ filemtime(public_path('assets/css/frontend/profile.css')) }}">
        <link rel="stylesheet" href="{{ asset('assets/css/frontend/tickets.css') }}?v={{ filemtime(public_path('assets/css/frontend/tickets.css')) }}">
        <link rel="stylesheet" href="{{ asset('assets/css/frontend/membership.css') }}?v={{ filemtime(public_path('assets/css/frontend/membership.css')) }}">
    @endpush
    @push('scripts')
        <script src="{{ asset('assets/js/frontend/tickets.js') }}?v={{ filemtime(public_path('assets/js/frontend/tickets.js')) }}" defer></script>
    @endpush
<div class="history-page">
    <div class="history-container">
        <div class="history-grid">
            @include('profile.partials.account-sidebar', ['active' => 'tickets'])

            <div class="card main-card">
                @include('frontend.partials.membership-summary')

                <div class="section-title">
                    <h2>Lịch sử đặt vé</h2>
                </div>
                @if(session('success'))<p role="status" class="ticket-meta">{{ session('success') }}</p>@endif
                @error('ticket')<p role="alert" class="ticket-meta" style="color:#b42318">{{ $message }}</p>@enderror
                <div class="tab-bar">
                    <span class="active" aria-current="page">Chi tiết lịch sử đặt vé</span>
                    <a href="{{ route('customer.membership') }}#stars-history">Lịch sử Stars</a>
                    <a href="{{ route('customer.gifts') }}">Quà tặng & ưu đãi</a>
                </div>

                @if($bookings->isEmpty())
                    <div class="empty">Bạn chưa có vé nào.</div>
                @else
                    <div class="ticket-list">
                        @foreach($bookings as $booking)
                            @php
                                $ticket = $booking->tickets->first();
                                $movie = $ticket->showtime->movie ?? null;
                                $poster = $movie?->posterUrl() ?? asset('assets/images/ui/movie-placeholder.svg');
                                $seatLabels = $booking->tickets->map(fn ($item) => ($item->seat?->seat_row ?? '').($item->seat?->seat_number ?? ''))->implode(', ');
                                $usedCount = $booking->tickets->where('status', 'used')->count();
                                $noShowCount = $booking->tickets->where('status', 'no_show')->count();
                                $cancelledCount = $booking->tickets->where('status', 'cancelled')->count();
                                $expiredCount = $booking->tickets->where('cancellation_reason', \App\Models\Ticket::EXPIRED_REASON)->count();
                                $showtimeCancelled = $ticket->showtime?->status === 'cancelled';
                                $readyCount = $showtimeCancelled ? 0 : $booking->tickets->filter(fn ($item) => $item->status === 'confirmed' && $item->paidCapture() !== null)->count();
                                $statusBadge = 'badge-info';
                                $statusLabel = 'Chờ check-in';
                                if ($showtimeCancelled) { $statusBadge = 'badge-danger'; $statusLabel = 'Suất chiếu đã hủy'; }
                                elseif ($usedCount === $booking->tickets->count()) { $statusBadge = 'badge-success'; $statusLabel = 'Đã check-in toàn bộ'; }
                                elseif ($usedCount > 0) { $statusBadge = ($noShowCount || $expiredCount) ? 'badge-danger' : 'badge-info'; $statusLabel = 'Đã check-in '.$usedCount.'/'.$booking->tickets->count().' ghế'.(($noShowCount || $expiredCount) ? ' · '.($noShowCount + $cancelledCount).' vé hết hiệu lực' : ''); }
                                elseif ($noShowCount === $booking->tickets->count()) { $statusBadge = 'badge-danger'; $statusLabel = 'Đã hủy · Quá hạn suất chiếu'; }
                                elseif ($cancelledCount === $booking->tickets->count()) { $statusBadge = 'badge-danger'; $statusLabel = $expiredCount ? 'Đã hủy · Quá hạn suất chiếu' : 'Đã hủy'; }
                                elseif ($noShowCount > 0) { $statusBadge = 'badge-danger'; $statusLabel = $noShowCount.' vé đã hủy vì quá hạn'; }
                                elseif ($readyCount === 0) { $statusLabel = 'Chưa sẵn sàng check-in'; }
                                $bookingTotal = $booking->tickets->sum(fn ($item) => (float) ($item->paidAmount() ?? $item->payment?->amount ?? $item->price));
                                $foodOrders = $booking->tickets->flatMap(fn ($item) => $item->foodOrders)->unique('id');
                                $pickupOrders = $foodOrders->where('status', 'completed')->values();
                                $pickupDetails = $pickupOrders->map(fn ($order) => [
                                    'code' => $order->order_id ? $order->order?->publicReceiptCode() : $order->receiptCode(),
                                    'qr' => $order->order_id && ! $order->order?->publicReceiptCode()
                                        ? null : \App\Support\FoodPickupQr::dataUri($order->pickupQrCode()),
                                    'received' => (bool) $order->fulfilled_at,
                                    'fulfilled' => $order->fulfilledQuantity(),
                                    'total' => $order->totalQuantity(),
                                ])->values();
                            @endphp
                            <div class="ticket-card">
                                <div class="ticket-poster">
                                    <img src="{{ $poster }}" alt="{{ $movie->title ?? '' }}">
                                </div>
                                <div class="ticket-info">
                                    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px;">
                                        <div>
                                            <div class="ticket-meta" style="font-weight:700;color:#1f2937;">
                                                {{ \Carbon\Carbon::parse($ticket->showtime->start_time)->format('d/m/Y · H:i') }}
                                            </div>
                                            <h3>{{ $movie->title ?? 'Vé phim' }}</h3>
                                            <div class="ticket-meta">Rạp: {{ $ticket->showtime->room->cinema->name ?? '' }}</div>
                                            @if($booking->checkin_code && ($readyCount > 0 || ($noShowCount === 0 && $expiredCount === 0)))
                                                <div class="ticket-meta">Mã check-in chung: <strong>{{ $booking->checkin_code }}</strong></div>
                                            @else
                                                <div class="ticket-meta">Mã check-in chưa sẵn sàng. Vui lòng liên hệ rạp.</div>
                                            @endif
                                            <div class="ticket-meta">{{ $booking->tickets->count() }} vé · Ghế: <strong>{{ $seatLabels }}</strong></div>
                                            <div class="ticket-meta">Tổng tiền vé: {{ number_format($bookingTotal, 0, ',', '.') }}đ</div>
                                            <div class="booking-seats" aria-label="Trạng thái từng ghế">
                                                @foreach($booking->tickets as $bookingTicket)
                                                    <span class="booking-seat {{ $bookingTicket->status === 'used' ? 'is-used' : (in_array($bookingTicket->status, ['cancelled', 'no_show'], true) ? 'is-cancelled' : '') }}">
                                                        {{ $bookingTicket->seat?->seat_row }}{{ $bookingTicket->seat?->seat_number }} · {{ $bookingTicket->status === 'used' ? 'Đã check-in' : ($showtimeCancelled ? 'Suất chiếu đã hủy' : ($bookingTicket->status === 'no_show' || $bookingTicket->cancellation_reason === \App\Models\Ticket::EXPIRED_REASON ? 'Đã hủy vì quá hạn suất chiếu' : ($bookingTicket->status === 'cancelled' ? 'Đã hủy' : ($bookingTicket->paidCapture() === null ? 'Chưa thanh toán' : ($bookingTicket->status === 'confirmed' ? 'Chưa check-in' : 'Chờ xác nhận'))))) }}
                                                    </span>
                                                @endforeach
                                            </div>
                                            @foreach($foodOrders as $foodOrder)
                                                <div class="ticket-meta">Bắp nước · {{ $foodOrder->fulfilled_at ? 'Đã nhận đủ' : ($foodOrder->fulfilledQuantity() ? 'Đã nhận '.$foodOrder->fulfilledQuantity().'/'.$foodOrder->totalQuantity().' phần' : 'Chưa nhận') }} · Xem QR nhận đồ trong mã check-in @if(!$foodOrder->order_id && !$foodOrder->pickup_code)· Đơn #{{ $foodOrder->id }}@endif</div>
                                            @endforeach
                                        </div>
                                        <div class="ticket-actions">
                                            <span class="badge-status {{ $statusBadge }}">{{ $statusLabel }}</span>
                                            <button class="btn-outline btn-detail"
                                                type="button"
                                                data-title="{{ $movie->title ?? 'Vé phim' }}"
                                                data-format="{{ $movie->format ?? '2D' }}"
                                                data-age="{{ $movie->age_rating ?? 'T13' }}"
                                                data-cinema="{{ $ticket->showtime->room->cinema->name ?? '' }}"
                                                data-room="{{ $ticket->showtime->room->name ?? '' }}"
                                                data-time="{{ \Carbon\Carbon::parse($ticket->showtime->start_time)->format('H:i - l, d/m/Y') }}"
                                                data-seat="{{ $seatLabels }}"
                                                data-code="{{ $readyCount > 0 || ($noShowCount === 0 && $expiredCount === 0) ? $booking->checkin_code : '' }}"
                                                data-qr="{{ $readyCount > 0 || ($noShowCount === 0 && $expiredCount === 0) ? $booking->qr_data_uri : '' }}"
                                                data-note="{{ $showtimeCancelled ? 'Suất chiếu đã hủy. Vui lòng liên hệ rạp để được xử lý hoàn tiền.' : ($readyCount ? 'Xuất trình mã QR này để check-in các ghế còn lại.' : 'Lượt đặt không còn ghế nào sẵn sàng check-in.') }}"
                                                data-poster="{{ $poster }}"
                                                data-price="{{ number_format($bookingTotal, 0, ',', '.') }}đ"
                                                data-status="{{ $statusLabel }}"
                                                data-print-url="{{ $ticket->order?->publicReceiptCode() && ($readyCount > 0 || $usedCount > 0) ? route('customer.tickets.print', ['order' => $ticket->order, 'save' => 1]) : '' }}"
                                                data-email-url="{{ $ticket->order?->publicReceiptCode() && $readyCount > 0 ? route('customer.tickets.resend', $ticket->order) : '' }}"
                                                data-food-orders="{{ $pickupDetails->toJson() }}"
                                            >Xem chi tiết vé</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    {{ $bookings->onEachSide(1)->links('customer.tickets.pagination') }}
                @endif
            </div>
    </div>
</div>

<div class="modal-backdrop" id="ticketModal" role="presentation">
    <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <button class="modal-close" id="modalClose" type="button" aria-label="Đóng chi tiết vé">×</button>
        <p class="modal-eyebrow">CHI TIẾT VÉ</p>
        <div class="modal-poster"><img id="modalPoster" src="" alt="Poster"></div>
        <div class="modal-title" id="modalTitle"></div>
        <div class="modal-sub" id="modalFormat"></div>
        <div class="modal-info" id="modalCinema"></div>
        <div class="modal-info" id="modalRoom"></div>
        <div class="modal-info" id="modalTime"></div>
        <div class="modal-ticket-status" id="modalStatus"></div>
        <section class="modal-checkin" id="modalCheckin" aria-labelledby="modalCheckinHeading">
            <h3 class="modal-checkin__heading" id="modalCheckinHeading">QR check-in vé</h3>
            <div class="modal-checkin__ticket">
                <div class="modal-qr"><img id="modalQr" src="" alt="Mã QR check-in vé"></div>
                <span class="modal-checkin__code-label">Mã check-in lượt đặt</span>
                <strong class="modal-checkin__code" id="modalCode"></strong>
            </div>
            <p class="modal-checkin__note" id="modalNote"></p>
        </section>
        <section class="modal-food-orders" id="modalFoodOrders" aria-label="Mã nhận bắp nước" hidden>
            <div class="modal-food-orders__heading">QR nhận bắp nước</div>
            <div class="modal-food-orders__list" id="modalFoodOrdersList"></div>
            <p>Đưa mã QR này cho nhân viên tại quầy bắp nước.</p>
        </section>
        <div class="modal-row"><span>Ghế</span><strong id="modalSeat"></strong></div>
        <div class="modal-row"><span>Tổng tiền vé</span><strong id="modalPrice"></strong></div>
        <div class="modal-ticket-actions">
            <a class="modal-ticket-action modal-ticket-action--save" id="modalSaveTicket" target="_blank" rel="noopener" aria-disabled="true">Lưu vé</a>
            <form method="POST" id="modalEmailForm">
                @csrf
                <button class="modal-ticket-action modal-ticket-action--email" id="modalEmailTicket" type="submit" disabled>Gửi vé về email</button>
            </form>
        </div>
        <p class="modal-actions-note" id="modalActionsNote" hidden>Vé này không còn hiệu lực để lưu hoặc gửi qua email.</p>
    </div>
</div>


</x-app-layout>
