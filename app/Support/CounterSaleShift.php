<?php

namespace App\Support;

use App\Models\CashierShift;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CounterSaleShift
{
    public static function active(Request $request, bool $lock = false): ?CashierShift
    {
        $data = $request->validate(['shift_id' => ['nullable', 'integer', 'min:1']]);
        $user = $request->user();
        $assignedCinemaId = AssignedCinema::id($user);
        $query = CashierShift::query()->with('cinema');
        if ($lock) $query->lockForUpdate();

        if (isset($data['shift_id'])) {
            abort_unless(in_array($user->role, ['admin', 'manager'], true)
                && $user->hasAdminPermission('cashier-shifts.manage'), 403);
            $shift = $query->findOrFail($data['shift_id']);
            abort_if($assignedCinemaId !== null && (int) $shift->cinema_id !== $assignedCinemaId, 403);
            if ($shift->closed_at || (int) $shift->active_claim !== 1) {
                throw ValidationException::withMessages(['shift' => 'Ca đã đóng hoặc không còn hoạt động. Chọn lại ca đang mở trước khi bán hàng.']);
            }

            return $shift;
        }

        return $query->where('cashier_id', $user->id)->where('active_claim', 1)
            ->whereNull('closed_at')
            ->when($assignedCinemaId, fn ($shifts) => $shifts->where('cinema_id', $assignedCinemaId))
            ->first();
    }
}
