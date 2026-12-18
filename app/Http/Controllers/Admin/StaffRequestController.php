<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\StaffRequestInbox;
use Illuminate\Http\Request;

class StaffRequestController extends Controller
{
    public function index(Request $request, StaffRequestInbox $inbox)
    {
        return view('admin.staff-requests.index', [
            'requests' => $inbox->page($request->user()),
            'staffRequestInbox' => $inbox,
        ]);
    }

    public function summary(Request $request, StaffRequestInbox $inbox)
    {
        abort_unless($inbox->canView($request->user()), 403);
        $summary = $inbox->summary($request->user());
        $latest = $summary['items']->first();

        return response()->json([
            'count' => $summary['count'],
            'latest_id' => $latest?->id,
            'latest_title' => $latest ? ($latest->food_order_id ? 'Yêu cầu hoàn bắp nước' : 'Yêu cầu hủy vé') : null,
            'latest_url' => $latest ? $inbox->url($latest) : null,
            'html' => view('admin.components.staff-request-items', ['items' => $summary['items']])->render(),
        ])->header('Cache-Control', 'no-store');
    }
}
