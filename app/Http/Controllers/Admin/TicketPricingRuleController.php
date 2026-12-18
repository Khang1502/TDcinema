<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Cinema, Room, Showtime, TicketPriceRule};
use App\Support\AssignedCinema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TicketPricingRuleController extends Controller
{
    public function index(Request $request): View
    {
        $cinemaId = AssignedCinema::id($request->user());
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'paused'])],
            'cinema_id' => ['nullable', 'integer', 'exists:cinemas,id'],
        ]);
        $filters['q'] = trim($filters['q'] ?? '');
        $filters['status'] = $filters['status'] ?? '';
        $filters['cinema_id'] = $cinemaId ?? (int) ($filters['cinema_id'] ?? 0);
        $base = TicketPriceRule::query()
            ->when($cinemaId, fn ($query) => $query->whereJsonContains('conditions->cinema_id', $cinemaId));
        $counts = ['total' => (clone $base)->count(), 'active' => (clone $base)->where('active', true)->count()];
        $counts['paused'] = $counts['total'] - $counts['active'];
        $rules = $base
            ->when($filters['q'] !== '', fn ($query) => $query->where('name', 'like', '%'.$filters['q'].'%'))
            ->when($filters['status'] !== '', fn ($query) => $query->where('active', $filters['status'] === 'active'))
            ->when(! $cinemaId && $filters['cinema_id'], fn ($query) => $query->whereJsonContains('conditions->cinema_id', $filters['cinema_id']))
            ->orderByDesc('priority')->orderBy('id')->paginate(15)->withQueryString();

        return view('admin.ticket-pricing.index', [
            'rules' => $rules, 'cinemaId' => $cinemaId, 'filters' => $filters, 'counts' => $counts,
            'cinemas' => Cinema::query()->when($cinemaId, fn ($q) => $q->whereKey($cinemaId))->orderBy('name')->get(),
            'rooms' => Room::query()->when($cinemaId, fn ($q) => $q->where('cinema_id', $cinemaId))->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $this->assertScope($request, $data['conditions']);
        TicketPriceRule::create($data);

        return redirect()->route('admin.ticket-pricing.index')->with('success', 'Đã tạo quy tắc giá vé.');
    }

    public function create(Request $request): View
    {
        $cinemaId = AssignedCinema::id($request->user());

        return view('admin.ticket-pricing.create', [
            'cinemaId' => $cinemaId,
            'cinemas' => Cinema::query()->when($cinemaId, fn ($q) => $q->whereKey($cinemaId))->orderBy('name')->get(),
            'rooms' => Room::query()->when($cinemaId, fn ($q) => $q->where('cinema_id', $cinemaId))->orderBy('name')->get(),
        ]);
    }

    public function edit(Request $request, TicketPriceRule $ticketPriceRule): View
    {
        $this->assertScope($request, $ticketPriceRule->conditions ?? []);
        $cinemaId = AssignedCinema::id($request->user());

        return view('admin.ticket-pricing.edit', [
            'rule' => $ticketPriceRule, 'cinemaId' => $cinemaId,
            'cinemas' => Cinema::query()->when($cinemaId, fn ($q) => $q->whereKey($cinemaId))->orderBy('name')->get(),
            'rooms' => Room::query()->when($cinemaId, fn ($q) => $q->where('cinema_id', $cinemaId))->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, TicketPriceRule $ticketPriceRule): RedirectResponse
    {
        $this->assertScope($request, $ticketPriceRule->conditions ?? []);
        $data = $this->validated($request);
        $this->assertScope($request, $data['conditions']);
        $ticketPriceRule->update($data);

        return redirect()->route('admin.ticket-pricing.index')->with('success', 'Đã cập nhật quy tắc giá vé.');
    }

    public function toggle(Request $request, TicketPriceRule $ticketPriceRule): RedirectResponse
    {
        $this->assertScope($request, $ticketPriceRule->conditions ?? []);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        if ($data['active'] && isset($ticketPriceRule->conditions['audience'])
            && $ticketPriceRule->conditions['audience'] !== 'member') {
            throw ValidationException::withMessages(['active' => 'Nhóm khách này chưa có luồng xác minh tại quầy và website.']);
        }
        $ticketPriceRule->update(['active' => (bool) $data['active']]);

        return redirect()->route('admin.ticket-pricing.index')->with('success', 'Đã cập nhật trạng thái quy tắc.');
    }

    private function assertScope(Request $request, array $conditions): void
    {
        $assigned = AssignedCinema::id($request->user());
        abort_if($assigned !== null && (int) ($conditions['cinema_id'] ?? 0) !== $assigned, 403,
            'Chỉ được quản lý bảng giá của rạp được phân công.');
    }

    private function validated(Request $request): array
    {
        $submittedConditions = $request->input('conditions', []);
        if (is_array($submittedConditions) && isset($submittedConditions['holiday_dates']) && is_array($submittedConditions['holiday_dates'])) {
            $submittedConditions['holiday_dates'] = array_values(array_filter(
                $submittedConditions['holiday_dates'], fn ($date) => is_string($date) && trim($date) !== ''
            ));
            if ($submittedConditions['holiday_dates'] === []) {
                unset($submittedConditions['holiday_dates']);
            }
            $request->merge(['conditions' => $submittedConditions]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', new \App\Rules\StartsWithLetterOrNumber()],
            'effect' => ['required', Rule::in(['fixed_price', 'surcharge', 'discount'])],
            'amount' => ['required', 'numeric', 'between:0,99999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'priority' => ['nullable', 'integer', 'between:-10000,10000'],
            'stackable' => ['nullable', 'boolean'], 'active' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'conditions' => ['nullable', 'array:cinema_id,room_id,format,seat_type,showtime_id,weekdays,weekend,vietnam_holiday,holiday_dates,time_from,time_to,audience,min_advance_days,max_advance_days'],
            'conditions.cinema_id' => ['nullable', 'integer', 'exists:cinemas,id'],
            'conditions.room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'conditions.format' => ['nullable', Rule::in(['2D', '3D', 'IMAX', 'VIP'])],
            'conditions.seat_type' => ['nullable', Rule::in(['normal', 'vip', 'sweetbox'])],
            'conditions.showtime_id' => ['nullable', 'integer', 'exists:showtimes,id'],
            'conditions.weekdays' => ['nullable', 'array', 'max:7'],
            'conditions.weekdays.*' => ['integer', 'between:1,7'],
            'conditions.weekend' => ['nullable', 'boolean'],
            'conditions.vietnam_holiday' => ['nullable', 'boolean'],
            'conditions.holiday_dates' => ['nullable', 'array', 'max:30'],
            'conditions.holiday_dates.*' => ['date_format:Y-m-d'],
            'conditions.time_from' => ['nullable', 'date_format:H:i'],
            'conditions.time_to' => ['nullable', 'date_format:H:i'],
            'conditions.audience' => ['nullable', Rule::in(['member'])],
            'conditions.min_advance_days' => ['nullable', 'integer', 'between:0,365'],
            'conditions.max_advance_days' => ['nullable', 'integer', 'between:0,365'],
        ]);
        $conditions = array_filter($data['conditions'] ?? [], fn ($value) => $value !== null && $value !== '');
        if (isset($conditions['room_id']) && isset($conditions['cinema_id'])
            && ! Room::whereKey($conditions['room_id'])->where('cinema_id', $conditions['cinema_id'])->exists()) {
            throw ValidationException::withMessages(['conditions.room_id' => 'Phòng không thuộc rạp đã chọn.']);
        }
        if (isset($conditions['room_id'], $conditions['format'])
            && ! Room::whereKey($conditions['room_id'])->where('type', $conditions['format'])->exists()) {
            throw ValidationException::withMessages(['conditions.format' => 'Định dạng không khớp với phòng đã chọn.']);
        }
        if (isset($conditions['showtime_id'])) {
            $showtime = Showtime::with('room')->findOrFail($conditions['showtime_id']);
            if (isset($conditions['room_id']) && (int) $conditions['room_id'] !== $showtime->room_id) {
                throw ValidationException::withMessages(['conditions.showtime_id' => 'Suất chiếu không thuộc phòng đã chọn.']);
            }
            if (isset($conditions['cinema_id']) && (int) $conditions['cinema_id'] !== $showtime->room?->cinema_id) {
                throw ValidationException::withMessages(['conditions.showtime_id' => 'Suất chiếu không thuộc rạp đã chọn.']);
            }
            if (isset($conditions['format']) && $conditions['format'] !== $showtime->room?->type) {
                throw ValidationException::withMessages(['conditions.format' => 'Định dạng không khớp với suất chiếu đã chọn.']);
            }
        }
        if (isset($conditions['time_from'], $conditions['time_to']) && $conditions['time_to'] <= $conditions['time_from']) {
            throw ValidationException::withMessages(['conditions.time_to' => 'Giờ kết thúc phải sau giờ bắt đầu.']);
        }
        if (isset($conditions['min_advance_days'], $conditions['max_advance_days'])
            && (int) $conditions['max_advance_days'] < (int) $conditions['min_advance_days']) {
            throw ValidationException::withMessages(['conditions.max_advance_days' => 'Số ngày tối đa phải lớn hơn hoặc bằng số ngày tối thiểu.']);
        }
        $data['conditions'] = $conditions;
        $data['priority'] = (int) ($data['priority'] ?? 0);
        $data['stackable'] = (bool) ($data['stackable'] ?? false);
        $data['active'] = (bool) ($data['active'] ?? false);

        return $data;
    }
}
