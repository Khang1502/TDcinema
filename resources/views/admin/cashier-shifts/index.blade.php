@extends('admin.layouts.app')
@section('title', 'Ca thu ngân')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/cashier-shifts.css') }}?v={{ filemtime(public_path('assets/css/admin/cashier-shifts.css')) }}">@endpush
@section('content')
<div class="ad-page shift-page">
    <header class="ad-heading">
        <div>
            <span class="ad-kicker">TD CINEMA · GIAO DỊCH TẠI QUẦY</span>
            <h1>Ca thu ngân</h1>
            <p>Quản lý ca bán hàng, kiểm tiền đầu ca và đối soát trước khi bàn giao.</p>
        </div>
        <div class="ad-actions">
            <a class="ad-button" href="{{ route('admin.tickets.create') }}">@include('admin.partials.icon', ['name' => 'ticket-check', 'size' => 17]) Bán vé</a>
            <a class="ad-button" href="{{ route('admin.food-orders.create') }}">@include('admin.partials.icon', ['name' => 'popcorn', 'size' => 17]) Bán bắp nước</a>
        </div>
    </header>
    @if($errors->any())<div class="ad-panel shift-page__errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @unless($settlementEvidenceReady)
        <div class="ad-panel shift-page__errors" role="status">
            <strong>Chứng từ hoàn tiền chưa được cập nhật</strong>
            <p>Khoản hoàn thiếu chứng từ không được tính vào tiền dự kiến. Ca có khoản hoàn như vậy cần được đối soát sau khi cập nhật dữ liệu.</p>
        </div>
    @endunless
    @if($unverifiedRefundCount > 0)
        <div class="ad-panel shift-page__errors" role="alert">
            <strong>{{ $unverifiedRefundCount }} khoản hoàn thiếu chứng từ trong ca</strong>
            <p>Cần đối soát và bổ sung chứng từ trước khi đóng ca. Những khoản này chưa được trừ khỏi tiền dự kiến.</p>
        </div>
    @endif

    @if($active)
        <section class="ad-panel shift-page__current" aria-labelledby="shift-current-title">
            <div class="shift-page__head">
                <div class="shift-page__title">
                    <span class="shift-page__icon">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 23])</span>
                    <div><span class="ad-kicker">{{ $active->cinema?->name }}</span><h2 id="shift-current-title">Ca #{{ $active->id }} của bạn</h2></div>
                </div>
                <span class="ad-badge success">Đang bán hàng</span>
            </div>
            <dl class="shift-page__figures">
                <div><dt>Tiền đầu ca</dt><dd>{{ number_format($active->opening_cash, 0, ',', '.') }} đ</dd></div>
                <div><dt>Tiền mặt đã thu</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->cashReceiptsCents()) }}</dd></div>
                <div><dt>Thu qua ngân hàng</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->transferReceiptsCents()) }}</dd></div>
                <div><dt>Hoàn tiền mặt</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->cashRefundsCents()) }}</dd></div>
                <div><dt>Hoàn qua ngân hàng</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->transferRefundsCents()) }}</dd></div>
                <div class="shift-page__expected"><dt>Tiền dự kiến trong két</dt><dd>{{ number_format($expected, 0, ',', '.') }} đ</dd></div>
            </dl>
            <p class="shift-page__note">@if($active->assignment)Khung ca {{ substr($active->assignment->start_time, 0, 5) }}–{{ substr($active->assignment->end_time, 0, 5) }} · @endif Mở lúc {{ $active->opened_at?->format('H:i · d/m/Y') }}. Doanh thu tính theo số tiền phải trả, không cộng tiền thối.</p>
            <form class="shift-page__form" method="POST" action="{{ route('admin.cashier-shifts.close', $active) }}">
                @csrf
                <h3>Đóng và đối soát ca</h3>
                <div class="shift-page__field"><label for="shift-closing-cash">Tiền đếm thực tế trong két (đ)</label>
                    <input id="shift-closing-cash" name="closing_cash" type="number" inputmode="numeric" min="0" max="999999999" step="1" required value="{{ old('closing_cash') }}"></div>
                <div class="shift-page__field"><label for="shift-explanation">Giải trình nếu có chênh lệch</label>
                    <textarea id="shift-explanation" name="explanation" maxlength="500" rows="2" placeholder="Ví dụ: thiếu 5.000 đ khi kiểm kê">{{ old('explanation') }}</textarea></div>
                <button class="ad-button primary" type="submit" data-confirm="Đóng ca và lưu số tiền thực đếm?">@include('admin.partials.icon', ['name' => 'square-check', 'size' => 17]) Đóng ca và đối soát</button>
            </form>
        </section>
    @endif
    @if($blockedByPreviousCinemaShift)
        <section class="ad-panel shift-page__errors" role="alert">
            <h2>Chưa thể mở ca tại rạp hiện tại</h2>
            <p>Liên hệ quản trị viên để đóng ca cũ trước khi mở ca ở rạp hiện tại.</p>
        </section>
    @elseif(auth()->user()->role === 'staff' && ! $active)
        <section class="ad-panel shift-page__open" aria-labelledby="shift-join-title">
            <div class="shift-page__title"><span class="shift-page__icon">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 23])</span>
                <div><span class="ad-kicker">CA ĐÃ MỞ TẠI {{ auth()->user()->cinema?->name }}</span><h2 id="shift-join-title">Tham gia ca làm việc</h2></div></div>
            @if($joinAssignments->isEmpty())
                <div class="shift-page__empty"><strong>Chưa có ca để tham gia hôm nay</strong><p>Liên hệ quản lý rạp để mở khung ca, hoặc bạn đã tham gia tất cả khung ca hôm nay.</p></div>
            @else
                <form class="shift-page__form" method="POST" action="{{ route('admin.cashier-shifts.join') }}">
                    @csrf
                    <div class="shift-page__field"><label for="shift-assignment">Khung giờ làm việc</label>
                        <select id="shift-assignment" name="assignment_id" required><option value="">Chọn ca đã mở</option>@foreach($joinAssignments as $assignment)<option value="{{ $assignment->id }}" @selected(old('assignment_id') == $assignment->id)>{{ substr($assignment->start_time, 0, 5) }}–{{ substr($assignment->end_time, 0, 5) }}</option>@endforeach</select></div>
                    <div class="shift-page__field"><label for="shift-opening-cash">Tiền đầu ca (đ)</label>
                        <input id="shift-opening-cash" name="opening_cash" type="text" inputmode="numeric" placeholder="0" maxlength="9" required value="{{ old('opening_cash') }}" @if($errors->has('opening_cash')) aria-invalid="true" @endif></div>
                    <button class="ad-button primary" type="submit">Tham gia ca</button>
                </form>
            @endif
        </section>
    @endif

    @if(auth()->user()->role === 'staff')
        <section class="ad-panel shift-page__payouts" id="cash-payouts" aria-labelledby="shift-payouts-title">
            <div class="shift-page__head"><div><span class="ad-kicker">YÊU CẦU ĐÃ ĐƯỢC DUYỆT</span><h2 id="shift-payouts-title">Hoàn tiền mặt cần chi</h2></div><span class="ad-badge">{{ $approvedCashRefunds->total() }} khoản</span></div>
            @if($approvedCashRefunds->isEmpty())
                <p class="shift-page__note">Hiện không có khoản hoàn tiền mặt nào đang chờ chi tại rạp này.</p>
            @else
                @unless($active)<p class="shift-page__note">Tham gia ca làm việc của rạp trước khi chi tiền và xác nhận phiếu chi.</p>@endunless
                <div class="shift-page__payout-list">
                    @foreach($approvedCashRefunds as $payout)
                        <article><div><strong>{{ $payout->ticket_id ? 'Vé #'.$payout->ticket_id : 'Đơn bắp nước #'.$payout->food_order_id }}</strong><small>{{ $payout->ticket?->showtime?->movie?->title ?? 'Hoàn bắp nước' }} · {{ $payout->reason }}</small></div><b>{{ number_format((float) $payout->amount, 0, ',', '.') }} đ</b><a class="ad-button" href="{{ $payout->ticket_id ? route('admin.tickets.show', $payout->ticket_id) : route('admin.food-orders.show', $payout->food_order_id) }}">{{ $active ? 'Mở để chi' : 'Xem yêu cầu' }}</a></article>
                    @endforeach
                </div>
                {{ $approvedCashRefunds->links() }}
            @endif
        </section>
    @endif

    @if($canManageSchedule)
        <section class="ad-panel shift-page__live" aria-labelledby="shift-live-title">
            <div class="shift-page__head"><div><span class="ad-kicker">TRUY CẬP NHANH</span><h2 id="shift-live-title">Ca đang hoạt động</h2></div><span class="ad-badge">{{ $liveShifts->count() }} ca</span></div>
            @if($liveShifts->isEmpty())
                <p class="shift-page__note">Hiện chưa có ca thu ngân nào đang mở trong phạm vi của bạn.</p>
            @else
                <div class="shift-page__payout-list">
                    @foreach($liveShifts as $liveShift)
                        <article><div><strong>Ca #{{ $liveShift->id }} · {{ $liveShift->cashier?->name ?? 'Nhân viên cũ' }}</strong>
                            <small>{{ $liveShift->cinema?->name }} · Mở {{ $liveShift->opened_at?->format('H:i d/m/Y') }}@if($liveShift->assignment) · Khung {{ substr($liveShift->assignment->start_time, 0, 5) }}–{{ substr($liveShift->assignment->end_time, 0, 5) }}@endif</small></div>
                            <a class="ad-button" href="{{ route('admin.cashier-shifts.show', $liveShift) }}">Vào ca</a></article>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    @if($canManageSchedule || $canOpenShift)
        @include('admin.cashier-shifts._schedule')
    @endif

    <section class="ad-panel shift-page__history" aria-labelledby="shift-history-title">
        <div class="shift-page__head"><div><span class="ad-kicker">THEO DÕI & ĐỐI SOÁT</span><h2 id="shift-history-title">Lịch sử ca thu ngân</h2></div><span class="ad-badge">{{ number_format($history->total()) }} ca</span></div>
        <form class="shift-page__history-filters" method="GET" action="{{ route('admin.cashier-shifts.index') }}" aria-label="Lọc lịch sử ca thu ngân">
            @if($canManageSchedule)
                <input type="hidden" name="date" value="{{ $scheduleDate }}">
                @if(auth()->user()->role === 'admin' && $scheduleCinema)<input type="hidden" name="cinema_id" value="{{ $scheduleCinema->id }}">@endif
            @endif
            @if(auth()->user()->role === 'admin')
                <div class="shift-page__field"><label for="history-cinema">Rạp</label><select id="history-cinema" name="history_cinema_id"><option value="">Tất cả rạp</option>@foreach($historyCinemas as $cinema)<option value="{{ $cinema->id }}" @selected($historyCinemaId === $cinema->id)>{{ $cinema->name }}</option>@endforeach</select></div>
            @endif
            @if(auth()->user()->role !== 'staff')
                <div class="shift-page__field"><label for="history-cashier">Thu ngân</label><select id="history-cashier" name="history_cashier_id"><option value="">Tất cả thu ngân</option>@foreach($historyCashiers as $cashier)<option value="{{ $cashier->id }}" @selected($historyCashierId === $cashier->id)>{{ $cashier->name }}</option>@endforeach</select></div>
            @endif
            <div class="shift-page__field"><label for="history-status">Trạng thái</label><select id="history-status" name="history_status"><option value="">Tất cả ca</option><option value="open" @selected($historyStatus === 'open')>Đang mở</option><option value="closed" @selected($historyStatus === 'closed')>Đã đóng</option></select></div>
            <div class="shift-page__field"><label for="history-from">Từ ngày mở</label><input id="history-from" name="history_from" type="date" value="{{ $historyFrom }}"></div>
            <div class="shift-page__field"><label for="history-to">Đến ngày mở</label><input id="history-to" name="history_to" type="date" value="{{ $historyTo }}"></div>
            <div class="shift-page__history-actions"><button class="ad-button primary" type="submit">Lọc lịch sử</button><a class="ad-button" href="{{ route('admin.cashier-shifts.index', ['date' => $scheduleDate, 'cinema_id' => $scheduleCinema?->id]) }}">Xóa lọc</a></div>
        </form>
        @if($history->isEmpty())
            <div class="shift-page__empty">@include('admin.partials.icon', ['name' => 'archive', 'size' => 24])<strong>Không tìm thấy ca thu ngân</strong><p>Thử thay đổi bộ lọc hoặc chọn Xóa lọc để xem toàn bộ lịch sử.</p></div>
        @else
            <div class="shift-page__table-wrap" tabindex="0" role="region" aria-label="Lịch sử ca thu ngân">
                <table><thead><tr><th>Ca / thu ngân</th><th>Rạp</th><th>Khung giờ</th><th>Mở / đóng</th><th>Đầu ca</th><th>Dự kiến</th><th>Thực đếm</th><th>Chênh lệch</th><th>Chi tiết</th></tr></thead>
                    <tbody>@foreach($history as $shift)<tr>
                        <td><strong>#{{ $shift->id }} · {{ $shift->cashier?->name ?? 'Nhân viên cũ' }}</strong></td>
                        <td>{{ $shift->cinema?->name }}</td>
                        <td>{{ $shift->assignment ? substr($shift->assignment->start_time, 0, 5).'–'.substr($shift->assignment->end_time, 0, 5) : 'Ca cũ / tự mở' }}</td>
                        <td>{{ $shift->opened_at?->format('H:i d/m/Y') }}<br>{{ $shift->closed_at?->format('H:i d/m/Y') ?? 'Đang mở' }}</td>
                        <td>{{ number_format($shift->opening_cash, 0, ',', '.') }} đ</td>
                        <td>{{ $shift->closed_at ? number_format($shift->expected_cash, 0, ',', '.').' đ' : '—' }}</td>
                        <td>{{ $shift->closed_at ? number_format($shift->closing_cash, 0, ',', '.').' đ' : '—' }}</td>
                        <td>{{ $shift->closed_at ? number_format($shift->variance, 0, ',', '.').' đ' : '—' }}@if($shift->explanation)<small>{{ $shift->explanation }}</small>@endif</td>
                        <td>@if($canManageSchedule)<a class="ad-button" href="{{ route('admin.cashier-shifts.show', $shift) }}">{{ $shift->closed_at ? 'Xem hoạt động' : 'Vào ca' }}</a>@else — @endif</td>
                    </tr>@endforeach</tbody>
                </table>
            </div>
            {{ $history->links() }}
        @endif
    </section>
</div>
@endsection
