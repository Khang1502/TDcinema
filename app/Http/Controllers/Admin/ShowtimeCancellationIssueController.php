<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RefundRequest;
use App\Models\ShowtimeCancellationIssue;
use App\Support\AssignedCinema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShowtimeCancellationIssueController extends Controller
{
    public function resolve(Request $request, ShowtimeCancellationIssue $issue)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'manager'], true), 403);
        $cinemaId = AssignedCinema::id($request->user());
        abort_if($cinemaId && (int) $issue->showtime?->room?->cinema_id !== $cinemaId, 403);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['no_refund_due', 'duplicate'])],
            'resolution_note' => ['required', 'string', 'min:20', 'max:450'],
            'resolution_reference' => ['required', 'string', 'min:3', 'max:120'],
        ]);
        if (! Schema::hasColumn('showtime_cancellation_issues', 'resolved_at')) {
            throw ValidationException::withMessages(['issue' => 'Cần cập nhật cấu trúc xử lý ngoại lệ trước khi thao tác.']);
        }

        return DB::transaction(function () use ($request, $issue, $data, $cinemaId) {
            $locked = ShowtimeCancellationIssue::with('showtime.room')
                ->whereKey($issue->id)->lockForUpdate()->firstOrFail();
            abort_if($cinemaId && (int) $locked->showtime?->room?->cinema_id !== $cinemaId, 403);
            if ($locked->status !== 'open' || $locked->kind !== 'food_refund') {
                throw ValidationException::withMessages(['issue' => 'Ngoại lệ này không còn ở trạng thái chờ quyết định bắp nước.']);
            }
            if (Schema::hasTable('showtime_cancellation_issue_food_orders')) {
                $foodIds = DB::table('showtime_cancellation_issue_food_orders')
                    ->where('issue_id', $locked->id)->pluck('food_order_id');
                if ($foodIds->isNotEmpty() && RefundRequest::whereIn('food_order_id', $foodIds)
                    ->whereIn('status', ['pending', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['issue' => 'Đang có yêu cầu hoàn bắp nước; phải xử lý khoản hoàn trước.']);
                }
            }
            $decision = $data['decision'] === 'duplicate' ? 'Ngoại lệ trùng' : 'Không phát sinh hoàn';
            $locked->update(['status' => 'resolved', 'resolved_at' => now(),
                'resolved_by' => $request->user()->id,
                'resolution_reference' => trim($data['resolution_reference']),
                'resolution_note' => $decision.': '.trim($data['resolution_note'])]);

            return back()->with('success', 'Đã ghi quyết định xử lý ngoại lệ cùng chứng từ. Không phát sinh bút toán hoàn tiền.');
        }, 3);
    }
}
