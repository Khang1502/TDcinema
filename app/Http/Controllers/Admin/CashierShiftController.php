<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\CashierShiftAssignment;
use App\Models\Cinema;
use App\Models\RefundRequest;
use App\Models\User;
use App\Support\AssignedCinema;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CashierShiftController extends Controller
{
    private function authorizeSales(User $user): ?int
    {
        abort_unless($user->hasAdminPermission('tickets.manage') || $user->hasAdminPermission('food-sales.manage')
            || $user->hasAdminPermission('cashier-shifts.open') || $user->hasAdminPermission('cashier-shifts.manage'), 403);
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
        $historyCinemaId = $cinemaId ?? (filter_var($request->query('history_cinema_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null);
        $historyCashierId = $request->user()->role === 'staff' ? $request->user()->id
            : (filter_var($request->query('history_cashier_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null);
        $historyStatus = in_array($request->query('history_status'), ['open', 'closed'], true)
            ? $request->query('history_status') : '';
        $validDate = static fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
        $historyFrom = $validDate($request->query('history_from')) ? $request->query('history_from') : '';
        $historyTo = $validDate($request->query('history_to')) ? $request->query('history_to') : '';
        $history = CashierShift::with(['cashier', 'cinema', 'closer', 'assignment'])
            ->when($historyCinemaId, fn ($query) => $query->where('cinema_id', $historyCinemaId))
            ->when($historyCashierId, fn ($query) => $query->where('cashier_id', $historyCashierId))
            ->when($historyStatus === 'open', fn ($query) => $query->whereNull('closed_at'))
            ->when($historyStatus === 'closed', fn ($query) => $query->whereNotNull('closed_at'))
            ->when($historyFrom, fn ($query) => $query->whereDate('opened_at', '>=', $historyFrom))
            ->when($historyTo, fn ($query) => $query->whereDate('opened_at', '<=', $historyTo))
            ->orderByDesc('opened_at')->paginate(15)->withQueryString();
        $historyCashiers = $request->user()->role === 'staff' ? collect() : User::withTrashed()
            ->whereIn('id', CashierShift::select('cashier_id')->distinct()
                ->when($historyCinemaId, fn ($query) => $query->where('cinema_id', $historyCinemaId)))
            ->orderBy('name')->get();

        $canManageSchedule = in_array($request->user()->role, ['admin', 'manager'], true)
            && $request->user()->hasAdminPermission('cashier-shifts.manage');
        $canOpenShift = in_array($request->user()->role, ['admin', 'manager'], true)
            && $request->user()->hasAdminPermission('cashier-shifts.open');
        $liveShifts = $canManageSchedule
            ? CashierShift::with(['cashier', 'cinema', 'assignment'])
                ->whereNull('closed_at')
                ->when($cinemaId, fn ($query) => $query->where('cinema_id', $cinemaId))
                ->orderByDesc('opened_at')->get()
            : collect();
        $scheduleDate = $request->query('date', now()->toDateString());
        if (! is_string($scheduleDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduleDate)
            || ! checkdate((int) substr($scheduleDate, 5, 2), (int) substr($scheduleDate, 8, 2), (int) substr($scheduleDate, 0, 4))) {
            $scheduleDate = now()->toDateString();
        }
        $cinemas = $cinemaId ? collect() : Cinema::where('status', 'active')->orderBy('name')->get();
        $historyCinemas = $cinemaId ? collect() : Cinema::orderBy('name')->get();
        $scheduleCinemaId = $cinemaId ?? (int) ($request->query('cinema_id') ?: $cinemas->first()?->id);
        $scheduleCinema = $cinemaId ? Cinema::find($cinemaId) : $cinemas->firstWhere('id', $scheduleCinemaId);
        if (! $scheduleCinema && $cinemaId === null) {
            $scheduleCinema = $cinemas->first();
            $scheduleCinemaId = (int) $scheduleCinema?->id;
        }
        $scheduleAssignments = ($canManageSchedule || $canOpenShift) && $scheduleCinemaId
            ? CashierShiftAssignment::withCount('cashierShifts')->whereNull('staff_id')
                ->where('cinema_id', $scheduleCinemaId)->whereDate('shift_date', $scheduleDate)
                ->orderBy('start_time')->get()
            : collect();
        $editAssignment = $canManageSchedule ? $scheduleAssignments->firstWhere('id', (int) $request->query('edit')) : null;
        if ($editAssignment?->cashier_shifts_count) $editAssignment = null;
        $joinAssignments = $request->user()->role === 'staff' && $cinemaId
            ? CashierShiftAssignment::whereNull('staff_id')->where('cinema_id', $cinemaId)
                ->whereDate('shift_date', now()->toDateString())
                ->whereDoesntHave('cashierShifts', fn ($query) => $query->where('cashier_id', $request->user()->id))
                ->orderBy('start_time')->get()
            : collect();
        $approvedCashRefunds = $request->user()->role === 'staff' && $cinemaId && $settlementEvidenceReady
            ? RefundRequest::with(['ticket.showtime.movie', 'foodOrder'])
                ->where('cinema_id', $cinemaId)->where('status', 'approved')
                ->whereHas('payment', fn ($query) => $query->where('method', 'cash'))
                ->latest('id')->paginate(20, ['*'], 'payout_page')->withQueryString()
            : new LengthAwarePaginator([], 0, 20);

        return view('admin.cashier-shifts.index', [
            'active' => $active, 'expected' => $active?->expectedCash(), 'history' => $history,
            'historyCinemaId' => $historyCinemaId,
            'historyCashierId' => $historyCashierId,
            'historyStatus' => $historyStatus,
            'historyFrom' => $historyFrom,
            'historyTo' => $historyTo,
            'historyCashiers' => $historyCashiers,
            'settlementEvidenceReady' => $settlementEvidenceReady,
            'unverifiedRefundCount' => $unverifiedRefundCount,
            'blockedByPreviousCinemaShift' => $blockedByPreviousCinemaShift,
            'cinemas' => $cinemas,
            'historyCinemas' => $historyCinemas,
            'canManageSchedule' => $canManageSchedule,
            'liveShifts' => $liveShifts,
            'canOpenShift' => $canOpenShift,
            'scheduleDate' => $scheduleDate,
            'scheduleCinema' => $scheduleCinema,
            'scheduleAssignments' => $scheduleAssignments,
            'editAssignment' => $editAssignment,
            'joinAssignments' => $joinAssignments,
            'approvedCashRefunds' => $approvedCashRefunds,
        ]);
    }

    public function join(Request $request)
    {
        abort_unless($request->user()->role === 'staff', 403);
        $assignedId = $this->authorizeSales($request->user());
        $openingCash = $request->input('opening_cash');
        if (is_string($openingCash) && preg_match('/^0[0-9]+$/', $openingCash)) {
            throw ValidationException::withMessages([
                'opening_cash' => 'Nhập giá tiền đầu ca thất bại: giá trị không được bắt đầu bằng số 0.',
            ]);
        }
        $data = $request->validate([
            'assignment_id' => ['required', 'integer', 'exists:cashier_shift_assignments,id'],
            'opening_cash' => ['required', 'integer', 'min:0', 'max:999999999'],
        ]);
        abort_unless($assignedId && Cinema::whereKey($assignedId)->where('status', 'active')->exists(), 403);

        DB::transaction(function () use ($request, $assignedId, $data) {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (CashierShift::where('cashier_id', $request->user()->id)->where('active_claim', 1)->exists())
                throw ValidationException::withMessages(['shift' => 'Bạn đang có một ca chưa đóng.']);
            $assignment = CashierShiftAssignment::whereKey($data['assignment_id'])->lockForUpdate()->firstOrFail();
            if ($assignment->staff_id !== null
                || (int) $assignment->cinema_id !== $assignedId
                || $assignment->shift_date->toDateString() !== now()->toDateString()
                || $assignment->cashierShifts()->where('cashier_id', $request->user()->id)->exists()) {
                throw ValidationException::withMessages(['assignment_id' => 'Chọn ca hôm nay của rạp mà bạn chưa tham gia.']);
            }
            $startsAt = \Carbon\Carbon::parse($assignment->shift_date->toDateString().' '.$assignment->start_time);
            $endsAt = \Carbon\Carbon::parse($assignment->shift_date->toDateString().' '.$assignment->end_time);
            if (now()->lt($startsAt->subMinutes((int) config('cashier_shifts.join_early_minutes', 30)))
                || now()->gte($endsAt)) {
                throw ValidationException::withMessages(['assignment_id' => 'Chỉ có thể tham gia gần giờ bắt đầu và trước khi khung ca kết thúc.']);
            }
            CashierShift::create(['cashier_id' => $request->user()->id, 'cinema_id' => $assignedId,
                'shift_assignment_id' => $assignment->id,
                'opening_cash' => $data['opening_cash'], 'opened_at' => now()]);
        });
        return redirect()->route('admin.cashier-shifts.index')->with('success', 'Đã tham gia ca thu ngân.');
    }

    public function close(Request $request, CashierShift $shift)
    {
        $cinemaId = $this->authorizeSales($request->user());
        abort_if($cinemaId && (int) $shift->cinema_id !== $cinemaId, 403);
        abort_unless((int) $shift->cashier_id === $request->user()->id
            || (in_array($request->user()->role, ['admin', 'manager'], true)
                && $request->user()->hasAdminPermission('cashier-shifts.manage')), 403);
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
