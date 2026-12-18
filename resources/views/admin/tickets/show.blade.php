@extends('admin.layouts.app')
@section('title', 'Chi tiết vé #'.$ticket->id)

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/ticket-detail.css') }}?v={{ filemtime(public_path('assets/css/admin/ticket-detail.css')) }}">
@endpush
@push('scripts')
    <script src="{{ asset('assets/js/admin/ticket-cancellation.js') }}?v={{ filemtime(public_path('assets/js/admin/ticket-cancellation.js')) }}" defer></script>
@endpush

@section('content')
@php
    $showtime = $ticket->showtime;
    $movie = $showtime?->movie;
    $room = $showtime?->room;
    $seat = $ticket->seat;
    $payment = $ticket->paidCapture() ?? $ticket->payment;
    $payStatus = $payment?->status ?? 'unpaid';
    $isExpired = $ticket->cancellation_reason === \App\Models\Ticket::EXPIRED_REASON;
    $ticketLabels = ['pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'used' => 'Đã check-in', 'no_show' => 'Đã hủy vì quá hạn suất chiếu', 'cancelled' => 'Đã hủy'];
    $paymentLabels = ['unpaid' => 'Chưa thanh toán', 'pending' => 'Chờ thanh toán', 'paid' => 'Đã thanh toán', 'refunded' => 'Đã hoàn tiền', 'failed' => 'Thanh toán thất bại'];
    $ticketTones = ['pending' => 'warning', 'confirmed' => 'info', 'used' => 'success', 'no_show' => 'warning', 'cancelled' => 'danger'];
    $paymentTones = ['unpaid' => 'warning', 'pending' => 'warning', 'paid' => 'success', 'refunded' => 'info', 'failed' => 'danger'];
    $seatTypes = ['normal' => 'Ghế thường', 'vip' => 'Ghế VIP', 'sweetbox' => 'Ghế đôi'];
      $paymentMethods = ['cash' => 'Tiền mặt', 'bank_transfer' => 'Ngân hàng', 'complimentary' => 'Đơn 0 đ (ưu đãi)', 'momo' => 'MoMo', 'vnpay' => 'VNPay'];
    $seatLabel = $seat ? trim((string) $seat->seat_row.(string) $seat->seat_number) : '—';
    $start = $showtime?->start_time ? \Carbon\Carbon::parse($showtime->start_time)->format('H:i · d/m/Y') : 'Chưa có lịch chiếu';
    $end = $showtime?->end_time ? \Carbon\Carbon::parse($showtime->end_time)->format('H:i') : null;
    $createdAt = $ticket->created_at ? \Carbon\Carbon::parse($ticket->created_at)->format('H:i · d/m/Y') : '—';
    $paidAt = $payment?->paid_at ? \Carbon\Carbon::parse($payment->paid_at)->format('H:i · d/m/Y') : '—';
    $comboTotal = (float) $bookingFoodOrders->sum('total_price');
    $ticketTotal = (float) $bookingTickets->sum('price');
    $grossTotal = $ticketTotal + $comboTotal;
    $grandTotal = (float) ($bookingInvoice?->total_amount ?? $grossTotal);
    $hasDiscountSnapshot = $bookingInvoice?->promotion_discount_amount !== null;
    $membershipDiscount = (float) ($bookingInvoice?->membership_discount ?? 0);
    $promotionDiscount = (float) ($bookingInvoice?->promotion_discount_amount ?? 0);
    $discountTotal = $hasDiscountSnapshot
        ? $membershipDiscount + $promotionDiscount
        : max($membershipDiscount, $grossTotal - $grandTotal, 0);
    $grossTotal = max($grossTotal, $grandTotal + $discountTotal);
    $pendingRefund = $ticket->refundRequests->firstWhere('status', 'pending');
    $approvedRefund = $ticket->refundRequests->firstWhere('status', 'approved');
    $rejectedRefund = $ticket->refundRequests->firstWhere('status', 'rejected');
    $settledRefund = $ticket->refundRequests->first(fn ($refund) => $refund->hasSettlementEvidence());
    $unreconciledRefund = $ticket->refundRequests->first(fn ($refund) => $refund->status === 'succeeded' && ! $refund->hasSettlementEvidence());
    $orderHasPaidPayment = $ticket->order_id !== null
        && \App\Models\Payment::where('order_id', $ticket->order_id)->where('status', 'paid')->exists();
    $cancellableBookingTickets = $bookingTickets->filter(fn ($item) => in_array($item->status, ['pending', 'confirmed'], true)
        && $showtime?->start_time > now() && $item->refundRequests->isEmpty()
        && ($item->paidCapture() !== null || ! $orderHasPaidPayment));
    $cancellableFoodOrders = auth()->user()->hasAdminPermission('food-sales.manage')
        ? $bookingFoodOrders->filter(fn ($food) => $food->status === 'completed' && $food->fulfilled_at === null
            && $food->items->isNotEmpty() && $food->fulfilledQuantity() === 0
            && ! $food->hasComponentDelivery() && $food->fulfillments->isEmpty()
            && $food->refundRequests->isEmpty() && ($food->paidPayment !== null
                || (\Illuminate\Support\Facades\Schema::hasTable('payment_allocations')
                    && \App\Models\PaymentAllocation::where('food_order_id', $food->id)
                        ->whereHas('payment', fn ($capture) => $capture->where('status', 'paid'))->exists())))
        : collect();
    $canCreateCancellation = $cancellableBookingTickets->isNotEmpty() || $cancellableFoodOrders->isNotEmpty();
    $showtimeCancelled = $showtime?->status === 'cancelled';
    $bookingReady = $showtimeCancelled ? 0 : $bookingTickets->filter(fn ($item) => $item->status === 'confirmed' && $item->paidCapture() !== null)->count();
    $bookingChecked = $bookingTickets->where('status', 'used')->count();
    $bookingSeats = $bookingTickets->map(fn ($item) => ($item->seat?->seat_row ?? '').($item->seat?->seat_number ?? ''))->implode(', ');
    $cashSale = $ticket->order?->cash_received !== null ? $ticket->order : null;
@endphp

<div class="ticket-detail">
    <nav class="ticket-detail__topbar" aria-label="Điều hướng vé">
        <a class="ticket-detail__back" href="{{ route('admin.tickets.index') }}">
            @include('admin.partials.icon', ['name' => 'arrow-left', 'size' => 17])
            Quay về Quản lý vé
        </a>
        <span aria-current="page">Chi tiết vé #{{ $ticket->id }}</span>
    </nav>

    <header class="ticket-detail__header">
        <div class="ticket-detail__heading">
            <span class="ticket-detail__eyebrow">TD CINEMA · CHI TIẾT VÉ</span>
            <h1>Vé #{{ $ticket->id }}</h1>
            <p>{{ $movie?->title ?? 'Chưa có thông tin phim' }}</p>
            <div class="ticket-detail__statuses" aria-label="Trạng thái vé và thanh toán">
                @if($showtimeCancelled)<span class="ticket-detail__badge ticket-detail__badge--danger">Suất chiếu đã hủy</span>@endif
                <span class="ticket-detail__badge ticket-detail__badge--{{ $ticketTones[$ticket->status] ?? 'neutral' }}">
                    @include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 15])
                    {{ $ticket->status === 'no_show' || $isExpired ? 'Đã hủy vì quá hạn suất chiếu' : ($ticketLabels[$ticket->status] ?? $ticket->status) }}
                </span>
                <span class="ticket-detail__badge ticket-detail__badge--{{ $paymentTones[$payStatus] ?? 'neutral' }}">
                    @include('admin.partials.icon', ['name' => 'wallet', 'size' => 15])
                    {{ $paymentLabels[$payStatus] ?? $payStatus }}
                </span>
            </div>
            @if($isExpired)
                <p class="ticket-detail__expiry-note">Ghi chú hủy vé: Vé quá hạn. Suất chiếu đã kết thúc lúc {{ $showtime?->end_time?->format('H:i · d/m/Y') ?? '—' }}. Vé không còn hiệu lực check-in.</p>
            @elseif($ticket->status === 'no_show')
                <p class="ticket-detail__expiry-note">Vé đã thanh toán nhưng khách không check-in trước khi suất chiếu kết thúc. Khoản thanh toán vẫn được giữ trong doanh thu.</p>
            @endif
        </div>

        <div class="ticket-detail__actions" aria-label="Thao tác với vé">
            @if(auth()->user()->hasAdminPermission('payments.manage'))
                <a class="ticket-detail__button" href="{{ route('admin.payments.index', ['ticket_id' => $ticket->id]) }}">
                    @include('admin.partials.icon', ['name' => 'wallet', 'size' => 17])
                    Xem thanh toán
                </a>
            @endif
        </div>
    </header>

    @if($errors->any())
        <div class="ticket-detail__errors" data-inline-notification role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if($pendingRefund || $approvedRefund || $settledRefund || $rejectedRefund || $unreconciledRefund)
        <section class="ticket-detail__card ticket-detail__refund" aria-labelledby="ticket-refund-title">
            <div class="ticket-detail__section-head">
                <span class="ticket-detail__section-icon ticket-detail__section-icon--orange">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])</span>
                <div><span class="ticket-detail__section-kicker">HỦY & HOÀN</span><h2 id="ticket-refund-title">Xử lý hủy vé</h2></div>
            </div>
            @if($pendingRefund)
                <p class="ticket-detail__refund-state">Chờ duyệt hoàn tiền {{ number_format($pendingRefund->amount, 0, ',', '.') }} đ</p>
                <p>Lý do: {{ $pendingRefund->reason }} · Yêu cầu bởi {{ $pendingRefund->requester?->name ?? 'Người gửi' }}</p>
                @if(in_array(auth()->user()->role, ['admin', 'manager'], true))
                    <div class="ticket-detail__refund-decisions">
                        <form class="ticket-detail__refund-decision ticket-detail__refund-decision--approve" method="POST" action="{{ route('admin.refunds.approve', $pendingRefund) }}" data-confirm="Duyệt yêu cầu hoàn {{ number_format($pendingRefund->amount, 0, ',', '.') }} đ và hủy vé #{{ $ticket->id }}? Tiền chưa được ghi nhận là đã chi.">
                            @csrf
                            <div class="ticket-detail__refund-decision-body">
                                <strong>Duyệt yêu cầu</strong>
                                <p>Vé sẽ được hủy; khoản hoàn chờ xác nhận sau khi đã chi tiền cho khách.</p>
                            </div>
                            <button class="ticket-detail__button ticket-detail__button--primary" type="submit">Duyệt hoàn tiền</button>
                        </form>
                        <form class="ticket-detail__refund-decision ticket-detail__refund-decision--reject" method="POST" action="{{ route('admin.refunds.reject', $pendingRefund) }}" data-confirm="Từ chối yêu cầu hoàn vé #{{ $ticket->id }} với lý do đã nhập?">
                            @csrf
                            <div class="ticket-detail__refund-decision-body">
                                <strong>Từ chối yêu cầu</strong>
                                <label for="refund-rejection-reason">Lý do từ chối hoàn tiền</label>
                                <textarea id="refund-rejection-reason" name="rejection_reason" required minlength="5" maxlength="500" rows="2" placeholder="Nêu rõ lý do để thông báo cho khách">{{ old('rejection_reason') }}</textarea>
                                @error('rejection_reason')<small role="alert">{{ $message }}</small>@enderror
                            </div>
                            <button class="ticket-detail__button ticket-detail__button--danger" type="submit">Từ chối hoàn tiền</button>
                        </form>
                    </div>
                @endif
            @elseif($approvedRefund)
                <p class="ticket-detail__refund-state">Đã duyệt · chờ xác nhận chi {{ number_format($approvedRefund->amount, 0, ',', '.') }} đ</p>
                <p>{{ $approvedRefund->reason }} · {{ $approvedRefund->approver?->name ?? 'Quản lý' }} · {{ $approvedRefund->approved_at?->format('H:i · d/m/Y') }}</p>
                <div class="ticket-detail__refund-code"><span>Mã yêu cầu hoàn · dùng làm nội dung chuyển tiền</span><strong>{{ $approvedRefund->referenceCode() }}</strong></div>
                @if(!$refundSettlementAvailable)
                    <p>Cần cập nhật cấu trúc dữ liệu hoàn tiền trước khi xác nhận đã chi.</p>
                @elseif($approvedRefund->payment?->method === 'cash')
                    @if(auth()->user()->role === 'staff')
                        @if($cashPayoutShiftOpen)
                            <p>Trao đủ tiền mặt cho khách từ ca đang mở, sau đó xác nhận để hệ thống cấp phiếu chi.</p>
                            <form method="POST" action="{{ route('admin.refunds.settle', $approvedRefund) }}" data-confirm="Xác nhận đã trao {{ number_format($approvedRefund->amount, 0, ',', '.') }} đ từ ca của bạn cho khách?">
                                @csrf
                                <label class="ticket-detail__cash-confirm" for="ticket-cash-handed-over"><input id="ticket-cash-handed-over" name="cash_handed_over" type="checkbox" value="1" required> Tôi đã trao đủ {{ number_format($approvedRefund->amount, 0, ',', '.') }} đ tiền mặt cho khách.</label>
                                @error('cash_handed_over')<small role="alert">{{ $message }}</small>@enderror
                                <button class="ticket-detail__button ticket-detail__button--primary" type="submit">Xác nhận đã trả tiền và cấp phiếu chi</button>
                            </form>
                        @else
                            <p>Nhân viên cần <a href="{{ route('admin.cashier-shifts.index') }}">tham gia ca thu ngân</a> của rạp này trước khi chi tiền mặt.</p>
                        @endif
                    @else
                        <p>Yêu cầu đã được duyệt. Nhân viên đang trực ca tại rạp sẽ trao tiền mặt, xác nhận chi và cấp phiếu chi. Admin/Manager có thể theo dõi sau khi hoàn tất.</p>
                    @endif
                @elseif(in_array(auth()->user()->role, ['admin', 'manager'], true))
                    <form method="POST" action="{{ route('admin.refunds.settle', $approvedRefund) }}" data-confirm="Chỉ xác nhận sau khi đã thực sự hoàn {{ number_format($approvedRefund->amount, 0, ',', '.') }} đ cho khách.">
                        @csrf
                        <label for="refund-code">Nhập lại mã yêu cầu hoàn để đối chiếu</label>
                        <input id="refund-code" name="refund_code" type="text" maxlength="20" required autocomplete="off" aria-invalid="{{ $errors->has('refund_code') ? 'true' : 'false' }}" value="{{ old('refund_code') }}">
                        @error('refund_code')<small class="ticket-detail__refund-code-error" role="alert">{{ $message }}</small>@enderror
                        <label for="refund-settlement-reference">Mã giao dịch hoàn do ngân hàng cung cấp</label>
                        <p>Sau khi chuyển tiền, nhập mã giao dịch trên chứng từ ngân hàng vào ô này.</p>
                        <input id="refund-settlement-reference" name="settlement_reference" type="text" maxlength="120" required placeholder="Ví dụ: mã giao dịch trên biên lai ngân hàng" value="{{ old('settlement_reference') }}">
                        @error('settlement_reference')<small role="alert">{{ $message }}</small>@enderror
                        <button class="ticket-detail__button ticket-detail__button--primary" type="submit">Xác nhận đã chi tiền hoàn</button>
                    </form>
                @else
                    <p>Đang chờ Admin/Manager xác nhận giao dịch hoàn tiền.</p>
                @endif
            @elseif($settledRefund)
                <p class="ticket-detail__refund-state">Đã hoàn tiền {{ number_format($settledRefund->amount, 0, ',', '.') }} đ</p>
                <p>{{ $settledRefund->reason }} · Xác nhận bởi {{ $settledRefund->settler?->name ?? 'Nhân viên' }} · {{ $settledRefund->settled_at?->format('H:i · d/m/Y') }}</p>
                @if($settledRefund->settlement_reference)<p>Chứng từ: {{ $settledRefund->settlement_reference }}</p>@endif
                @if(\App\Support\CashRefundReceipt::isIssued($settledRefund))<a class="ticket-detail__receipt-link" href="{{ route('admin.refunds.receipt', $settledRefund) }}">Xem / in phiếu chi tiền mặt</a>@endif
            @elseif($rejectedRefund)
                <p class="ticket-detail__refund-state">Đã từ chối hoàn tiền · vé vẫn còn hiệu lực</p>
                <p>Lý do: {{ $rejectedRefund->rejection_reason }} · {{ $rejectedRefund->rejecter?->name ?? 'Quản lý' }} · {{ $rejectedRefund->rejected_at?->format('H:i · d/m/Y') }}</p>
                <p>Vé này đã gửi yêu cầu hoàn một lần và không thể gửi lại.</p>
            @elseif($unreconciledRefund)
                <p class="ticket-detail__refund-state">Khoản hoàn thiếu chứng từ · cần đối soát</p>
            @endif
        </section>
    @endif

    @if($canCreateCancellation)
        <details class="ticket-detail__refund-disclosure" @if($errors->hasAny(['reason', 'ticket_ids', 'food_order_ids'])) open @endif>
            <summary class="ticket-detail__button ticket-detail__button--danger ticket-detail__refund-toggle">
                @include('admin.partials.icon', ['name' => 'circle-x', 'size' => 17])
                Tạo yêu cầu hủy/hoàn
            </summary>
            <section class="ticket-detail__card ticket-detail__refund" aria-labelledby="ticket-cancellation-title">
                <div class="ticket-detail__section-head">
                    <span class="ticket-detail__section-icon ticket-detail__section-icon--orange">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])</span>
                    <div><span class="ticket-detail__section-kicker">HỦY & HOÀN</span><h2 id="ticket-cancellation-title">Chọn mục cần hủy</h2></div>
                </div>
                <p>Chọn từng vé, bắp nước hoặc chọn tất cả. Khoản đã thanh toán sẽ chờ quản lý duyệt hoàn; mục chưa thanh toán được hủy ngay.</p>
                <form class="ticket-detail__cancellation-form" method="POST" action="{{ route('admin.tickets.cancel-booking', $ticket) }}" data-confirm="Gửi yêu cầu hủy/hoàn cho các mục đã chọn trong lượt đặt này?">
                    @csrf
                    <label class="ticket-detail__select-all" for="ticket-cancel-all">
                        <input id="ticket-cancel-all" type="checkbox" data-cancel-all>
                        <span>Chọn tất cả mục có thể hủy</span>
                    </label>
                    <fieldset class="ticket-detail__cancellation-group">
                        <legend>Chọn vé muốn hủy</legend>
                        @foreach($bookingTickets as $bookingTicket)
                            @php $ticketEligible = $cancellableBookingTickets->contains('id', $bookingTicket->id); @endphp
                            <label class="ticket-detail__cancellation-option {{ $ticketEligible ? '' : 'is-unavailable' }}">
                                <input type="checkbox" name="ticket_ids[]" value="{{ $bookingTicket->id }}" data-cancel-item
                                    @disabled(! $ticketEligible) @checked($ticketEligible && in_array($bookingTicket->id, array_map('intval', (array) old('ticket_ids', []))))>
                                <span><strong>Ghế {{ $bookingTicket->seat?->seat_row }}{{ $bookingTicket->seat?->seat_number }} · Vé #{{ $bookingTicket->id }}</strong>
                                    <small>{{ number_format($bookingTicket->price, 0, ',', '.') }} đ · {{ $ticketEligible ? 'Có thể hủy' : 'Không còn đủ điều kiện hủy' }}</small></span>
                            </label>
                        @endforeach
                    </fieldset>
                    @if(auth()->user()->hasAdminPermission('food-sales.manage') && $bookingFoodOrders->isNotEmpty())
                        <fieldset class="ticket-detail__cancellation-group">
                            <legend>Chọn bắp nước muốn hủy</legend>
                            @foreach($bookingFoodOrders as $foodOrder)
                                @php $foodEligible = $cancellableFoodOrders->contains('id', $foodOrder->id); @endphp
                                <label class="ticket-detail__cancellation-option {{ $foodEligible ? '' : 'is-unavailable' }}">
                                    <input type="checkbox" name="food_order_ids[]" value="{{ $foodOrder->id }}" data-cancel-item
                                        @disabled(! $foodEligible) @checked($foodEligible && in_array($foodOrder->id, array_map('intval', (array) old('food_order_ids', []))))>
                                    <span><strong>Đơn bắp nước #{{ $foodOrder->id }}</strong>
                                        <small>{{ number_format($foodOrder->total_price, 0, ',', '.') }} đ · {{ $foodEligible ? 'Chưa giao · có thể hủy' : 'Đã giao hoặc không còn đủ điều kiện hủy' }}</small></span>
                                </label>
                            @endforeach
                        </fieldset>
                    @endif
                    <label for="ticket-cancel-reason">Lý do hủy</label>
                    <textarea id="ticket-cancel-reason" name="reason" required minlength="5" maxlength="500" rows="2">{{ old('reason') }}</textarea>
                    <button type="submit" class="ticket-detail__button ticket-detail__button--danger">
                        @include('admin.partials.icon', ['name' => 'circle-x', 'size' => 17])
                        Gửi yêu cầu hủy/hoàn đã chọn
                    </button>
                </form>
            </section>
        </details>
    @endif

    <div class="ticket-detail__layout">
        <div class="ticket-detail__main">
            <section class="ticket-detail__card ticket-detail__screening" aria-labelledby="ticket-screening-title">
                <div class="ticket-detail__section-head">
                    <span class="ticket-detail__section-icon ticket-detail__section-icon--orange">
                        @include('admin.partials.icon', ['name' => 'clapperboard', 'size' => 19])
                    </span>
                    <div>
                        <span class="ticket-detail__section-kicker">SUẤT CHIẾU</span>
                        <h2 id="ticket-screening-title">Thông tin phim & lịch chiếu</h2>
                    </div>
                </div>
                <div class="ticket-detail__film">
                    <img src="{{ $movie?->posterUrl() ?? asset('assets/images/ui/movie-placeholder.svg') }}" alt="Poster {{ $movie?->title ?? 'phim' }}" loading="lazy" width="75" height="110">
                    <div><span class="ticket-detail__film-label">PHIM ĐÃ ĐẶT</span><strong>{{ $movie?->title ?? 'Chưa có thông tin phim' }}</strong></div>
                </div>
                <dl class="ticket-detail__facts">
                    <div>
                        <dt>Ngày & giờ chiếu</dt>
                        <dd>{{ $start }}@if($end) <span class="ticket-detail__subtle">→ {{ $end }}</span>@endif</dd>
                    </div>
                    <div>
                        <dt>Rạp chiếu</dt>
                        <dd>{{ $room?->cinema?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Phòng chiếu</dt>
                        <dd>{{ $room?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Kênh bán</dt>
                        <dd>{{ $ticket->sales_channel === 'counter' ? 'Tại quầy' : 'Trực tuyến' }}</dd>
                    </div>
                </dl>
            </section>

            <section class="ticket-detail__card" aria-labelledby="ticket-checkin-title">
                <div class="ticket-detail__section-head ticket-detail__section-head--spread">
                    <div class="ticket-detail__section-head">
                        <span class="ticket-detail__section-icon ticket-detail__section-icon--green">@include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 19])</span>
                        <div><span class="ticket-detail__section-kicker">MÃ CHECK-IN CHUNG</span><h2 id="ticket-checkin-title">{{ $showtimeCancelled ? 'Suất chiếu đã hủy' : ($bookingReady > 0 ? 'Chọn ghế cần check-in' : ($bookingChecked === $bookingTickets->count() ? 'Đã check-in toàn bộ ghế' : 'Trạng thái ghế trong lượt đặt')) }}</h2></div>
                    </div>
                    <strong class="ticket-detail__checkin-progress">{{ $bookingChecked }}/{{ $bookingTickets->count() }} ghế đã check-in</strong>
                </div>
                @if($showtimeCancelled)
                    <p class="ticket-detail__checkin-note">Không thể check-in suất đã hủy. Kiểm tra yêu cầu hoàn tiền và đối soát khoản thu trước khi xử lý tiếp.</p>
                @elseif($bookingReady > 0)
                    <p class="ticket-detail__checkin-note">Có thể dùng lại mã {{ $qrText }} để check-in các ghế còn lại vào thời điểm khác.</p>
                @else
                    <p class="ticket-detail__checkin-note">{{ $bookingChecked === $bookingTickets->count() ? 'Tất cả ghế trong lượt đặt đã được check-in.' : 'Không còn ghế đã thanh toán đang chờ check-in trong lượt đặt.' }}</p>
                @endif
                <form method="POST" action="{{ route('admin.tickets.booking-checkin', $ticket) }}">
                    @csrf
                    <input type="hidden" name="selection" value="selected">
                    <div class="ticket-detail__checkin-seats">
                        @foreach($bookingTickets as $bookingTicket)
                            @php
                                $seatName = ($bookingTicket->seat?->seat_row ?? '').($bookingTicket->seat?->seat_number ?? '');
                                $seatReady = !$showtimeCancelled && $bookingTicket->status === 'confirmed' && $bookingTicket->paidCapture() !== null;
                                $seatState = $bookingTicket->status === 'used' ? 'Đã check-in' : ($bookingTicket->status === 'no_show' ? 'Không đến' : ($bookingTicket->status === 'cancelled' ? 'Đã hủy / quá hạn' : ($seatReady ? 'Chờ check-in' : 'Chưa thanh toán')));
                            @endphp
                            <label class="ticket-detail__checkin-seat {{ $seatReady ? 'is-ready' : 'is-inactive' }}">
                                @if($seatReady)<input type="checkbox" name="ticket_ids[]" value="{{ $bookingTicket->id }}" aria-label="Chọn ghế {{ $seatName }}">@endif
                                <span><strong>Ghế {{ $seatName }}</strong><small>Vé #{{ $bookingTicket->id }} · {{ $seatState }}</small>
                                    @if($bookingTicket->checkin)<small>{{ $bookingTicket->checkin->checked_in_at?->format('H:i · d/m/Y') }} · {{ $bookingTicket->checkin->actor?->name ?? 'Nhân viên' }}</small>@endif
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @if($bookingReady)
                        <button type="submit" class="ticket-detail__button ticket-detail__button--primary ticket-detail__checkin-submit">Check-in ghế đã chọn</button>
                    @endif
                </form>
                @if($bookingReady > 1)
                    <form method="POST" action="{{ route('admin.tickets.booking-checkin', $ticket) }}" data-confirm="Check-in toàn bộ {{ $bookingReady }} ghế còn lại đã thanh toán trong lượt đặt này?">
                        @csrf
                        <input type="hidden" name="selection" value="all">
                        <button type="submit" class="ticket-detail__button ticket-detail__checkin-all">Check-in toàn bộ {{ $bookingReady }} ghế còn lại</button>
                    </form>
                @endif
            </section>

            <div class="ticket-detail__pair">
                <section class="ticket-detail__card" aria-labelledby="ticket-seat-title">
                    <div class="ticket-detail__section-head">
                        <span class="ticket-detail__section-icon ticket-detail__section-icon--blue">
                            @include('admin.partials.icon', ['name' => 'armchair', 'size' => 19])
                        </span>
                        <div>
                            <span class="ticket-detail__section-kicker">CHỖ NGỒI</span>
                            <h2 id="ticket-seat-title">Ghế đã chọn</h2>
                        </div>
                    </div>
                    <div class="ticket-detail__seat">
                        <strong>{{ $seatLabel }}</strong>
                        <span>{{ $seatTypes[strtolower($seat?->seat_type ?? '')] ?? ($seat?->seat_type ?: 'Chưa rõ loại ghế') }}</span>
                    </div>
                    <dl class="ticket-detail__facts ticket-detail__facts--single">
                        <div><dt>Phụ thu ghế</dt><dd>{{ number_format(isset($ticket->pricing_snapshot['seat_surcharge']) ? $ticket->pricing_snapshot['seat_surcharge'] / 100 : ($seat?->extra_price ?? 0), 0, ',', '.') }} đ</dd></div>
                        @if($ticket->pricing_snapshot)
                            <div><dt>Giá cơ bản lúc bán</dt><dd>{{ number_format($ticket->pricing_snapshot['base_price'] / 100, 0, ',', '.') }} đ</dd></div>
                            @if(($ticket->pricing_snapshot['rule_adjustment'] ?? 0) != 0)
                                <div><dt>Điều chỉnh bảng giá</dt><dd>{{ number_format($ticket->pricing_snapshot['rule_adjustment'] / 100, 0, ',', '.') }} đ</dd></div>
                            @endif
                            @if(!empty($ticket->pricing_snapshot['rule_ids']))
                                <div><dt>Quy tắc đã áp dụng</dt><dd>#{{ implode(', #', $ticket->pricing_snapshot['rule_ids']) }}</dd></div>
                            @endif
                        @endif
                        <div><dt>Giá vé này</dt><dd>{{ number_format(($ticket->pricing_snapshot['final_price'] ?? null) !== null ? $ticket->pricing_snapshot['final_price'] / 100 : $ticket->price, 0, ',', '.') }} đ</dd></div>
                        @if(isset($ticket->pricing_snapshot['paid_cents']))
                            <div><dt>Giảm giá phân bổ cho vé</dt><dd>{{ number_format($ticket->pricing_snapshot['discount_cents'] / 100, 0, ',', '.') }} đ</dd></div>
                            <div><dt>Đã thu cho vé này</dt><dd>{{ number_format($ticket->pricing_snapshot['paid_cents'] / 100, 0, ',', '.') }} đ</dd></div>
                        @endif
                    </dl>
                </section>

                <section class="ticket-detail__card" aria-labelledby="ticket-customer-title">
                    <div class="ticket-detail__section-head">
                        <span class="ticket-detail__section-icon ticket-detail__section-icon--purple">
                            @include('admin.partials.icon', ['name' => 'users', 'size' => 19])
                        </span>
                        <div>
                            <span class="ticket-detail__section-kicker">KHÁCH HÀNG</span>
                            <h2 id="ticket-customer-title">Người mua vé</h2>
                        </div>
                    </div>
                    <div class="ticket-detail__customer">
                        <strong>{{ $ticket->user?->name ?? 'Khách vãng lai' }}</strong>
                        <span>{{ $ticket->user ? 'Thành viên' : 'Mua không cần tài khoản' }}</span>
                    </div>
                    <dl class="ticket-detail__facts ticket-detail__facts--single">
                        @if($ticket->user?->email)
                            <div><dt>Email</dt><dd class="ticket-detail__wrap">{{ $ticket->user->email }}</dd></div>
                        @endif
                        @if($ticket->user?->phone)
                            <div><dt>Số điện thoại</dt><dd>{{ $ticket->user->phone }}</dd></div>
                        @endif
                        @if($ticket->sales_channel === 'counter')
                            <div><dt>Nhân viên bán</dt><dd>{{ $ticket->seller?->name ?? 'Nhân viên' }}</dd></div>
                        @endif
                    </dl>
                </section>
            </div>

            <section class="ticket-detail__card" aria-labelledby="ticket-combo-title">
                <div class="ticket-detail__section-head ticket-detail__section-head--spread">
                    <div class="ticket-detail__section-head">
                        <span class="ticket-detail__section-icon ticket-detail__section-icon--yellow">
                            @include('admin.partials.icon', ['name' => 'popcorn', 'size' => 19])
                        </span>
                        <div>
                            <span class="ticket-detail__section-kicker">ĐỒ ĂN & THỨC UỐNG</span>
                            <h2 id="ticket-combo-title">Combo đi kèm lượt đặt</h2>
                        </div>
                    </div>
                    @if($bookingFoodOrders->isNotEmpty())
                        <strong class="ticket-detail__section-total">{{ number_format($comboTotal, 0, ',', '.') }} đ</strong>
                    @endif
                </div>
                @if($bookingFoodOrders->isEmpty())
                    <p class="ticket-detail__empty">Lượt đặt này không có combo đi kèm.</p>
                @else
                    <div class="ticket-detail__orders">
                        @foreach($bookingFoodOrders as $foodOrder)
                            <div class="ticket-detail__order {{ $foodOrder->fulfilled_at ? 'is-complete' : '' }}">
                                <div class="ticket-detail__order-head">
                                    <div>
                                        <span>Mã nhận đồ</span>
                                        <strong>{{ $foodOrder->receiptCode() }}</strong>
                                    </div>
                                    <span class="ticket-detail__order-status {{ $foodOrder->fulfilled_at ? 'is-complete' : '' }}">
                                        @if($foodOrder->fulfilled_at)
                                            @include('admin.partials.icon', ['name' => 'circle-check', 'size' => 16])
                                        @endif
                                        {{ $foodOrder->fulfilled_at ? 'Đã nhận đủ' : ($foodOrder->status === 'cancelled' ? 'Đã hủy' : ($foodOrder->fulfilledQuantity() ? 'Đã nhận '.$foodOrder->fulfilledQuantity().'/'.$foodOrder->totalQuantity().' phần' : 'Chờ nhận đồ')) }}
                                    </span>
                                </div>
                                @if($foodOrder->items->isNotEmpty())
                                    <ul class="ticket-detail__order-items">
                                        @foreach($foodOrder->items as $item)
                                            <li>
                                                <img class="ticket-detail__food-thumb" src="{{ $item->foodItem?->imageUrl() ?? asset('assets/images/ui/food-placeholder.svg') }}" alt="{{ $item->product_name ?? $item->foodItem?->name ?? 'Bắp nước' }}" loading="lazy" width="44" height="44">
                                                <span><b>{{ $item->quantity }}×</b> {{ $item->displayName() }} <small>· Đã giao {{ $item->fulfilled_quantity }}/{{ $item->quantity }}</small></span>
                                                <strong>{{ number_format($item->price * $item->quantity, 0, ',', '.') }} đ</strong>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                @if(auth()->user()->hasAdminPermission('food-sales.manage'))
                                    <div class="ticket-detail__order-controls">
                                        <a class="ticket-detail__button" href="{{ route('admin.food-orders.show', $foodOrder) }}">Chi tiết combo @include('admin.partials.icon', ['name' => 'arrow-right', 'size' => 14])</a>
                                        @if($foodOrder->isReadyForPickup())
                                            <form method="POST" action="{{ route('admin.food-orders.fulfill', $foodOrder) }}" data-confirm="Xác nhận đã giao toàn bộ bắp nước còn lại của đơn {{ $foodOrder->receiptCode() }}?">
                                                @csrf
                                                <button type="submit" class="ticket-detail__button ticket-detail__button--primary">Xác nhận đã giao combo</button>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                                <div class="ticket-detail__order-total"><span>Tổng đơn</span><strong>{{ number_format($foodOrder->total_price, 0, ',', '.') }} đ</strong></div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="ticket-detail__card" aria-labelledby="ticket-payment-title">
                <div class="ticket-detail__section-head">
                    <span class="ticket-detail__section-icon ticket-detail__section-icon--green">
                        @include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])
                    </span>
                    <div>
                        <span class="ticket-detail__section-kicker">GIAO DỊCH</span>
                        <h2 id="ticket-payment-title">Thông tin thanh toán</h2>
                    </div>
                </div>
                <dl class="ticket-detail__facts">
                    <div><dt>Trạng thái</dt><dd>{{ $paymentLabels[$payStatus] ?? $payStatus }}</dd></div>
                    <div><dt>Phương thức</dt><dd>{{ $paymentMethods[strtolower($payment?->method ?? '')] ?? ($payment?->method ?: '—') }}</dd></div>
                    <div><dt>Số tiền thanh toán</dt><dd>{{ number_format($ticket->paidAmount() ?? $payment?->amount ?? 0, 0, ',', '.') }} đ</dd></div>
                    <div><dt>Thanh toán lúc</dt><dd>{{ $paidAt }}</dd></div>
                    <div><dt>Tạo vé lúc</dt><dd>{{ $createdAt }}</dd></div>
                    @if($bookingInvoice?->invoice_code)
                        <div><dt>Mã hóa đơn</dt><dd class="ticket-detail__wrap">{{ $bookingInvoice->invoice_code }}</dd></div>
                    @endif
                </dl>
            </section>
        </div>

        <aside class="ticket-detail__side" aria-label="Mã vé và tổng thanh toán">
            <section class="ticket-detail__pass" aria-labelledby="ticket-qr-title">
                <div class="ticket-detail__pass-top">
                    <span>TD CINEMA</span>
                    @include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 22])
                </div>
                <div class="ticket-detail__pass-body">
                    <span class="ticket-detail__section-kicker">LƯỢT ĐẶT · {{ $bookingTickets->count() }} GHẾ</span>
                    <h2 id="ticket-qr-title">Mã check-in chung</h2>
                    <div class="ticket-detail__qr {{ !$bookingReady ? 'ticket-detail__qr--inactive' : '' }}">
                        <img src="{{ $qrDataUri }}" alt="Mã QR check-in lượt đặt {{ $qrText }}">
                    </div>
                    <p>{{ $bookingReady ? 'Mã này áp dụng cho các ghế còn chờ check-in trong lượt đặt.' : 'Không còn ghế đã thanh toán nào chờ check-in.' }}</p>
                    <span class="ticket-detail__qr-code">{{ $qrText }}</span>
                </div>
                <div class="ticket-detail__pass-foot">
                    <span>SUẤT CHIẾU <strong>{{ $start }}</strong></span>
                    <span>GHẾ <strong>{{ $bookingSeats }}</strong></span>
                </div>
            </section>

            <section class="ticket-detail__card ticket-detail__summary" aria-labelledby="ticket-summary-title">
                <div class="ticket-detail__section-head">
                    <span class="ticket-detail__section-icon ticket-detail__section-icon--orange">
                        @include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])
                    </span>
                    <div>
                        <span class="ticket-detail__section-kicker">TỔNG QUAN</span>
                        <h2 id="ticket-summary-title">Tổng thanh toán</h2>
                    </div>
                </div>
                <dl class="ticket-detail__summary-lines">
                    <div>
                        <dt>Vé trong lượt đặt{{ $ticket->order?->source === 'counter' && $hasDiscountSnapshot ? ' (sau ưu đãi)' : '' }}</dt>
                        <dd>{{ number_format($ticketTotal, 0, ',', '.') }} đ</dd>
                    </div>
                    <div><dt>Combo đi kèm{{ $ticket->order?->source === 'counter' && $hasDiscountSnapshot ? ' (sau ưu đãi)' : '' }}</dt><dd>{{ number_format($comboTotal, 0, ',', '.') }} đ</dd></div>
                    @if($discountTotal > 0)
                        <div><dt>Giá trước ưu đãi</dt><dd>{{ number_format($grossTotal, 0, ',', '.') }} đ</dd></div>
                        @if($hasDiscountSnapshot)
                            @if($membershipDiscount > 0)<div><dt>Ưu đãi thành viên</dt><dd>-{{ number_format($membershipDiscount, 0, ',', '.') }} đ</dd></div>@endif
                            @if($promotionDiscount > 0)<div><dt>Mã {{ $bookingInvoice?->promotion?->code ?? 'khuyến mãi' }}</dt><dd>-{{ number_format($promotionDiscount, 0, ',', '.') }} đ</dd></div>@endif
                            @if(($bookingInvoice?->points_redeemed ?? 0) > 0)<div><dt>Đổi {{ number_format($bookingInvoice->points_redeemed, 0, ',', '.') }} Stars</dt><dd>-{{ number_format($bookingInvoice->redemption_discount_amount, 0, ',', '.') }} đ</dd></div>@endif
                        @else
                            <div><dt>Ưu đãi</dt><dd>-{{ number_format($discountTotal, 0, ',', '.') }} đ</dd></div>
                        @endif
                    @endif
                </dl>
                @if($bookingInvoice?->promotion)
                    <p class="ticket-detail__discount">Đã áp dụng mã {{ $bookingInvoice->promotion->code }} · {{ $bookingInvoice->promotion->name }}</p>
                @elseif(($bookingInvoice?->membership_discount ?? 0) > 0)
                    <p class="ticket-detail__discount">Đã áp dụng ưu đãi hạng {{ $bookingInvoice->membership_level_name }}</p>
                @endif
                <div class="ticket-detail__grand-total"><span>Tổng cộng</span><strong>{{ number_format($grandTotal, 0, ',', '.') }} đ</strong></div>
                @if($cashSale)
                    <dl class="ticket-detail__summary-lines" aria-label="Đối chiếu tiền mặt">
                        <div><dt>Tiền khách đưa</dt><dd>{{ number_format($cashSale->cash_received, 0, ',', '.') }} đ</dd></div>
                        <div><dt>Tiền thối</dt><dd>{{ number_format($cashSale->cash_change, 0, ',', '.') }} đ</dd></div>
                    </dl>
                @endif
                @if($bookingTickets->count() > 1)
                    <p class="ticket-detail__summary-note">Tổng của cả lượt đặt {{ $bookingTickets->count() }} ghế.</p>
                @endif
            </section>
        </aside>
    </div>

</div>
@endsection
