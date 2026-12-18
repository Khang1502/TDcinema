@php
    $rule = $rule ?? null;
    $conditions = old('conditions', $rule?->conditions ?? []);
    $input = 'w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2.5 text-slate-100 focus:border-sky-400 focus:outline-none';
@endphp
<div class="grid gap-4 md:grid-cols-2">
    <label class="space-y-1 text-sm text-slate-300">Tên quy tắc
        <input class="{{ $input }}" name="name" value="{{ old('name', $rule?->name) }}" maxlength="120" required>
    </label>
    <label class="space-y-1 text-sm text-slate-300">Hiệu lực
        <select class="{{ $input }}" name="active"><option value="0" @selected(!old('active', $rule?->active ?? false))>Tạm dừng</option><option value="1" @selected(old('active', $rule?->active ?? false))>Đang áp dụng</option></select>
    </label>
    <label class="space-y-1 text-sm text-slate-300">Cách tính
        <select class="{{ $input }}" name="effect" required>
            @foreach(['fixed_price'=>'Thay giá cơ bản','surcharge'=>'Cộng phụ thu','discount'=>'Trừ tiền'] as $value=>$label)
                <option value="{{ $value }}" @selected(old('effect', $rule?->effect) === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="space-y-1 text-sm text-slate-300">Giá / mức điều chỉnh (đ)
        <input class="{{ $input }}" type="number" min="0" max="99999999.99" step="0.01" name="amount" value="{{ old('amount', $rule?->amount ?? '0.00') }}" required>
    </label>
    <label class="space-y-1 text-sm text-slate-300">Ưu tiên (số lớn áp dụng trước)
        <input class="{{ $input }}" type="number" min="-10000" max="10000" name="priority" value="{{ old('priority', $rule?->priority ?? 0) }}">
    </label>
    <label class="flex items-end gap-3 rounded-xl border border-slate-700 bg-slate-900 p-3 text-sm text-slate-200">
        <input type="hidden" name="stackable" value="0"><input type="checkbox" name="stackable" value="1" @checked(old('stackable', $rule?->stackable ?? false))> Cho phép cộng với quy tắc ưu tiên cao hơn
    </label>
    <label class="space-y-1 text-sm text-slate-300">Bắt đầu hiệu lực
        <input class="{{ $input }}" type="datetime-local" name="starts_at" value="{{ old('starts_at', $rule?->starts_at?->format('Y-m-d\TH:i')) }}">
    </label>
    <label class="space-y-1 text-sm text-slate-300">Kết thúc hiệu lực
        <input class="{{ $input }}" type="datetime-local" name="ends_at" value="{{ old('ends_at', $rule?->ends_at?->format('Y-m-d\TH:i')) }}">
    </label>
</div>
<fieldset class="mt-6 space-y-4 rounded-2xl border border-slate-700 bg-slate-900/70 p-4">
    <legend class="px-2 font-semibold text-white">Phạm vi và điều kiện (để trống = mọi trường hợp)</legend>
    <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
        <label class="space-y-1 text-sm text-slate-300">Rạp
            <select class="{{ $input }}" name="conditions[cinema_id]">
                @if(!$cinemaId)<option value="">Mọi rạp</option>@endif
                @foreach($cinemas as $cinema)<option value="{{ $cinema->id }}" @selected((string)($conditions['cinema_id'] ?? $cinemaId) === (string)$cinema->id)>{{ $cinema->name }}</option>@endforeach
            </select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Phòng
            <select class="{{ $input }}" name="conditions[room_id]">
                <option value="">Mọi phòng</option>
                @foreach($rooms as $room)<option value="{{ $room->id }}" @selected((string)($conditions['room_id'] ?? '') === (string)$room->id)>{{ $room->name }} · {{ $room->cinema?->name }}</option>@endforeach
            </select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Định dạng
            <select class="{{ $input }}" name="conditions[format]">
                <option value="">Mọi định dạng</option>
                @foreach(['2D','3D','IMAX','VIP'] as $format)<option value="{{ $format }}" @selected(($conditions['format'] ?? '') === $format)>{{ $format }}</option>@endforeach
            </select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Loại ghế
            <select class="{{ $input }}" name="conditions[seat_type]">
                <option value="">Mọi loại</option>
                @foreach(['normal'=>'Thường','vip'=>'VIP','sweetbox'=>'Sweetbox'] as $value=>$label)<option value="{{ $value }}" @selected(($conditions['seat_type'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Nhóm khách đã xác minh
            <select class="{{ $input }}" name="conditions[audience]">
                <option value="">Mọi khách</option>
                <option value="member" @selected(($conditions['audience'] ?? '') === 'member')>Thành viên</option>
            </select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">ID suất chiếu đặc biệt
            <input class="{{ $input }}" type="number" min="1" name="conditions[showtime_id]" value="{{ $conditions['showtime_id'] ?? '' }}" placeholder="Mọi suất">
        </label>
        <label class="space-y-1 text-sm text-slate-300">Giờ chiếu từ
            <input class="{{ $input }}" type="time" name="conditions[time_from]" value="{{ $conditions['time_from'] ?? '' }}">
        </label>
        <label class="space-y-1 text-sm text-slate-300">Trước giờ chiếu
            <input class="{{ $input }}" type="time" name="conditions[time_to]" value="{{ $conditions['time_to'] ?? '' }}">
        </label>
        <label class="space-y-1 text-sm text-slate-300">Ngày cuối tuần
            <select class="{{ $input }}" name="conditions[weekend]"><option value="">Không giới hạn</option><option value="1" @selected((string)($conditions['weekend'] ?? '') === '1')>Có</option><option value="0" @selected(array_key_exists('weekend', $conditions) && (string)$conditions['weekend'] === '0')>Không</option></select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Ngày lễ Việt Nam
            <select class="{{ $input }}" name="conditions[vietnam_holiday]"><option value="">Không giới hạn</option><option value="1" @selected((string)($conditions['vietnam_holiday'] ?? '') === '1')>Có</option><option value="0" @selected(array_key_exists('vietnam_holiday', $conditions) && (string)$conditions['vietnam_holiday'] === '0')>Không</option></select>
        </label>
        <label class="space-y-1 text-sm text-slate-300">Ngày lễ cụ thể
            <input class="{{ $input }}" type="date" name="conditions[holiday_dates][0]" value="{{ $conditions['holiday_dates'][0] ?? '' }}">
        </label>
        <label class="space-y-1 text-sm text-slate-300">Mở bán trước tối thiểu (ngày)
            <input class="{{ $input }}" type="number" min="0" max="365" name="conditions[min_advance_days]" value="{{ $conditions['min_advance_days'] ?? '' }}" placeholder="Không giới hạn">
        </label>
        <label class="space-y-1 text-sm text-slate-300">Mở bán trước tối đa (ngày)
            <input class="{{ $input }}" type="number" min="0" max="365" name="conditions[max_advance_days]" value="{{ $conditions['max_advance_days'] ?? '' }}" placeholder="Không giới hạn">
        </label>
    </div>
    <div class="text-sm text-slate-300">Ngày trong tuần:</div>
    <div class="flex flex-wrap gap-3 text-sm text-slate-200">
        @foreach([1=>'T2',2=>'T3',3=>'T4',4=>'T5',5=>'T6',6=>'T7',7=>'CN'] as $day=>$label)
            <label class="flex items-center gap-1"><input type="checkbox" name="conditions[weekdays][]" value="{{ $day }}" @checked(in_array($day, $conditions['weekdays'] ?? [], false))> {{ $label }}</label>
        @endforeach
    </div>
    <p class="text-xs text-slate-400">Ngày/giờ xét theo suất chiếu. Giá ghế và khuyến mãi được tính tiếp sau quy tắc giá. Nhóm trẻ em, học sinh/sinh viên và U22 sẽ mở khi có bước xác minh điều kiện.</p>
</fieldset>
<div class="mt-5 flex flex-wrap gap-3"><button class="rounded-xl bg-sky-500 px-5 py-2.5 font-semibold text-slate-950 hover:bg-sky-400" type="submit">Lưu quy tắc</button><a class="rounded-xl border border-slate-700 px-5 py-2.5 text-slate-200 hover:bg-slate-800" href="{{ route('admin.ticket-pricing.index') }}">Quay lại</a></div>
