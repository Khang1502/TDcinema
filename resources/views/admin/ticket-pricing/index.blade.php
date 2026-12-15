@extends('admin.layouts.app')
@section('title', 'Bảng giá vé')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/ticket-pricing.css') }}?v={{ filemtime(public_path('assets/css/admin/ticket-pricing.css')) }}">@endpush
@section('content')
<div class="ad-page pricing-page">
    <header class="ad-heading">
        <div>
            <span class="ad-kicker">TD CINEMA · GIÁ VÉ</span>
            <h1>Bảng giá vé</h1>
            <p>Quản lý quy tắc giá theo rạp, phòng, suất chiếu và thời gian. Giá được tính lại khi khách thanh toán.</p>
        </div>
        <a class="ad-button primary" href="{{ route('admin.ticket-pricing.create') }}">@include('admin.partials.icon', ['name' => 'plus', 'size' => 17]) Thêm quy tắc</a>
    </header>

    @if(session('success'))<div class="pricing-message pricing-message--success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())
        <div class="pricing-message pricing-message--error" role="alert"><strong>Vui lòng kiểm tra lại thông tin.</strong>@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif

    <div class="ad-stats pricing-stats">
        <div class="ad-stat"><span>Tổng quy tắc</span><strong>{{ number_format($counts['total']) }}</strong><small>Trong phạm vi bạn quản lý</small></div>
        <div class="ad-stat success"><span>Đang áp dụng</span><strong>{{ number_format($counts['active']) }}</strong><small>Có thể tác động đến giá vé mới</small></div>
        <div class="ad-stat warning"><span>Tạm dừng</span><strong>{{ number_format($counts['paused']) }}</strong><small>Không tham gia tính giá</small></div>
    </div>

    <section class="ad-panel pricing-list" aria-labelledby="pricing-list-title">
        <div class="pricing-section-head"><div><span class="ad-kicker">QUY TẮC HIỆN CÓ</span><h2 id="pricing-list-title">Danh sách bảng giá</h2><p>Ưu tiên cao được xét trước. Quy tắc cộng dồn có thể tiếp tục điều chỉnh giá.</p></div></div>
        <form class="pricing-filters" method="GET" action="{{ route('admin.ticket-pricing.index') }}">
            <label><span>Tên quy tắc</span><input type="search" name="q" value="{{ $filters['q'] }}" maxlength="120" placeholder="Tìm theo tên..."></label>
            <label><span>Trạng thái</span><select name="status"><option value="">Tất cả</option><option value="active" @selected($filters['status'] === 'active')>Đang áp dụng</option><option value="paused" @selected($filters['status'] === 'paused')>Tạm dừng</option></select></label>
            @unless($cinemaId)<label><span>Rạp</span><select name="cinema_id"><option value="">Tất cả rạp</option>@foreach($cinemas as $cinema)<option value="{{ $cinema->id }}" @selected($filters['cinema_id'] === $cinema->id)>{{ $cinema->name }}</option>@endforeach</select></label>@endunless
            <button class="ad-button" type="submit">@include('admin.partials.icon', ['name' => 'search', 'size' => 16]) Tìm kiếm</button>
            @if($filters['q'] !== '' || $filters['status'] !== '' || (!$cinemaId && $filters['cinema_id']))<a class="pricing-reset" href="{{ route('admin.ticket-pricing.index') }}">Xóa bộ lọc</a>@endif
        </form>

        <div class="pricing-rule-list">
            @forelse($rules as $rule)
                @php
                    $condition = $rule->conditions ?? [];
                    $scope = [];
                    if (isset($condition['cinema_id'])) $scope[] = 'Rạp: '.($cinemas->firstWhere('id', (int) $condition['cinema_id'])?->name ?? '#'.$condition['cinema_id']);
                    if (isset($condition['room_id'])) $scope[] = 'Phòng: '.($rooms->firstWhere('id', (int) $condition['room_id'])?->name ?? '#'.$condition['room_id']);
                    if (isset($condition['showtime_id'])) $scope[] = 'Suất #'.$condition['showtime_id'];
                    if (isset($condition['format'])) $scope[] = $condition['format'];
                    if (isset($condition['seat_type'])) $scope[] = 'Ghế: '.(['normal' => 'Thường', 'vip' => 'VIP', 'sweetbox' => 'Sweetbox'][$condition['seat_type']] ?? $condition['seat_type']);
                    if (isset($condition['audience'])) $scope[] = 'Thành viên';
                    if (isset($condition['weekend'])) $scope[] = $condition['weekend'] ? 'Cuối tuần' : 'Ngày thường';
                    if (isset($condition['vietnam_holiday'])) $scope[] = $condition['vietnam_holiday'] ? 'Lễ Việt Nam' : 'Không phải ngày lễ';
                    if (!empty($condition['weekdays'])) $scope[] = 'Ngày: '.implode(', ', array_map(fn ($day) => [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'][$day] ?? $day, $condition['weekdays']));
                    if (!empty($condition['holiday_dates'])) $scope[] = 'Ngày lễ: '.implode(', ', $condition['holiday_dates']);
                    if (isset($condition['time_from']) || isset($condition['time_to'])) $scope[] = 'Giờ: '.($condition['time_from'] ?? '00:00').'–'.($condition['time_to'] ?? '24:00');
                    if (isset($condition['min_advance_days']) || isset($condition['max_advance_days'])) $scope[] = 'Đặt trước: '.($condition['min_advance_days'] ?? '0').'–'.($condition['max_advance_days'] ?? '∞').' ngày';
                @endphp
                <article class="pricing-rule">
                    <div class="pricing-rule__main">
                        <div class="pricing-rule__title"><h3>{{ $rule->name }}</h3><span class="ad-badge {{ $rule->active ? 'success' : 'warning' }}">{{ $rule->active ? 'Đang áp dụng' : 'Tạm dừng' }}</span></div>
                        <div class="pricing-chips">@forelse($scope as $item)<span>{{ $item }}</span>@empty<span>Mọi suất chiếu và mọi khách</span>@endforelse</div>
                        <p class="pricing-rule__dates">Hiệu lực: {{ $rule->starts_at?->format('d/m/Y H:i') ?? 'Không giới hạn' }} → {{ $rule->ends_at?->format('d/m/Y H:i') ?? 'Không giới hạn' }}</p>
                    </div>
                    <div class="pricing-rule__value"><span>{{ ['fixed_price' => 'Giá cố định', 'surcharge' => 'Phụ thu', 'discount' => 'Giảm giá'][$rule->effect] ?? $rule->effect }}</span><strong>{{ $rule->effect === 'discount' ? '−' : ($rule->effect === 'surcharge' ? '+' : '') }}{{ number_format((float) $rule->amount, 0, ',', '.') }} đ</strong><small>Ưu tiên {{ $rule->priority }} · {{ $rule->stackable ? 'Cộng dồn' : 'Không cộng dồn' }}</small></div>
                    <div class="pricing-rule__actions"><a class="ad-button" href="{{ route('admin.ticket-pricing.edit', $rule) }}">Chỉnh sửa</a><form method="POST" action="{{ route('admin.ticket-pricing.toggle', $rule) }}">@csrf @method('PATCH')<input type="hidden" name="active" value="{{ $rule->active ? 0 : 1 }}"><button class="ad-button {{ $rule->active ? '' : 'success' }}" type="submit">{{ $rule->active ? 'Tạm dừng' : 'Bật áp dụng' }}</button></form></div>
                </article>
            @empty
                <div class="ad-empty"><h3>{{ $counts['total'] ? 'Không tìm thấy quy tắc phù hợp' : 'Chưa có quy tắc giá' }}</h3><p>{{ $counts['total'] ? 'Thử thay đổi bộ lọc để xem quy tắc khác.' : 'Hệ thống đang sử dụng giá cơ bản của suất chiếu và phụ thu ghế.' }}</p>@if($counts['total'])<a class="ad-button" href="{{ route('admin.ticket-pricing.index') }}">Xem tất cả</a>@else<a class="ad-button primary" href="{{ route('admin.ticket-pricing.create') }}">Thêm quy tắc đầu tiên</a>@endif</div>
            @endforelse
        </div>
        @if($rules->hasPages())<div class="pricing-pagination">{{ $rules->links() }}</div>@endif
    </section>

</div>
@endsection
