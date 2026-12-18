<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\CashierShiftAssignment;
use App\Models\Cinema;
use App\Models\User;
use App\Support\AssignedCinema;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CashierShiftController extends Controller
{
    private function authorizeSales(User $user): ?int
    {
        abort_unless($user->hasAdminPermission('tickets.manage') || $user->hasAdminPermission('food-sales.manage'), 403);
        return AssignedCinema::id($user);
    }

    public function index(Request $request)
    {
        $settlementEvidenceReady = Schema::hasColumns('refund_requests', ['settled_at', 'settled_by', 'settlement_reference']);
        $cinemaId = $this->authorizeSales($request->user());
        $openShift = CashierShift::where('cashier_id', $request->user()->id)
            ->where('active_claim', 1)->with(['cinema', 'assignment'])->first();
        $blockedByPreviousCinemaShift = $cinemaId !== null && $openShift !== null
            && (int) $openShift->cinema_id !== $cinemaId;
        $active = $blockedByPreviousCinemaShift ? null : $openShift;
        $unverifiedRefundCount = $active?->unverifiedRefundCount() ?? 0;
        $history = CashierShift::with(['cashier', 'cinema', 'closer', 'assignment'])
            ->when($cinemaId, fn ($query) => $query->where('cinema_id', $cinemaId))
            ->when($request->user()->role === 'staff', fn ($query) => $query->where('cashier_id', $request->user()->id))
            ->orderByDesc('opened_at')->paginate(15);

        $canManageSchedule = in_array($request->user()->role, ['admin', 'manager'], true)
            && $request->user()->hasAdminPermission('cashier-shifts.manage');
        $scheduleDate = $request->query('date', now()->toDateString());
        if (! is_string($scheduleDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduleDate)
            || ! checkdate((int) substr($scheduleDate, 5, 2), (int) substr($scheduleDate, 8, 2), (int) substr($scheduleDate, 0, 4))) {
            $scheduleDate = now()->toDateString();
        }
        $cinemas = $cinemaId ? collect() : Cinema::where('status', 'active')->orderBy('name')->get();
        $scheduleCinemaId = $cinemaId ?? (int) ($request->query('cinema_id') ?: $cinemas->first()?->id);
        $scheduleCinema = $cinemaId ? Cinema::find($cinemaId) : $cinemas->firstWhere('id', $scheduleCinemaId);
        if (! $scheduleCinema && $cinemaId === null) {
            $scheduleCinema = $cinemas->first();
            $scheduleCinemaId = (int) $scheduleCinema?->id;
        }
        $scheduleAssignments = $canManageSchedule && $scheduleCinemaId
            ? CashierShiftAssignment::with(['staff', 'cashierShift'])
                ->where('cinema_id', $scheduleCinemaId)->whereDate('shift_date', $scheduleDate)
                ->orderBy('start_time')->get()
            : collect();
        $staffOptions = $canManageSchedule && $scheduleCinemaId
            ? User::where('role', 'staff')->where('cinema_id', $scheduleCinemaId)
                ->where('status', 'active')->where('is_active', true)->orderBy('name')->get()
            : collect();
        $editAssignment = $canManageSchedule ? $scheduleAssignments->firstWhere('id', (int) $request->query('edit')) : null;
        if ($editAssignment?->cashierShift) $editAssignment = null;
        $todayAssignments = $request->user()->role === 'staff'
            ? CashierShiftAssignment::with(['cashierShift', 'cinema'])
                ->where('staff_id', $request->user()->id)->where('cinema_id', $cinemaId)
                ->whereDate('shift_date', now()->toDateString())->orderBy('start_time')->get()
            : collect();
        $availableAssignments = $todayAssignments->filter(fn ($assignment) => $assignment->cashierShift === null)->values();

        return view('admin.cashier-shifts.index', [
            'active' => $active, 'expected' => $active?->expectedCash(), 'history' => $history,
            'settlementEvidenceReady' => $settlementEvidenceReady,
            'unverifiedRefundCount' => $unverifiedRefundCount,
            'blockedByPreviousCinemaShift' => $blockedByPreviousCinemaShift,
            'cinemas' => $cinemas,
            'canManageSchedule' => $canManageSchedule,
            'scheduleDate' => $scheduleDate,
            'scheduleCinema' => $scheduleCinema,
            'scheduleAssignments' => $scheduleAssignments,
            'staffOptions' => $staffOptions,
            'editAssignment' => $editAssignment,
            'todayAssignments' => $todayAssignments,
            'availableAssignments' => $availableAssignments,
        ]);
    }

    public function open(Request $request)
    {
        $assignedId = $this->authorizeSales($request->user());
        if (CashierShift::where('cashier_id', $request->user()->id)->where('active_claim', 1)->exists()) {
            throw ValidationException::withMessages(['shift' => 'Bạn đang có một ca chưa đóng.']);
        }
        $openingCash = $request->input('opening_cash');
        if (is_string($openingCash) && preg_match('/^0[0-9]+$/', $openingCash)) {
            throw ValidationException::withMessages([
                'opening_cash' => 'Nhập giá tiền đầu ca thất bại: giá trị không được bắt đầu bằng số 0.',
            ]);
        }
        $data = $request->validate([
            'opening_cash' => ['required', 'integer', 'min:0', 'max:999999999'],
            'cinema_id' => [$assignedId ? 'nullable' : 'required', 'integer', 'exists:cinemas,id'],
            'assignment_id' => [$request->user()->role === 'staff' ? 'required' : 'nullable', 'integer', 'exists:cashier_shift_assignments,id'],
        ]);
        $cinemaId = $assignedId ?? (int) $data['cinema_id'];
        abort_unless(Cinema::whereKey($cinemaId)->where('status', 'active')->exists(), 422);

        DB::transaction(function () use ($request, $cinemaId, $data) {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (CashierShift::where('cashier_id', $request->user()->id)->where('active_claim', 1)->exists()) {
                throw ValidationException::withMessages(['shift' => 'Bạn đang có một ca chưa đóng.']);
            }
            $assignment = null;
            if ($request->user()->role === 'staff') {
                $assignment = CashierShiftAssignment::whereKey($data['assignment_id'])->lockForUpdate()->firstOrFail();
                if ((int) $assignment->staff_id !== $request->user()->id
                    || (int) $assignment->cinema_id !== $cinemaId
                    || $assignment->shift_date->toDateString() !== now()->toDateString()
                    || $assignment->cashierShift()->exists()) {
                    throw ValidationException::withMessages(['assignment_id' => 'Chỉ được mở ca hôm nay đã phân cho bạn và chưa sử dụng.']);
                }
            }
            CashierShift::create(['cashier_id' => $request->user()->id, 'cinema_id' => $cinemaId,
                'shift_assignment_id' => $assignment?->id,
                'opening_cash' => $data['opening_cash'], 'opened_at' => now()]);
        });
        return redirect()->route('admin.cashier-shifts.index')->with('success', 'Đã mở ca thu ngân.');
    }

    public function close(Request $request, CashierShift $shift)
    {
        $cinemaId = $this->authorizeSales($request->user());
        abort_if($cinemaId && (int) $shift->cinema_id !== $cinemaId, 403);
        abort_unless((int) $shift->cashier_id === $request->user()->id
            || in_array($request->user()->role, ['admin', 'manager'], true), 403);
        $data = $request->validate([
            'closing_cash' => ['required', 'integer', 'min:0', 'max:999999999'],
            'explanation' => ['nullable', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $shift, $data) {
            $shift = CashierShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if ($shift->closed_at) throw ValidationException::withMessages(['shift' => 'Ca này đã đóng.']);
            if ($shift->unverifiedRefundCount() > 0) {
                throw ValidationException::withMessages(['shift' => 'Chưa thể đối soát ca có khoản hoàn tiền khi thiếu chứng từ hoàn tiền.']);
            }
            $expectedCents = $shift->expectedCashCents();
            $varianceCents = MoneyAmount::toCents((string) $data['closing_cash']) - $expectedCents;
            if ($varianceCents !== 0 && ! trim($data['explanation'] ?? '')) {
                throw ValidationException::withMessages(['explanation' => 'Cần ghi lý do khi tiền đếm thực tế chênh lệch.']);
            }
            $shift->update(['expected_cash' => MoneyAmount::fromCents($expectedCents),
                'closing_cash' => $data['closing_cash'],
                'variance' => MoneyAmount::fromCents($varianceCents),
                'explanation' => trim($data['explanation'] ?? '') ?: null,
                'closed_by' => $request->user()->id, 'closed_at' => now()]);
        });
        return redirect()->route('admin.cashier-shifts.index')->with('success', 'Đã đóng và đối soát ca thu ngân.');
    }
}
