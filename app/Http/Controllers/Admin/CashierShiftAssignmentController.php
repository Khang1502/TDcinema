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
        $assignedCinemaId = $this->authorizeRoster($request->user());
        $data = $request->validate([
            'cinema_id' => ['required', 'integer', 'exists:cinemas,id'],
            'staff_id' => ['required', 'integer', 'exists:users,id'],
            'shift_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
        ]);
        $cinemaId = (int) $data['cinema_id'];
        abort_if($assignedCinemaId !== null && $assignedCinemaId !== $cinemaId, 403);
        abort_unless(Cinema::whereKey($cinemaId)->where('status', 'active')->exists(), 422);

        DB::transaction(function () use ($request, $data, $cinemaId) {
            $this->assertAssignableStaff((int) $data['staff_id'], $cinemaId);
            $this->assertNoOverlap((int) $data['staff_id'], $data['shift_date'], $data['start_time'], $data['end_time']);

            CashierShiftAssignment::create([
                'cinema_id' => $cinemaId,
                'staff_id' => $data['staff_id'],
                'assigned_by' => $request->user()->id,
                'shift_date' => $data['shift_date'],
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
            ]);
        });

        return $this->backToSchedule($data['shift_date'], $cinemaId)
            ->with('success', 'Đã phân ca cho nhân viên.');
    }

    public function update(Request $request, CashierShiftAssignment $assignment): RedirectResponse
    {
        $this->authorizeAssignment($request->user(), $assignment);
        $data = $request->validate([
            'staff_id' => ['required', 'integer', 'exists:users,id'],
            'shift_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
        ]);

        DB::transaction(function () use ($assignment, $data) {
            $assignment = CashierShiftAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->assertUnused($assignment);
            $this->assertAssignableStaff((int) $data['staff_id'], (int) $assignment->cinema_id);
            $this->assertNoOverlap((int) $data['staff_id'], $data['shift_date'], $data['start_time'], $data['end_time'], $assignment->id);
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

    private function authorizeRoster(User $actor): ?int
    {
        abort_unless(in_array($actor->role, ['admin', 'manager'], true)
            && $actor->hasAdminPermission('cashier-shifts.manage'), 403);

        return AssignedCinema::id($actor);
    }

    private function authorizeAssignment(User $actor, CashierShiftAssignment $assignment): void
    {
        $assignedCinemaId = $this->authorizeRoster($actor);
        abort_if($assignedCinemaId !== null && (int) $assignment->cinema_id !== $assignedCinemaId, 403);
    }

    private function assertAssignableStaff(int $staffId, int $cinemaId): void
    {
        $staff = User::whereKey($staffId)->lockForUpdate()->first();
        if (! $staff || $staff->role !== 'staff' || (int) $staff->cinema_id !== $cinemaId
            || $staff->status !== 'active' || ! $staff->is_active) {
            throw ValidationException::withMessages(['staff_id' => 'Chọn nhân viên đang hoạt động tại rạp này.']);
        }
    }

    private function assertNoOverlap(int $staffId, string $date, string $start, string $end, ?int $exceptId = null): void
    {
        if ($start >= $end) {
            throw ValidationException::withMessages(['end_time' => 'Giờ kết thúc phải sau giờ bắt đầu trong cùng ngày.']);
        }

        $start .= ':00';
        $end .= ':00';
        $overlap = CashierShiftAssignment::where('staff_id', $staffId)
            ->whereDate('shift_date', $date)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_time' => 'Nhân viên đã có ca trùng giờ trong ngày này.']);
        }
    }

    private function assertUnused(CashierShiftAssignment $assignment): void
    {
        if ($assignment->cashierShift()->exists()) {
            throw ValidationException::withMessages(['assignment' => 'Ca đã được mở, không thể sửa hoặc xóa lịch phân công.']);
        }
    }

    private function backToSchedule(string $date, int $cinemaId): RedirectResponse
    {
        return redirect()->route('admin.cashier-shifts.index', ['date' => $date, 'cinema_id' => $cinemaId]);
    }
}
