@extends('admin.layouts.app')
@section('title', 'Bán hàng tại quầy')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/counter-sale.css') }}?v={{ filemtime(public_path('assets/css/admin/counter-sale.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/admin/quantity-stepper.css') }}?v={{ filemtime(public_path('assets/css/admin/quantity-stepper.css')) }}">
@endpush

@section('content')
@php
    $initialCustomerType = old('customer_type', old('user_id') ? 'member' : 'guest');
    $initialSeatIds = old('seat_ids', $prefillSeat ? [$prefillSeat] : []);
    $transferReady = $transferMethod?->transferReady() ?? false;
    $transferBankInvalid = $transferMethod?->bank_bin && !\App\Support\VietQrBankDirectory::supports($transferMethod->bank_bin);
    $initialPaymentMethod = old('payment_method', $cashMethod ? 'cash' : ($transferReady ? 'bank_transfer' : 'cash'));
    $foodModeAvailable = auth()->user()->hasAdminPermission('food-sales.manage') && ($cashMethod || $transferReady);
    $initialSaleMode = $foodModeAvailable && old('sale_mode', request('sale_mode')) === 'food' ? 'food' : 'tickets';
@endphp
<div class="counter-sale">
    <header class="counter-sale__heading">
        <p class="counter-sale__eyebrow">BÁN HÀNG TẠI QUẦY</p>
        <h1 data-counter-heading>{{ $initialSaleMode === 'food' ? 'Bán bắp nước tại quầy' : 'Bán vé tại quầy' }}</h1>
        <p data-counter-intro>{{ $initialSaleMode === 'food' ? 'Chọn khách hàng, bắp nước và cách thanh toán trong cùng màn hình bán hàng.' : 'Chọn suất chiếu, ghế ngồi, khách hàng và cách thanh toán để hoàn tất giao dịch.' }}</p>
    </header>

    <div class="counter-sale__shift-status" role="status">
        @if($activeShift)
            Ca #{{ $activeShift->id }} đang mở tại {{ $activeShift->cinema?->name }}.
        @elseif($hasShiftAtPreviousCinema)
            Ca tại rạp trước chưa được đóng. Liên hệ quản trị viên để đóng ca cũ trước khi bán hàng tại rạp hiện tại.
        @else
            Chưa mở ca thu ngân. <a href="{{ route('admin.cashier-shifts.index') }}">Mở ca để bắt đầu bán hàng</a>.
        @endif
    </div>

    @if ($errors->any())
        <div data-inline-notification class="counter-sale__errors" role="alert">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route($initialSaleMode === 'food' ? 'admin.food-orders.store' : 'admin.tickets.store') }}" data-counter-form
          data-ticket-sale-url="{{ route('admin.tickets.store') }}"
          data-max-food-quantity="{{ config('booking_limits.quantity_per_food_item') }}"
          @if($foodModeAvailable) data-food-only-url="{{ route('admin.food-orders.store') }}" @endif
          data-max-seats="{{ config('booking_limits.seats_per_order') }}"
          data-shift-cinema-id="{{ $activeShift?->cinema_id }}"
          data-create-url="{{ route('admin.tickets.create') }}"
          data-showtime-options-url="{{ route('admin.tickets.showtime-options') }}"
          data-member-search-url="{{ route('admin.tickets.member-search') }}"
          data-register-customer-url="{{ route('admin.tickets.register-customer') }}"
          data-member-promotions-url="{{ route('admin.tickets.member-promotions') }}"
          data-initial-promo-code="{{ old('promo_code', '') }}">
        @csrf
        <input type="hidden" name="sale_token" value="{{ $saleToken }}">
        <input type="hidden" name="quoted_amount" value="" data-counter-quoted-amount>

        @if($foodModeAvailable)
            <fieldset class="counter-sale-modes" aria-label="Chọn nội dung giỏ hàng">
                <legend>Giỏ hàng tại quầy</legend>
                <label><input type="radio" name="sale_mode" value="tickets" @checked($initialSaleMode === 'tickets')><span><strong>Vé + bắp nước</strong><small>Bán vé, có thể thêm combo hoặc bắp nước.</small></span></label>
                <label><input type="radio" name="sale_mode" value="food" @checked($initialSaleMode === 'food')><span><strong>Chỉ bắp nước</strong><small>Bán riêng cho khách lẻ hoặc thành viên, thanh toán tiền mặt hoặc chuyển khoản.</small></span></label>
            </fieldset>
        @endif

        <section class="counter-sale__section" aria-labelledby="counter-showtime-title" data-counter-ticket-section @if($initialSaleMode === 'food') hidden @endif>
            <div class="counter-sale__section-head">
                <span class="counter-sale__step">01</span>
                <div>
                    <h2 id="counter-showtime-title">Chọn suất chiếu</h2>
                    <p>@if($activeShift)Chỉ hiện phim có suất còn mở bán tại {{ $activeShift->cinema?->name }} trong 7 ngày tới.@else Chỉ hiện phim đang chiếu và các suất còn mở bán trong 7 ngày tới.@endif</p>
                </div>
            </div>

            <div class="counter-showtime-fields">
                <div class="counter-field">
                    <span id="counter-movie-label">Phim</span>
                    <div class="counter-movie-picker" data-movie-picker>
                        <select data-filter="movie" aria-labelledby="counter-movie-label">
                            <option value="">Chọn phim</option>
                            @foreach($movies as $movie)
                                <option value="{{ $movie->id }}" @selected($selectedShowtime?->movie_id === $movie->id)>{{ $movie->title }}</option>
                            @endforeach
                        </select>
                        <input type="search" class="counter-movie-search" data-movie-search
                            role="combobox" aria-labelledby="counter-movie-label" aria-autocomplete="list"
                            aria-controls="counter-movie-results" aria-expanded="false"
                            placeholder="Nhập tên phim để tìm..." autocomplete="off" hidden>
                        <div class="counter-movie-menu" data-movie-menu hidden>
                            <div id="counter-movie-results" class="counter-movie-results" data-movie-results role="listbox" aria-labelledby="counter-movie-label"></div>
                            <p class="counter-movie-empty" data-movie-empty hidden>Không tìm thấy phim phù hợp.</p>
                        </div>
                    </div>
                </div>
                <label class="counter-field">Rạp
                    <select data-filter="cinema" aria-label="Rạp">
                        <option value="">Chọn rạp</option>
                        @if($selectedShowtime)<option value="{{ $selectedShowtime->room?->cinema_id }}" selected>{{ $selectedShowtime->room?->cinema?->name }}</option>@endif
                    </select>
                </label>
                <label class="counter-field">Phòng
                    <select data-filter="room" aria-label="Phòng">
                        <option value="">Chọn phòng</option>
                        @if($selectedShowtime)<option value="{{ $selectedShowtime->room_id }}" selected>{{ $selectedShowtime->room?->name }}</option>@endif
                    </select>
                </label>
                <label class="counter-field">Ngày chiếu
                    <select data-filter="date" aria-label="Ngày chiếu">
                        <option value="">Chọn ngày</option>
                        @if($selectedShowtime)<option value="{{ $selectedShowtime->start_time->format('Y-m-d') }}" selected>{{ $selectedShowtime->start_time->format('d/m/Y') }}</option>@endif
                    </select>
                </label>
                <label class="counter-field">Giờ chiếu
                    <select name="showtime_id" data-filter="showtime" aria-label="Giờ chiếu" required>
                        <option value="">Chọn giờ chiếu</option>
                        @if($selectedShowtime)
                            <option value="{{ $selectedShowtime->id }}" selected>
                                {{ $selectedShowtime->start_time->format('H:i') }}@if($selectedShowtime->end_time) – {{ $selectedShowtime->end_time->format('H:i') }}@endif
                            </option>
                        @endif
                    </select>
                </label>
            </div>
            <p class="counter-sale__field-error" data-showtime-load-error hidden>Không tải được suất chiếu. Vui lòng chọn lại phim hoặc tải lại trang.</p>
            @if($movies->isEmpty()) <p class="counter-sale__note">Hiện chưa có phim đang chiếu với suất còn mở bán.</p> @endif
            @error('showtime_id') <p class="counter-sale__field-error">{{ $message }}</p> @enderror

            @if ($selectedShowtime)
                @php
                    $selectedMovie = $selectedShowtime->movie;
                @endphp
                <div class="counter-showtime-summary" aria-label="Thông tin suất chiếu đã chọn">
                    <img class="counter-showtime-summary__poster"
                         src="{{ $selectedMovie?->posterUrl() ?? asset('assets/images/ui/movie-placeholder.svg') }}"
                         alt="Poster phim {{ $selectedMovie?->title }}" loading="lazy" width="110" height="160">
                    <div class="counter-showtime-summary__content">
                        <p class="counter-showtime-summary__eyebrow">SUẤT CHIẾU ĐÃ CHỌN</p>
                        <h3>{{ $selectedMovie?->title }}</h3>
                        <div class="counter-showtime-summary__tags">
                            @if($selectedMovie?->age_rating)<span class="counter-showtime-summary__age">{{ $selectedMovie->age_rating }}</span>@endif
                            @if($selectedMovie?->genre)<span>{{ $selectedMovie->genre }}</span>@endif
                            @if($selectedMovie?->duration)<span>{{ $selectedMovie->duration }} phút</span>@endif
                        </div>
                    </div>
                    <dl class="counter-showtime-summary__details">
                        <div><dt>Suất chiếu</dt><dd>{{ $selectedShowtime->start_time->format('H:i') }}@if($selectedShowtime->end_time) – {{ $selectedShowtime->end_time->format('H:i') }}@endif · {{ $selectedShowtime->start_time->format('d/m/Y') }}</dd></div>
                        <div><dt>Rạp</dt><dd>{{ $selectedShowtime->room?->cinema?->name }}</dd></div>
                    </dl>
                </div>
            @endif
        </section>

        <section class="counter-sale__section" aria-labelledby="counter-seats-title" data-seat-section data-counter-ticket-section @if($initialSaleMode === 'food') hidden @endif>
            <div class="counter-sale__section-head counter-sale__section-head--split">
                <div class="counter-sale__section-title">
                    <span class="counter-sale__step">02</span>
                    <div>
                        <h2 id="counter-seats-title">Chọn ghế</h2>
                        <p>Chọn tối đa {{ config('booking_limits.seats_per_order') }} ghế trong cùng suất chiếu.</p>
                    </div>
                </div>
                @if($selectedShowtime)
                    <span class="counter-seat-availability" data-seat-availability>{{ $seats->count() - $bookedSeatIds->intersect($seats->pluck('id'))->count() }} ghế còn trống</span>
                @endif
            </div>

            <div class="counter-sale__empty" data-seat-placeholder hidden>Chọn giờ chiếu để tải sơ đồ ghế của phòng.</div>
            <div data-seat-content>
            @if($selectedShowtime && $seats->isNotEmpty())
                <div class="counter-seat-legend" aria-label="Chú giải trạng thái ghế">
                    <span><i class="counter-seat-legend__dot counter-seat-legend__dot--available"></i> Ghế trống</span>
                    <span><i class="counter-seat-legend__dot counter-seat-legend__dot--selected"></i> Đang chọn</span>
                    <span><i class="counter-seat-legend__dot counter-seat-legend__dot--booked"></i> Không khả dụng</span>
                    @if($seats->contains('seat_type', 'vip')) <span><i class="counter-seat-legend__dot counter-seat-legend__dot--vip"></i> VIP</span> @endif
                    @if($seats->contains('seat_type', 'sweetbox')) <span><i class="counter-seat-legend__dot counter-seat-legend__dot--sweetbox"></i> Ghế đôi</span> @endif
                </div>
                <div class="counter-seat-map-scroll" tabindex="0" aria-label="Sơ đồ ghế, cuộn ngang nếu cần">
                    <div class="counter-seat-map">
                        <div class="counter-seat-screen"><span>MÀN HÌNH</span></div>
                        @foreach($seats->groupBy('seat_row') as $row => $rowSeats)
                            <div class="counter-seat-row">
                                <span class="counter-seat-row__label">{{ $row }}</span>
                                <div class="counter-seat-row__seats">
                                    @foreach($rowSeats as $seat)
                                        @php
                                            $isBooked = $bookedSeatIds->contains($seat->id);
                                            $code = $seat->seat_row.$seat->seat_number;
                                            $price = $seatPrices[$seat->id];
                                        @endphp
                                        <label class="counter-seat counter-seat--{{ $seat->seat_type }} {{ $isBooked ? 'counter-seat--booked' : '' }}" title="{{ $code }} · {{ number_format($price, 0, ',', '.') }}đ{{ $isBooked ? ' · Không khả dụng' : '' }}">
                                            <input type="checkbox" name="seat_ids[]" value="{{ $seat->id }}" data-price="{{ $price }}" data-guest-price="{{ $price }}" data-code="{{ $code }}"
                                                aria-label="Ghế {{ $code }}, {{ number_format($price, 0, ',', '.') }} đồng{{ $isBooked ? ', không khả dụng' : '' }}"
                                                @checked(!$isBooked && in_array($seat->id, $initialSeatIds)) @disabled($isBooked)>
                                            <span class="counter-seat__code">{{ $code }}</span>
                                            <span class="counter-seat__price">{{ $isBooked ? 'Đã có vé' : number_format($price, 0, ',', '.').'đ' }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <span class="counter-seat-row__label">{{ $row }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="counter-seat-summary" aria-live="polite">
                    <div><strong>Ghế đã chọn</strong><span data-counter-selected-seats>Chưa chọn ghế</span></div>
                    <div><strong data-counter-seat-count>0 ghế</strong><span class="counter-seat-summary__total" data-counter-total>0đ</span></div>
                </div>
                <p class="counter-sale__note">Tạm tính trước ưu đãi thành viên. Giá và trạng thái ghế được xác minh lại khi thu tiền.</p>
            @else
                <div class="counter-sale__empty">{{ $selectedShowtime ? 'Phòng chiếu này chưa có ghế khả dụng.' : 'Chọn giờ chiếu để xem sơ đồ ghế của phòng.' }}</div>
            @endif
            </div>
            @error('seat_ids') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
            @error('seat_id') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
        </section>

        <section class="counter-sale__section" aria-labelledby="counter-customer-title">
            <div class="counter-sale__section-head">
                    <span class="counter-sale__step">{{ $initialSaleMode === 'food' ? '01' : '03' }}</span>
                <div>
                    <h2 id="counter-customer-title">Khách hàng</h2>
                    <p>Chọn khách vãng lai hoặc tìm tài khoản thành viên.</p>
                </div>
            </div>
            <div class="counter-customer-choices">
                <label class="counter-customer-choice">
                    <input type="radio" name="customer_type" value="guest" @checked($initialCustomerType !== 'member')>
                    <span class="counter-customer-choice__mark" aria-hidden="true"></span>
                    <span><strong>1. Khách vãng lai</strong><small data-counter-guest-description>{{ $initialSaleMode === 'food' ? 'Bán bắp nước không cần tài khoản' : 'Bán vé không cần tài khoản' }}</small></span>
                </label>
                <label class="counter-customer-choice">
                    <input type="radio" name="customer_type" value="member" @checked($initialCustomerType === 'member')>
                    <span class="counter-customer-choice__mark" aria-hidden="true"></span>
                    <span><strong>2. Thành viên</strong><small>Tìm khách để áp dụng quyền lợi</small></span>
                </label>
            </div>
            <div class="counter-guest-options" data-guest-options @if($initialCustomerType === 'member') hidden @endif>
                <label class="counter-guest-register-choice">
                    <input type="checkbox" data-guest-register-toggle>
                    <span><strong>Khách muốn tạo tài khoản thành viên</strong><small>Nhập thông tin để đăng ký, rồi dùng tài khoản mới cho lượt mua này.</small></span>
                </label>
                <div class="counter-guest-registration" data-guest-registration hidden>
                    <div class="counter-guest-registration__heading"><h3>Đăng ký thành viên mới</h3><p>Khách có thể dùng tài khoản này để đăng nhập như khi tự đăng ký trên website. Nếu đã có tài khoản, hãy chọn Thành viên để tìm kiếm.</p></div>
                    <div class="counter-guest-registration__fields">
                        <label for="counter-register-name">Họ và tên <input id="counter-register-name" type="text" data-register-field="name" maxlength="100" autocomplete="name" required disabled><small data-register-error="name" hidden></small></label>
                        <label for="counter-register-email">Email <input id="counter-register-email" type="email" data-register-field="email" maxlength="150" autocomplete="email" required disabled><small data-register-error="email" hidden></small></label>
                        <label for="counter-register-phone">Số điện thoại <input id="counter-register-phone" type="tel" data-register-field="phone" maxlength="20" autocomplete="tel" disabled><small data-register-error="phone" hidden></small></label>
                        <label for="counter-register-password">Mật khẩu <input id="counter-register-password" type="password" data-register-field="password" minlength="8" autocomplete="new-password" required disabled><small data-register-error="password" hidden></small></label>
                        <label for="counter-register-password-confirmation">Xác nhận mật khẩu <input id="counter-register-password-confirmation" type="password" data-register-field="password_confirmation" minlength="8" autocomplete="new-password" required disabled><small data-register-error="password_confirmation" hidden></small></label>
                    </div>
                    <p class="counter-guest-registration__hint">Hãy để khách tự nhập mật khẩu. Thu ngân không cần biết mật khẩu của khách.</p>
                    <p class="counter-guest-registration__status" data-register-status role="status" aria-live="polite"></p>
                    <button type="button" class="counter-guest-registration__submit" data-register-customer>Tạo tài khoản và chọn thành viên</button>
                </div>
            </div>
            <div class="counter-member-panel" data-member-panel @if($initialCustomerType !== 'member') hidden @endif>
                <label for="counter-member-input">Tìm thành viên theo tên, email hoặc số điện thoại</label>
                <div class="counter-member-search">
                    <input id="counter-member-input" type="search" data-member-input
                        value="{{ $selectedCustomer?->name }}" placeholder="Nhập ít nhất 2 ký tự để tìm..."
                        autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="counter-member-results" aria-expanded="false">
                    <div id="counter-member-results" class="counter-member-results" data-member-results role="listbox" hidden></div>
                </div>
                <input type="hidden" name="user_id" value="{{ $selectedCustomer?->id }}" data-member-id>
                <p class="counter-member-status" data-member-status aria-live="polite">@if($selectedCustomer) Đã chọn: {{ $selectedCustomer->name }} · {{ $selectedCustomer->email }} @else Chọn một khách trong danh sách gợi ý. @endif</p>
                @error('user_id') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
                <div class="counter-member-promotions" data-member-promotions @if(!$selectedCustomer) hidden @endif>
                    <div class="counter-member-promotions__head">
                        <strong>Khuyến mãi khả dụng</strong>
                        <span>Mỗi giao dịch dùng một mã. Mã thay thế ưu đãi theo hạng.</span>
                    </div>
                    <p class="counter-sale__note" data-promo-loading hidden>Đang tải khuyến mãi...</p>
                    <div class="counter-promo-list" data-promo-list></div>
                    <p class="counter-promo-empty" data-promo-empty hidden>Không có khuyến mãi nào khả dụng.</p>
                    <p class="counter-sale__field-error" data-promo-load-error hidden>Không tải được ưu đãi thành viên. <button type="button" data-promo-retry>Thử lại</button></p>
                </div>
                @error('promo_code') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
            </div>
        </section>

        <section class="counter-sale__section" aria-labelledby="counter-food-title">
            <div class="counter-sale__section-head counter-sale__section-head--split">
                <div class="counter-sale__section-title">
                    <span class="counter-sale__step">{{ $initialSaleMode === 'food' ? '02' : '04' }}</span>
                    <div>
                        <h2 id="counter-food-title"><span data-counter-food-heading>Combo / bắp nước</span> <small data-counter-food-optional @if($initialSaleMode === 'food') hidden @endif>(tùy chọn)</small></h2>
                        <p data-counter-food-description>{{ $initialSaleMode === 'food' ? 'Chọn ít nhất một sản phẩm, tối đa '.config('booking_limits.quantity_per_food_item').' phần mỗi loại.' : 'Chọn tối đa '.config('booking_limits.quantity_per_food_item').' phần mỗi loại nếu khách muốn mua cùng vé. Để 0 nếu không mua.' }}</p>
                    </div>
                </div>
                <span class="counter-food-total">Tiền bắp nước: <strong data-counter-food-total>0đ</strong></span>
            </div>
            @if($products->isNotEmpty())
                <div class="counter-food-grid">
                    @foreach($products as $product)
                        @php $stockLimit = $foodStockLimits[$product->id] ?? 0; $saleStatus = $product->saleStatus($stockLimit); $canSell = $saleStatus === 'available'; @endphp
                        <div @class(['counter-food-card', 'counter-food-card--sold-out' => $saleStatus === 'out_of_stock', 'counter-food-card--paused' => $saleStatus === 'unavailable'])>
                            @if($product->imageUrl())
                                <img src="{{ $product->imageUrl() }}" alt="" loading="lazy">
                            @endif
                            <div class="counter-food-card__body">
                                <strong>{{ $product->name }}</strong>
                                <span data-food-unit-price>{{ $initialSaleMode === 'food' ? rtrim(rtrim(number_format($product->price, 2, ',', '.'), '0'), ',') : number_format($product->price, 0, ',', '.') }}đ / phần</span>
                                @if($saleStatus === 'out_of_stock')<span class="counter-food-card__stock-empty">Sản phẩm này đã hết hàng{{ $product->status === 'available' ? ' tại rạp đang trực' : '' }}.</span>
                                @elseif($saleStatus === 'unavailable')<span class="counter-food-card__paused">Sản phẩm này đã tạm ngưng bán.</span>
                                @else <span class="counter-food-card__available">Còn hàng</span> @endif
                                <label for="counter-food-{{ $product->id }}">Số lượng</label>
                                <div class="quantity-stepper" data-quantity-stepper>
                                    <button type="button" data-quantity-adjust="-1" aria-label="Giảm số lượng {{ $product->name }}">−</button>
                                    <input id="counter-food-{{ $product->id }}" type="number" inputmode="numeric" min="0" max="{{ $canSell ? $stockLimit : 0 }}" @disabled(!$canSell)
                                        name="items[{{ $product->id }}]" value="{{ $canSell ? min($stockLimit, (int) old('items.'.$product->id, 0)) : 0 }}"
                                        data-food-quantity data-price="{{ (int) round((float) $product->price) }}"
                                        data-price-cents="{{ \App\Support\MoneyAmount::toCents((string) $product->price) }}">
                                    <button type="button" data-quantity-adjust="1" aria-label="Tăng số lượng {{ $product->name }}">+</button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="counter-sale__empty">Hiện chưa có combo hoặc bắp nước đang bán.</div>
            @endif
            @error('items') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
        </section>

        <section class="counter-sale__section" aria-labelledby="counter-cash-title">
            <div class="counter-sale__section-head">
                <span class="counter-sale__step">{{ $initialSaleMode === 'food' ? '03' : '05' }}</span>
                <div><h2 id="counter-cash-title">Thanh toán tại quầy</h2><p data-counter-payment-description>Kiểm tra số tiền sau ưu đãi, rồi chọn tiền mặt hoặc chuyển khoản.</p></div>
            </div>
            <div class="counter-payment-breakdown" aria-label="Chi tiết tiền cần thu">
                <div class="counter-payment-breakdown__heading">
                    <strong>Tạm tính đơn hàng</strong>
                    <span data-counter-cart-description>{{ $initialSaleMode === 'food' ? 'Các sản phẩm đã chọn' : 'Vé và bắp nước đã chọn' }}</span>
                </div>
                <div class="counter-payment-breakdown__row" data-counter-ticket-total-line @if($initialSaleMode === 'food') hidden @endif><span>Tạm tính vé</span><strong data-counter-seat-subtotal>0đ</strong></div>
                <div class="counter-payment-breakdown__row"><span>Tạm tính bắp nước</span><strong data-counter-food-subtotal>0đ</strong></div>
                <div class="counter-payment-breakdown__row counter-payment-breakdown__subtotal"><span>Cộng tạm tính</span><strong data-counter-subtotal>0đ</strong></div>
                <div class="counter-payment-breakdown__row counter-payment-breakdown__discount" data-counter-discount-line hidden>
                    <span data-counter-discount-label>Ưu đãi</span><strong data-counter-discount>−0đ</strong>
                </div>
                <div class="counter-payment-breakdown__row counter-payment-breakdown__due"><span data-counter-due-label>{{ $initialSaleMode === 'food' ? 'Tổng cần thu' : 'Sau khi trừ ưu đãi' }}</span><strong data-counter-grand-total>0đ</strong></div>
            </div>
            <div class="counter-payment-choices" role="radiogroup" aria-label="Phương thức thanh toán">
                <label class="counter-payment-choice">
                    <input type="radio" name="payment_method" value="cash" @checked($initialPaymentMethod === 'cash') @disabled(!$cashMethod) data-counter-payment-method>
                    <span><strong>Tiền mặt</strong><small>{{ $cashMethod ? 'Nhập tiền khách đưa và tính tiền thối.' : 'Đang tạm dừng.' }}</small></span>
                </label>
                <div class="counter-transfer-choice">
                    <label class="counter-payment-choice">
                        <input type="radio" name="payment_method" value="bank_transfer" @checked($initialPaymentMethod === 'bank_transfer') @disabled(!$transferReady) data-counter-payment-method>
                        <span><strong>Chuyển khoản</strong><small data-counter-transfer-choice-status>{{ $transferReady ? 'Quét VietQR có sẵn số tiền cần trả.' : ($transferBankInvalid ? 'Mã ngân hàng chưa được VietQR hỗ trợ.' : 'Chưa cấu hình hoặc đang tạm dừng.') }}</small></span>
                    </label>
                    @if(auth()->user()->role === 'admin')
                        <button type="button" class="counter-transfer-settings-trigger" data-open-transfer-settings>{{ $transferReady ? 'Đổi thông tin chuyển khoản' : 'Cấu hình chuyển khoản để sử dụng' }}</button>
                    @endif
                </div>
            </div>
            @error('payment_method') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
            <p class="counter-payment-breakdown__free-note" data-counter-complimentary hidden>Ưu đãi đã thanh toán toàn bộ đơn. Không cần thu tiền hoặc quét mã chuyển khoản; giao dịch sẽ được ghi là đơn 0 đ.</p>
            <div class="counter-cash" data-counter-cash-panel @if($initialPaymentMethod === 'bank_transfer') hidden @endif>
                <label for="counter-cash-received">Tiền khách đưa (đ)</label>
                <input id="counter-cash-received" name="cash_received" type="number" min="0" max="999999999" step="1"
                    inputmode="numeric" @if($initialPaymentMethod === 'cash') required @else disabled @endif value="{{ old('cash_received') }}" data-counter-cash-received>
                <div class="counter-cash__result" aria-live="polite">
                    <span>Cần thu của khách <strong data-counter-cash-due>0đ</strong></span>
                    <span>Tiền thối <strong data-counter-cash-change>0đ</strong></span>
                    <span data-counter-cash-short-line hidden>Tiền còn thiếu <strong data-counter-cash-short>0đ</strong></span>
                </div>
                @error('cash_received') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
            </div>
            <div class="counter-transfer" data-counter-transfer-panel
                 @if(!$transferReady || $initialPaymentMethod !== 'bank_transfer') hidden @endif
                 @if($transferReady) data-qr-template="{{ \App\Support\BankTransferQr::imageUrl($transferMethod, 1, $saleToken) }}" @endif>
                    <div class="counter-transfer__qr-wrap">
                        <img data-counter-transfer-qr alt="VietQR chuyển khoản thanh toán tại quầy" width="230" height="260">
                        <p data-counter-transfer-empty>{{ $initialSaleMode === 'food' ? 'Chọn bắp nước để hiển thị QR với đúng số tiền cần thanh toán.' : 'Chọn ghế để hiển thị QR với đúng số tiền cần thanh toán.' }}</p>
                        <p data-counter-transfer-fractional hidden>Đơn có phần lẻ dưới 1 đ nên chưa thể tạo QR đúng số tiền. Hãy chọn tiền mặt.</p>
                        <p data-counter-transfer-error hidden>Không tải được QR. Hãy kiểm tra kết nối và thử lại.</p>
                    </div>
                    <div class="counter-transfer__details" aria-live="polite">
                        <strong>Số tiền chuyển khoản <span data-counter-transfer-due>0đ</span></strong>
                        <span>BIN ngân hàng: <b data-counter-bank-bin>{{ $transferMethod?->bank_bin }}</b></span>
                        <span>Số tài khoản: <b data-counter-bank-account>{{ $transferMethod?->bank_account }}</b></span>
                        <span>Chủ tài khoản: <b data-counter-bank-name>{{ $transferMethod?->bank_account_name }}</b></span>
                        <span>Nội dung: <b>{{ \App\Support\BankTransferQr::reference($saleToken) }}</b></span>
                        <small>Thu ngân kiểm tra tiền đã về đúng tài khoản trước khi tạo đơn. QR chỉ chứa thông tin chuyển khoản, không tự xác nhận giao dịch.</small>
                    </div>
                    <input type="hidden" name="transfer_amount" value="{{ old('transfer_amount') }}" data-counter-transfer-amount>
                    <input type="hidden" name="transfer_bank_bin" value="{{ $transferMethod?->bank_bin }}" data-counter-transfer-bank-bin>
                    <input type="hidden" name="transfer_bank_account" value="{{ $transferMethod?->bank_account }}" data-counter-transfer-bank-account>
                    <label class="counter-transfer__confirm"><input type="checkbox" name="transfer_confirmed" value="1" @checked(old('transfer_confirmed')) @if($initialPaymentMethod !== 'bank_transfer') disabled @else required @endif data-counter-transfer-confirmed> Tôi đã kiểm tra và xác nhận tiền chuyển khoản đã về tài khoản.</label>
                @error('transfer_amount') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
                @error('transfer_confirmed') <p class="counter-sale__field-error">{{ $message }}</p> @enderror
            </div>
        </section>

        <footer class="counter-sale__footer">
            <p class="counter-sale__footer-note" data-counter-footer-note>{{ $initialSaleMode === 'food' ? 'Giá, ưu đãi và tồn kho bắp nước được kiểm tra lại khi xác nhận. Thu ngân cần kiểm tra giao dịch chuyển khoản thực tế.' : 'Giá và ưu đãi được xác minh lại khi xác nhận. Thu ngân cần kiểm tra giao dịch chuyển khoản thực tế trước khi tạo vé.' }}</p>
            <div>
                <a href="{{ route($initialSaleMode === 'food' ? 'admin.food-orders.index' : 'admin.tickets.index') }}" class="counter-sale__cancel" data-counter-cancel data-ticket-url="{{ route('admin.tickets.index') }}" data-food-url="{{ route('admin.food-orders.index') }}">Hủy</a>
                <button type="submit" data-counter-submit @disabled(!$activeShift || (!$cashMethod && !$transferReady))>{{ $initialSaleMode === 'food' ? 'Xác nhận đã thu tiền và tạo đơn bắp nước' : 'Xác nhận đã thu tiền và tạo vé' }}</button>
            </div>
        </footer>
    </form>
    @if(auth()->user()->role === 'admin')
        <dialog class="counter-bank-settings" data-counter-bank-settings aria-labelledby="counter-bank-settings-title">
            <form method="dialog" class="counter-bank-settings__form" data-counter-bank-form data-update-url="{{ route('admin.payment-methods.counter-transfer.update') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="sale_token" value="{{ $saleToken }}">
                <div class="counter-bank-settings__head">
                    <div><p class="counter-bank-settings__eyebrow">CẤU HÌNH TẠI QUẦY</p><h2 id="counter-bank-settings-title">Thông tin nhận chuyển khoản</h2></div>
                    <button type="button" class="counter-bank-settings__close" data-close-transfer-settings aria-label="Đóng">×</button>
                </div>
                <p class="counter-bank-settings__intro">Thông tin này được lưu cho các lượt bán vé tiếp theo. QR hiện tại sẽ cập nhật sau khi lưu. Hãy đối chiếu số tài khoản và chủ tài khoản với ngân hàng; QR không tự xác minh các thông tin đã nhập.</p>
                @if($transferBankInvalid)<p class="counter-bank-settings__warning">BIN {{ $transferMethod->bank_bin }} không thuộc danh sách ngân hàng VietQR. Hãy chọn đúng ngân hàng nhận tiền để tạo QR.</p>@endif
                <div class="counter-bank-settings__fields">
                    <label>Mã BIN ngân hàng <select name="bank_bin" required><option value="">Chọn ngân hàng nhận tiền</option>@if($transferBankInvalid)<option value="{{ $transferMethod->bank_bin }}" selected disabled>BIN {{ $transferMethod->bank_bin }} không được hỗ trợ</option>@endif @foreach(\App\Support\VietQrBankDirectory::all() as $bin => $bankName)<option value="{{ $bin }}" @selected((string) $transferMethod?->bank_bin === (string) $bin)>{{ $bankName }} · {{ $bin }}</option>@endforeach</select><small>Chọn từ danh sách ngân hàng VietQR hỗ trợ.</small></label>
                    <label>Số tài khoản nhận tiền <input name="bank_account" type="text" pattern="[A-Za-z0-9]{6,19}" maxlength="19" required value="{{ $transferMethod?->bank_account }}" placeholder="Nhập số tài khoản"></label>
                    <label>Tên chủ tài khoản <input name="bank_account_name" type="text" maxlength="50" required value="{{ $transferMethod?->bank_account_name }}" placeholder="Nhập tên chủ tài khoản"></label>
                </div>
                <label class="counter-bank-settings__enabled"><input type="hidden" name="is_enabled" value="0"><input type="checkbox" name="is_enabled" value="1" @checked($transferMethod?->is_enabled)> Bật thanh toán chuyển khoản tại quầy</label>
                <p class="counter-bank-settings__status" data-counter-bank-status role="status" aria-live="polite"></p>
                <div class="counter-bank-settings__actions"><button type="button" data-close-transfer-settings>Đóng</button><button type="submit" data-counter-bank-save>Lưu thông tin</button></div>
            </form>
        </dialog>
    @endif
</div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/admin/counter-sale.js') }}?v={{ filemtime(public_path('assets/js/admin/counter-sale.js')) }}" defer></script>
    <script src="{{ asset('assets/js/admin/quantity-stepper.js') }}?v={{ filemtime(public_path('assets/js/admin/quantity-stepper.js')) }}" defer></script>
@endpush
