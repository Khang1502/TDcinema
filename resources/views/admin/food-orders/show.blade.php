@extends('admin.layouts.app')
@section('title', 'Đơn bắp nước #'.$order->id)
@include('admin.partials.directory-assets')
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/food-orders.css') }}?v={{ filemtime(public_path('assets/css/admin/food-orders.css')) }}">
@endpush
@section('content')
@php
    $channel = !$order->ticket_id ? 'Tại quầy · độc lập' : ($order->sold_by ? 'Tại quầy · kèm vé' : 'Online · kèm vé');
    $payment = $order->paidPayment ?? $order->payment ?? $order->ticket?->paidPayment ?? $order->ticket?->payment;
    $invoice = $order->order?->invoices->first();
    $paid = $order->isPaid();
    $ready = $order->isReadyForPickup();
    $fulfilledQuantity = $order->fulfilledQuantity();
    $totalQuantity = $order->totalQuantity();
    $remainingQuantity = max(0, $totalQuantity - $fulfilledQuantity);
    $state = $order->fulfilled_at ? 'Đã giao' : ($order->status === 'cancelled' ? 'Đã hủy' : ($paid ? ($fulfilledQuantity ? 'Đã giao '.$fulfilledQuantity.'/'.$totalQuantity.' phần' : ($order->hasComponentDelivery() ? 'Đang giao thành phần' : 'Chờ giao')) : 'Chưa thanh toán'));
    $tone = $order->fulfilled_at ? 'success' : ($order->status === 'cancelled' ? 'danger' : ($ready ? 'warning' : ''));
    $showtime = $order->ticket?->showtime;
    $pickupQrUrl = \App\Support\FoodPickupQr::dataUri($order->pickupQrCode());
    $refund = $order->refundRequests->sortByDesc('id')->first();
    $refundSettled = $refund?->hasSettlementEvidence() ?? false;
    $canRequestRefund = !$refund && $order->status === 'completed' && $order->fulfilled_at === null
        && $order->items->isNotEmpty() && $fulfilledQuantity === 0 && !$order->hasComponentDelivery()
        && $order->fulfillments->isEmpty() && ($order->paidPayment !== null
            || (\Illuminate\Support\Facades\Schema::hasTable('payment_allocations')
                && \App\Models\PaymentAllocation::where('food_order_id', $order->id)
                ->whereHas('payment', fn ($capture) => $capture->where('status', 'paid'))->exists()));
    $canApproveRefund = in_array(auth()->user()->role, ['admin', 'manager'], true);
