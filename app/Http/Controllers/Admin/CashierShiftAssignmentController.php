<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashierShiftAssignment;
use App\Models\Cinema;
use App\Models\User;
use App\Support\AssignedCinema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashierShiftAssignmentController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $assignedCinemaId = $this->authorizeRoster($request->user(), 'cashier-shifts.open');
        $data = $request->validate([
            'cinema_id' => ['required', 'integer', 'exists:cinemas,id'],
            'shift_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
        ]);
        $cinemaId = (int) $data['cinema_id'];
        abort_if($assignedCinemaId !== null && $assignedCinemaId !== $cinemaId, 403);
        abort_unless(Cinema::whereKey($cinemaId)->where('status', 'active')->exists(), 422);
        $this->assertFutureEnd($data);

        DB::transaction(function () use ($request, $data, $cinemaId) {
            Cinema::whereKey($cinemaId)->lockForUpdate()->firstOrFail();
            $this->assertNoOverlap($cinemaId, $data['shift_date'], $data['start_time'], $data['end_time']);

            CashierShiftAssignment::create([
                'cinema_id' => $cinemaId,
                'assigned_by' => $request->user()->id,
                'shift_date' => $data['shift_date'],
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
            ]);
        });

        return $this->backToSchedule($data['shift_date'], $cinemaId)
            ->with('success', 'Đã mở khung ca cho rạp. Nhân viên có thể tham gia vào ngày làm việc.');
    }

    public function update(Request $request, CashierShiftAssignment $assignment): RedirectResponse
    {
        $this->authorizeAssignment($request->user(), $assignment);
        $data = $request->validate([
            'shift_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
        ]);
        $this->assertFutureEnd($data);

        DB::transaction(function () use ($assignment, $data) {
            Cinema::whereKey($assignment->cinema_id)->lockForUpdate()->firstOrFail();
            $assignment = CashierShiftAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->assertUnused($assignment);
            $this->assertNoOverlap((int) $assignment->cinema_id, $data['shift_date'], $data['start_time'], $data['end_time'], $assignment->id);
            $assignment->update($data);
        });

        return $this->backToSchedule($data['shift_date'], (int) $assignment->cinema_id)
            ->with('success', 'Đã cập nhật lịch phân ca.');
    }

    public function destroy(Request $request, CashierShiftAssignment $assignment): RedirectResponse
    {
        $this->authorizeAssignment($request->user(), $assignment);
        $date = $assignment->shift_date->toDateString();
        $cinemaId = (int) $assignment->cinema_id;

        DB::transaction(function () use ($assignment) {
            $assignment = CashierShiftAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->assertUnused($assignment);
            $assignment->delete();
        });

        return $this->backToSchedule($date, $cinemaId)
            ->with('success', 'Đã xóa ca chưa sử dụng.');
    }

    private function authorizeRoster(User $actor, string $permission = 'cashier-shifts.manage'): ?int
    {
        abort_unless(in_array($actor->role, ['admin', 'manager'], true)
            && $actor->hasAdminPermission($permission), 403);

        return AssignedCinema::id($actor);
    }

    private function authorizeAssignment(User $actor, CashierShiftAssignment $assignment): void
    {
        $assignedCinemaId = $this->authorizeRoster($actor);
        abort_if($assignedCinemaId !== null && (int) $assignment->cinema_id !== $assignedCinemaId, 403);
        abort_if($assignment->staff_id !== null, 404);
    }

    private function assertNoOverlap(int $cinemaId, string $date, string $start, string $end, ?int $exceptId = null): void
    {
        if ($start >= $end) {
            throw ValidationException::withMessages(['end_time' => 'Giờ kết thúc phải sau giờ bắt đầu trong cùng ngày.']);
        }

        $start .= ':00';
        $end .= ':00';
        $overlap = CashierShiftAssignment::where('cinema_id', $cinemaId)
            ->whereNull('staff_id')
            ->whereDate('shift_date', $date)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_time' => 'Rạp đã có khung ca trùng giờ trong ngày này.']);
        }
    }

    private function assertFutureEnd(array $data): void
    {
        if (\Carbon\Carbon::parse($data['shift_date'].' '.$data['end_time'])->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['end_time' => 'Khung ca phải kết thúc sau thời điểm hiện tại.']);
        }
    }

    private function assertUnused(CashierShiftAssignment $assignment): void
    {
        if ($assignment->cashierShifts()->exists()) {
            throw ValidationException::withMessages(['assignment' => 'Đã có nhân viên mở ca trong khung giờ này, không thể sửa hoặc xóa.']);
        }
    }

    private function backToSchedule(string $date, int $cinemaId): RedirectResponse
    {
        return redirect()->route('admin.cashier-shifts.index', ['date' => $date, 'cinema_id' => $cinemaId]);
    }
}
