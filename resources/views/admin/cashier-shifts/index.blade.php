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
                <div><dt>Chuyển khoản đã thu</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->transferReceiptsCents()) }}</dd></div>
                <div><dt>Hoàn tiền mặt</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->cashRefundsCents()) }}</dd></div>
                <div><dt>Hoàn chuyển khoản</dt><dd>{{ \App\Support\MoneyAmount::formatVndCents($active->transferRefundsCents()) }}</dd></div>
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
    @elseif($blockedByPreviousCinemaShift)
        <section class="ad-panel shift-page__errors" role="alert">
            <h2>Chưa thể mở ca tại rạp hiện tại</h2>
            <p>Liên hệ quản trị viên để đóng ca cũ trước khi mở ca ở rạp hiện tại.</p>
        </section>
    @else
        <div class="shift-page__layout">
            <section class="ad-panel shift-page__open" aria-labelledby="shift-open-title">
                <div class="shift-page__title">
                    <span class="shift-page__icon">@include('admin.partials.icon', ['name' => 'wallet', 'size' => 23])</span>
                    <div><span class="ad-kicker">BẮT ĐẦU BÁN HÀNG</span><h2 id="shift-open-title">Mở ca thu ngân</h2></div>
                </div>
                <p class="shift-page__note">@if(auth()->user()->role === 'staff')Chọn khung ca hôm nay của rạp và nhập số tiền có sẵn trong két.@else Nhập số tiền có sẵn trong két trước khi thu giao dịch đầu tiên.@endif</p>
                @if(auth()->user()->role === 'staff' && $availableAssignments->isEmpty())
                    <div class="shift-page__empty"><strong>Hôm nay chưa có khung ca có thể mở</strong><p>Liên hệ quản lý rạp để tạo khung giờ, hoặc bạn đã mở tất cả khung ca hôm nay.</p></div>
                @else
                <form class="shift-page__form" method="POST" action="{{ route('admin.cashier-shifts.open') }}">
                    @csrf
                    @if(auth()->user()->role === 'staff')
                        <div class="shift-page__field"><label for="shift-assignment">Khung ca làm việc hôm nay</label>
                            <select id="shift-assignment" name="assignment_id" required><option value="">Chọn khung ca</option>@foreach($availableAssignments as $assignment)<option value="{{ $assignment->id }}" @selected(old('assignment_id') == $assignment->id)>{{ substr($assignment->start_time, 0, 5) }}–{{ substr($assignment->end_time, 0, 5) }} · {{ $assignment->cinema?->name ?? auth()->user()->cinema?->name }}</option>@endforeach</select></div>
                    @elseif(auth()->user()->role === 'admin')
                        <div class="shift-page__field"><label for="shift-cinema">Rạp bán hàng</label>
                            <select id="shift-cinema" name="cinema_id" required><option value="">Chọn rạp</option>@foreach($cinemas as $cinema)<option value="{{ $cinema->id }}" @selected(old('cinema_id') == $cinema->id)>{{ $cinema->name }}</option>@endforeach</select></div>
                    @else
                        <p class="shift-page__assigned">Rạp bán hàng <strong>{{ auth()->user()->cinema?->name }}</strong></p>
                    @endif
                    <div class="shift-page__field"><label for="shift-opening-cash">Tiền đầu ca (đ)</label>
                        <input id="shift-opening-cash" name="opening_cash" type="text" inputmode="numeric" placeholder="0" maxlength="9" required value="{{ old('opening_cash') }}" @if($errors->has('opening_cash')) aria-invalid="true" @endif></div>
                    <button class="ad-button primary" type="submit">@include('admin.partials.icon', ['name' => 'plus', 'size' => 17]) Mở ca thu ngân</button>
                </form>
                @endif
            </section>
            <aside class="ad-panel shift-page__guide" aria-label="Quy trình ca thu ngân">
                <span class="ad-kicker">QUY TRÌNH TRONG CA</span>
                <h2>Thu tiền rõ ràng, bàn giao dễ dàng</h2>
                <ol>
                    <li><span>01</span><div><strong>Mở ca</strong><p>Ghi tiền có sẵn trong két tại rạp bán hàng.</p></div></li>
                    <li><span>02</span><div><strong>Bán hàng</strong><p>Thu tiền vé hoặc bắp nước trong ca đang mở.</p></div></li>
                    <li><span>03</span><div><strong>Đối soát</strong><p>Đếm tiền thực tế, ghi rõ chênh lệch rồi đóng ca.</p></div></li>
                </ol>
            </aside>
        </div>
    @endif

    @if($canManageSchedule)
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
                        <td>@if($canManageSchedule && $shift->closed_at)<a class="ad-button" href="{{ route('admin.cashier-shifts.show', $shift) }}">Xem hoạt động</a>@else — @endif</td>
                    </tr>@endforeach</tbody>
                </table>
            </div>
            {{ $history->links() }}
        @endif
    </section>
</div>
@endsection
