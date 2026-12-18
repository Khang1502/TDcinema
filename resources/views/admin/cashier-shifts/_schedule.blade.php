<section class="ad-panel shift-page__schedule" aria-labelledby="shift-schedule-title">
    <div class="shift-page__head">
        <div><span class="ad-kicker">KHUNG CA THEO RẠP & NGÀY</span><h2 id="shift-schedule-title">Khung giờ làm việc</h2></div>
        <span class="ad-badge">{{ $scheduleAssignments->count() }} khung ca</span>
    </div>
    <form class="shift-page__filters" method="GET" action="{{ route('admin.cashier-shifts.index') }}">
        @if(auth()->user()->role === 'admin')
            <div class="shift-page__field"><label for="schedule-cinema">Rạp đang xem</label>
                <select id="schedule-cinema" name="cinema_id" required>@foreach($cinemas as $cinema)<option value="{{ $cinema->id }}" @selected($scheduleCinema?->id === $cinema->id)>{{ $cinema->name }}</option>@endforeach</select></div>
        @else
            <p class="shift-page__assigned">Rạp đang xem <strong>{{ $scheduleCinema?->name }}</strong></p>
        @endif
        <div class="shift-page__field"><label for="schedule-date">Ngày làm việc</label><input id="schedule-date" name="date" type="date" value="{{ $scheduleDate }}" required></div>
        <button class="ad-button" type="submit">Xem lịch</button>
    </form>

    @if($scheduleCinema)
        <div class="shift-page__schedule-grid">
            <div class="shift-page__schedule-form">
                <h3>{{ $editAssignment ? 'Chỉnh sửa khung ca' : 'Tạo khung ca' }}</h3>
                <form class="shift-page__form" method="POST" action="{{ $editAssignment ? route('admin.cashier-shifts.assignments.update', $editAssignment) : route('admin.cashier-shifts.assignments.store') }}">
                    @csrf
                    @if($editAssignment)@method('PUT')@else<input type="hidden" name="cinema_id" value="{{ $scheduleCinema->id }}">@endif
                    <p class="shift-page__note">Nhân viên của rạp sẽ chọn khung giờ này khi mở ca làm việc.</p>
                    <div class="shift-page__field"><label for="schedule-work-date">Ngày làm việc</label><input id="schedule-work-date" name="shift_date" type="date" min="{{ now()->toDateString() }}" value="{{ old('shift_date', $editAssignment?->shift_date?->toDateString() ?? $scheduleDate) }}" required></div>
                    <div class="shift-page__time-row">
                        <div class="shift-page__field"><label for="schedule-start">Bắt đầu</label><input id="schedule-start" name="start_time" type="time" value="{{ old('start_time', $editAssignment ? substr($editAssignment->start_time, 0, 5) : '') }}" required></div>
                        <div class="shift-page__field"><label for="schedule-end">Kết thúc</label><input id="schedule-end" name="end_time" type="time" value="{{ old('end_time', $editAssignment ? substr($editAssignment->end_time, 0, 5) : '') }}" required></div>
                    </div>
                    <div class="shift-page__form-actions"><button class="ad-button primary" type="submit">{{ $editAssignment ? 'Lưu chỉnh sửa' : 'Tạo khung ca' }}</button>@if($editAssignment)<a class="ad-button" href="{{ route('admin.cashier-shifts.index', ['date' => $scheduleDate, 'cinema_id' => $scheduleCinema->id]) }}">Hủy sửa</a>@endif</div>
                </form>
            </div>
            <div class="shift-page__schedule-list">
                <h3>{{ $scheduleCinema->name }} · {{ \Carbon\Carbon::parse($scheduleDate)->format('d/m/Y') }}</h3>
                @forelse($scheduleAssignments as $assignment)
                    <article class="shift-page__assignment">
                        <div><strong>{{ substr($assignment->start_time, 0, 5) }}–{{ substr($assignment->end_time, 0, 5) }}</strong><span>{{ $assignment->cashier_shifts_count }} nhân viên đã vào ca</span><small>{{ $assignment->cashier_shifts_count ? 'Khung giờ đã sử dụng' : 'Chưa có nhân viên vào ca' }}</small></div>
                        @unless($assignment->cashier_shifts_count)
                            <div class="shift-page__assignment-actions"><a class="ad-button" href="{{ route('admin.cashier-shifts.index', ['date' => $scheduleDate, 'cinema_id' => $scheduleCinema->id, 'edit' => $assignment->id]) }}">Chỉnh sửa</a>
                                <form method="POST" action="{{ route('admin.cashier-shifts.assignments.destroy', $assignment) }}">@csrf @method('DELETE')<button class="ad-button" type="submit" data-confirm="Xóa lịch phân ca này?">Xóa</button></form></div>
                        @endunless
                    </article>
                @empty
                    <div class="shift-page__empty"><strong>Chưa có khung ca cho ngày này</strong><p>Chọn giờ bắt đầu và kết thúc để tạo khung ca đầu tiên.</p></div>
                @endforelse
            </div>
        </div>
    @endif
</section>