@endphp
<div class="ad-page food-detail">
    <nav class="food-detail__nav" aria-label="Điều hướng bắp nước">
        <a class="ad-button" href="{{ route('admin.food-orders.index') }}">
            @include('admin.partials.icon', ['name' => 'arrow-left', 'size' => 16]) Quay về Quản lý bắp nước
        </a>
        <span>Đơn #{{ $order->id }}</span>
    </nav>
    <header class="ad-heading">
        <div>
            <span class="ad-kicker">TD CINEMA · CHI TIẾT ĐƠN BẮP NƯỚC</span>
            <h1>Đơn bắp nước #{{ $order->id }}</h1>
            <p>{{ $channel }} · Tạo lúc {{ $order->created_at?->format('H:i · d/m/Y') ?? '—' }}</p>
            <div class="ad-badges"><span class="ad-badge {{ $tone }}">{{ $state }}</span><span class="ad-badge {{ $refundSettled ? 'warning' : ($paid ? 'success' : 'warning') }}">{{ $refundSettled ? 'Đã hoàn tiền theo chứng từ' : ($paid ? 'Đã thanh toán' : 'Chưa thanh toán') }}</span></div>
        </div>
        @if($order->canPrintCounterReceipt() || $ready)
            <div class="food-detail__header-actions">
                @if($order->canPrintCounterReceipt())
                    <a class="ad-button" href="{{ route('admin.food-orders.receipt', $order) }}">@include('admin.partials.icon', ['name' => 'printer', 'size' => 17]) In phiếu nhận đồ</a>
                @endif
                @if($ready)
                    <form method="POST" action="{{ route('admin.food-orders.fulfill', $order) }}">
                        @csrf
                        <button class="ad-button success" type="submit">@include('admin.partials.icon', ['name' => 'square-check', 'size' => 17]) {{ $totalQuantity ? 'Xác nhận đã giao '.$remainingQuantity.' phần còn lại' : 'Xác nhận đã giao bắp nước' }}</button>
                    </form>
                @endif
            </div>
        @endif
        @if($order->sold_by && ! $order->ticket_id && $paid && ! $order->canPrintCounterReceipt())
            <p class="food-detail__print-unavailable">Chưa thể in phiếu chính xác: đơn cũ thiếu thông tin lúc bán hoặc số tiền chưa khớp. Hãy đối soát chứng từ gốc.</p>
        @endif
    </header>
    @if($errors->any())
        <div class="ad-panel food-admin__alert" data-inline-notification role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <section class="ad-panel" aria-labelledby="food-refund-title">
        <div class="food-detail__section-title">
            <span class="food-detail__section-icon food-detail__section-icon--blue">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])</span>
            <div><span class="ad-kicker">CHỨNG TỪ HOÀN TIỀN</span><h2 id="food-refund-title">Hoàn bắp nước</h2></div>
        </div>
        @if($refund)
            <p class="food-detail__note">{{ $refund->status === 'pending' ? 'Chờ quản lý duyệt' : ($refund->status === 'approved' ? 'Đã duyệt · chưa xác nhận chi' : ($refundSettled ? 'Đã hoàn tiền theo chứng từ' : 'Cần đối soát trạng thái')) }} · {{ number_format((float) $refund->amount, 2, ',', '.') }} đ</p>
            <p class="food-detail__note">Lý do: {{ $refund->reason }} · Người yêu cầu: {{ $refund->requester?->name ?? 'Hệ thống' }}</p>
            @if($refund->status === 'pending' && $canApproveRefund)
                <form method="POST" action="{{ route('admin.food-refunds.approve', $refund) }}">@csrf
                    <button class="ad-button" type="submit">Duyệt hoàn bắp nước</button>
                </form>
            @elseif($refund->status === 'approved' && $canApproveRefund)
                <form method="POST" action="{{ route('admin.food-refunds.settle', $refund) }}" class="space-y-2">@csrf
                    <label for="food-refund-reference-{{ $refund->id }}">Mã biên nhận / tham chiếu đã chi</label>
                    <input id="food-refund-reference-{{ $refund->id }}" name="settlement_reference" maxlength="120" required class="w-full rounded-lg border border-slate-600 bg-slate-900 px-3 py-2 text-white" value="{{ old('settlement_reference') }}">
                    <button class="ad-button" type="submit">Xác nhận tiền đã hoàn</button>
                </form>
            @elseif($refundSettled)
                <p class="food-detail__note">Đã chi lúc {{ $refund->settled_at?->format('H:i · d/m/Y') }} · {{ $refund->settler?->name ?? 'Quản lý' }} · Tham chiếu {{ $refund->settlement_reference }}</p>
            @endif
        @elseif($canRequestRefund)
            <p class="food-detail__note">Chỉ gửi yêu cầu khi khách chưa nhận bất kỳ phần hoặc thành phần nào. Quản lý sẽ duyệt và xác nhận chi riêng.</p>
            <form method="POST" action="{{ route('admin.food-orders.refund-request', $order) }}" class="space-y-2">@csrf
                <label for="food-refund-reason">Lý do yêu cầu hoàn</label>
                <textarea id="food-refund-reason" name="reason" rows="2" minlength="5" maxlength="500" required class="w-full rounded-lg border border-slate-600 bg-slate-900 px-3 py-2 text-white">{{ old('reason') }}</textarea>
                <button class="ad-button" type="submit">Gửi yêu cầu hoàn bắp nước</button>
            </form>
        @else
            <p class="food-detail__note">Đơn đã giao một phần, đã giao đủ hoặc khoản thu chưa phân bổ rõ. Cần đối soát chứng từ trước khi quyết định hoàn.</p>
        @endif
    </section>
    <div class="food-detail__layout">
        <div class="food-detail__main">
            <section class="ad-panel" aria-labelledby="food-items-title">
                <div class="food-detail__section-title">
                    <span class="food-detail__section-icon">@include('admin.partials.icon', ['name' => 'popcorn', 'size' => 19])</span>
                    <div><span class="ad-kicker">ĐƠN HÀNG</span><h2 id="food-items-title">Bắp nước cần giao</h2></div>
                </div>
                @if($totalQuantity)
                    <p class="food-detail__progress">Lượt đặt gồm {{ $totalQuantity }} phần · Đã giao {{ $fulfilledQuantity }} · Còn {{ $remainingQuantity }} phần</p>
                @endif
                @if($order->items->isEmpty())
                    <p class="food-detail__legacy">{{ !$order->sold_by && $order->ticket_id ? 'Đơn online cũ chưa lưu chi tiết từng món.' : 'Đơn này chưa có chi tiết sản phẩm.' }} Đối chiếu tổng tiền và mã nhận đồ với khách trước khi giao.</p>
                @else
                    <ul class="food-detail__items">
                        @foreach($order->items as $item)
                            <li>
                                <img class="food-detail__thumb" src="{{ $item->foodItem?->imageUrl() ?? asset('assets/images/ui/food-placeholder.svg') }}" alt="{{ $item->product_name ?? $item->foodItem?->name ?? 'Bắp nước' }}" loading="lazy" width="48" height="48">
                                <span class="food-detail__qty">{{ $item->quantity }}×</span>
                                <div>
                                    <strong>{{ $item->displayName() }}</strong>
                                    <small>{{ number_format($item->price, 0, ',', '.') }} đ / phần · Đã giao {{ $item->fulfilled_quantity }}/{{ $item->quantity }}</small>
                                    @if($item->fulfilled_at)<small>Hoàn tất lúc {{ $item->fulfilled_at->format('H:i · d/m/Y') }}</small>@endif
                                    @if($item->components_snapshot)
                                        <div class="food-detail__components" aria-label="Thành phần combo đã bán">
                                            @foreach($item->components_snapshot as $index => $component)
                                                @php $componentTotal = $item->quantity * $component['quantity']; $componentRemaining = max(0, $componentTotal - $component['fulfilled']); @endphp
                                                <div class="food-detail__component">
                                                    <span>{{ $component['name'] }} · Đã giao {{ $component['fulfilled'] }}/{{ $componentTotal }}</span>
                                                    @if($ready && $componentRemaining > 0)
                                                        <form method="POST" action="{{ route('admin.food-orders.items.components.fulfill', [$order, $item, $index]) }}">
                                                            @csrf
                                                            <label for="food-component-{{ $item->id }}-{{ $index }}">Số lượng giao</label>
                                                            <input id="food-component-{{ $item->id }}-{{ $index }}" name="quantity" type="number" min="1" max="{{ $componentRemaining }}" value="1" required>
                                                            <button class="ad-button success" type="submit">Xác nhận đã giao</button>
                                                        </form>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @elseif($item->product_name === null)
                                        <small>Đơn cũ không lưu thành phần tại lúc bán; đối chiếu với khách và giao theo số phần.</small>
                                    @endif
                                </div>
                                <b>{{ number_format($item->price * $item->quantity, 0, ',', '.') }} đ</b>
                                @if($ready && ! $item->components_snapshot && $item->remainingQuantity() > 0)
                                    <form class="food-detail__item-actions" method="POST" action="{{ route('admin.food-orders.items.fulfill', [$order, $item]) }}">
                                        @csrf
                                        <button class="ad-button success" type="submit" name="quantity" value="1">Xác nhận đã giao 1 phần</button>
                                        @if($item->remainingQuantity() > 1)
                                            <button class="ad-button" type="submit" name="quantity" value="{{ $item->remainingQuantity() }}">Cả {{ $item->remainingQuantity() }} phần</button>
                                        @endif
                                    </form>
                                @elseif($item->remainingQuantity() === 0)
                                    <span class="ad-badge success">Đã giao đủ</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="ad-panel" aria-labelledby="food-fulfillment-history-title">
                <div class="food-detail__section-title">
                    <span class="food-detail__section-icon food-detail__section-icon--green">@include('admin.partials.icon', ['name' => 'circle-check', 'size' => 19])</span>
                    <div><span class="ad-kicker">LỊCH SỬ GIAO ĐỒ</span><h2 id="food-fulfillment-history-title">Các lần đã giao</h2></div>
                </div>
                @if($order->fulfillments->isEmpty())
                    <p class="food-detail__legacy">{{ $order->fulfilled_at ? 'Đơn cũ đã giao trước khi có nhật ký chi tiết.' : 'Chưa giao phần bắp nước nào.' }}</p>
                @else
                    <ol class="food-detail__history">
                        @foreach($order->fulfillments->sortBy('id') as $delivery)
                            <li>
                                <strong>{{ $delivery->quantity }} × {{ $delivery->component_name ?? $delivery->item?->displayName() ?? 'Sản phẩm cũ' }}</strong>
                                <span>{{ $delivery->fulfilled_at?->format('H:i · d/m/Y') }} · {{ $delivery->actor?->name ?? 'Nhân viên' }}</span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            @if($order->ticket_id)
                <section class="ad-panel" aria-labelledby="food-ticket-title">
                    <div class="food-detail__section-title">
                        <span class="food-detail__section-icon food-detail__section-icon--blue">@include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 19])</span>
                        <div><span class="ad-kicker">MUA KÈM VÉ PHIM</span><h2 id="food-ticket-title">Suất chiếu liên quan</h2></div>
                    </div>
                    <div class="food-detail__movie">
                        <img src="{{ $showtime?->movie?->posterUrl() ?? asset('assets/images/ui/movie-placeholder.svg') }}" alt="Poster {{ $showtime?->movie?->title ?? 'phim' }}" loading="lazy" width="56" height="80">
                        <strong>{{ $showtime?->movie?->title ?? 'Phim' }}</strong>
                    </div>
                    <dl class="food-detail__facts">
                        <div><dt>Phim</dt><dd>{{ $showtime?->movie?->title ?? '—' }}</dd></div>
                        <div><dt>Suất chiếu</dt><dd>{{ $showtime?->start_time?->format('H:i · d/m/Y') ?? '—' }}</dd></div>
                        <div><dt>Rạp / phòng</dt><dd>{{ $showtime?->room?->cinema?->name ?? '—' }} · {{ $showtime?->room?->name ?? '—' }}</dd></div>
                        <div><dt>Vé liên kết</dt><dd>#{{ $order->ticket_id }} @if(auth()->user()->hasAdminPermission('tickets.manage'))<a href="{{ route('admin.tickets.show', $order->ticket_id) }}">Xem vé @include('admin.partials.icon', ['name' => 'arrow-right', 'size' => 13])</a>@endif</dd></div>
                    </dl>
                </section>
            @endif
        </div>
        <aside class="food-detail__side" aria-label="Thông tin nhận đồ">
            <section class="food-detail__pickup">
                <span class="ad-kicker">MÃ NHẬN BẮP NƯỚC</span>
                <img class="food-detail__pickup-qr" src="{{ $pickupQrUrl }}" alt="QR nhận bắp nước {{ $order->receiptCode() }}" width="192" height="192">
                <strong>{{ $order->receiptCode() }}</strong>
                <p>Quét QR của khách để tìm đơn, rồi đối chiếu trước khi xác nhận giao đồ.</p>
                <span class="ad-badge {{ $tone }}">{{ $state }}</span>
            </section>
            <section class="ad-panel" aria-labelledby="food-customer-title">
                <div class="food-detail__section-title">
                    <span class="food-detail__section-icon food-detail__section-icon--purple">@include('admin.partials.icon', ['name' => 'users', 'size' => 19])</span>
                    <div><span class="ad-kicker">NGƯỜI MUA</span><h2 id="food-customer-title">Khách hàng</h2></div>
                </div>
                <dl class="food-detail__facts">
                    <div><dt>Tên khách</dt><dd>{{ $order->user?->name ?? 'Khách vãng lai' }}</dd></div>
                    @if($order->user?->phone)<div><dt>Số điện thoại</dt><dd>{{ $order->user->phone }}</dd></div>@endif
                    @if($order->user?->email)<div><dt>Email</dt><dd class="food-detail__wrap">{{ $order->user->email }}</dd></div>@endif
                    @if($order->sold_by)<div><dt>Nhân viên bán</dt><dd>{{ $order->seller?->name ?? 'Nhân viên' }}</dd></div>@endif
                </dl>
            </section>
            <section class="ad-panel" aria-labelledby="food-payment-title">
                <div class="food-detail__section-title">
                    <span class="food-detail__section-icon food-detail__section-icon--green">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 19])</span>
                    <div><span class="ad-kicker">THANH TOÁN & GIAO ĐỒ</span><h2 id="food-payment-title">Tổng quan đơn</h2></div>
                </div>
                <dl class="food-detail__facts">
                    @if($invoice)
                        <div><dt>Mã hóa đơn</dt><dd class="food-detail__wrap">{{ $invoice->invoice_code }}</dd></div>
                        @if((float) $invoice->membership_discount > 0)
                            <div><dt>Ưu đãi hạng thành viên</dt><dd>−{{ number_format($invoice->membership_discount, 0, ',', '.') }} đ</dd></div>
                        @endif
                        @if((float) $invoice->promotion_discount_amount > 0)
                            <div><dt>Mã {{ $invoice->promotion?->code ?? 'khuyến mãi' }}</dt><dd>−{{ number_format($invoice->promotion_discount_amount, 0, ',', '.') }} đ</dd></div>
                        @endif
                        @if($invoice->points_earned > 0)
                            <div><dt>Stars đã cộng</dt><dd>+{{ number_format($invoice->points_earned, 0, ',', '.') }}</dd></div>
                        @endif
                    @endif
                    <div><dt>Giá trị bắp nước</dt><dd>{{ number_format($order->total_price, 0, ',', '.') }} đ</dd></div>
                    @if(auth()->user()->role === 'admin')
                        @php $standardCostCents = $order->knownStandardCostCents(); @endphp
                        <div><dt>Giá vốn chuẩn lúc bán</dt><dd>
                            @if($standardCostCents === null)
                                Chưa đủ dữ liệu giá vốn
                            @else
                                {{ number_format(intdiv($standardCostCents, 100), 0, ',', '.') }}{{ $standardCostCents % 100 ? ','.str_pad((string) ($standardCostCents % 100), 2, '0', STR_PAD_LEFT) : '' }} đ
                            @endif
                        </dd></div>
                    @endif
                    <div><dt>Thanh toán</dt><dd>{{ $paid ? 'Đã thanh toán' : ($payment?->status === 'refunded' ? 'Đã hoàn tiền' : 'Chưa thanh toán') }}</dd></div>
                    <div><dt>Phương thức</dt><dd>{{ ['cash' => 'Tiền mặt', 'bank_transfer' => 'Chuyển khoản', 'complimentary' => 'Đơn 0 đ (ưu đãi)', 'momo' => 'MoMo', 'vnpay' => 'VNPay'][$payment?->method ?? ''] ?? ($payment?->method ?: '—') }}</dd></div>
                    @if($order->order?->cash_received !== null)
                        <div><dt>Tiền khách đưa</dt><dd>{{ number_format($order->order->cash_received, 0, ',', '.') }} đ</dd></div>
                        <div><dt>Tiền thối</dt><dd>{{ number_format($order->order->cash_change, 0, ',', '.') }} đ</dd></div>
                    @endif
                    <div><dt>Nhận đồ lúc</dt><dd>{{ $order->fulfilled_at?->format('H:i · d/m/Y') ?? 'Chưa giao' }}</dd></div>
                </dl>
                @if(!$order->payment && $order->ticket_id)<p class="food-detail__note">Đơn bắp nước được thanh toán chung với vé phim.</p>@endif
            </section>
        </aside>
    </div>
</div>
@endsection
