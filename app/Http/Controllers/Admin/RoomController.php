<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cinema;
use App\Models\Room;
use App\Models\Seat;
use App\Services\RoomSeatSyncService;
use App\Support\AssignedCinema;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoomController extends Controller
{
    public function index(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $cinemaId = $assignedCinemaId ?? $request->get('cinema_id');

        $roomsQuery = Room::with('cinema')->orderBy('cinema_id')->orderBy('id');
        if ($cinemaId) {
            $roomsQuery->where('cinema_id', $cinemaId);
        }

        $rooms = $roomsQuery->paginate(10)->appends($request->query());
        $cinemas = Cinema::when($assignedCinemaId, fn ($query) => $query->whereKey($assignedCinemaId))
            ->orderBy('name')->get();

        return view('admin.rooms.index', compact('rooms', 'cinemas', 'cinemaId'));
    }

    public function create()
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        $cinemas = Cinema::when($assignedCinemaId, fn ($query) => $query->whereKey($assignedCinemaId))
            ->orderBy('name')->get();
        return view('admin.rooms.create', compact('cinemas'));
    }

    public function store(Request $request)
    {
        $data = $this->validatedData($request);
        $room = Room::create($data);
        $this->generateSeats($room);

        return redirect()->route('admin.rooms.index')->with('success', 'Đã thêm phòng chiếu.');
    }

    public function edit(Room $room)
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        abort_if($assignedCinemaId && (int) $room->cinema_id !== $assignedCinemaId, 403);
        $cinemas = Cinema::when($assignedCinemaId, fn ($query) => $query->whereKey($assignedCinemaId))
            ->orderBy('name')->get();
        return view('admin.rooms.edit', compact('room', 'cinemas'));
    }

    public function update(Request $request, Room $room, RoomSeatSyncService $seatSync)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        abort_if($assignedCinemaId && (int) $room->cinema_id !== $assignedCinemaId, 403);
        $data = $this->validatedData($request, $room->id);
        if ($room->status === 'active' && $data['status'] !== 'active'
            && $room->showtimes()->where('status', 'active')->where('start_time', '>', now())->exists()) {
            throw ValidationException::withMessages(['status' => 'Phòng còn suất chiếu tương lai. Hãy xử lý các suất này trước khi ngừng hoạt động.']);
        }
        if ((int) $room->cinema_id !== (int) $data['cinema_id'] && $room->showtimes()->exists()) {
            throw ValidationException::withMessages(['cinema_id' => 'Phòng đã có lịch chiếu; không thể chuyển sang rạp khác.']);
        }
        DB::transaction(function () use ($room, $data, $seatSync) {
            $previousCapacity = (int) $room->total_seats;
            $room->update($data);
            $seatSync->sync($room, $previousCapacity);
        });

        return redirect()->route('admin.rooms.index')->with('success', 'Đã cập nhật phòng chiếu.');
    }

    public function destroy(Room $room)
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        abort_if($assignedCinemaId && (int) $room->cinema_id !== $assignedCinemaId, 403);
        if ($room->showtimes()->where('status', 'active')->where('start_time', '>', now())->exists()) {
            throw ValidationException::withMessages(['status' => 'Phòng còn suất chiếu tương lai. Hãy xử lý các suất này trước khi xóa.']);
        }
        if ($room->showtimes()->exists() || $room->seats()->whereHas('tickets')->exists()) {
            $room->update(['status' => 'inactive']);
            return redirect()->route('admin.rooms.index')->with('warning', 'Phòng có lịch sử suất chiếu/vé; đã chuyển sang ngưng hoạt động.');
        }
        DB::transaction(function () use ($room) {
            Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            Seat::where('room_id', $room->id)->delete();
            $room->delete();
        });
        return redirect()->route('admin.rooms.index')->with('success', 'Đã xoá phòng chiếu.');
    }

    private function validatedData(Request $request, ?int $roomId = null): array
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $data = $request->validate([
            'cinema_id'   => ['required', \Illuminate\Validation\Rule::exists('cinemas', 'id')
                ->when($assignedCinemaId, fn ($rule) => $rule->where('id', $assignedCinemaId))],
            'name'        => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber(),
                \Illuminate\Validation\Rule::unique('rooms', 'name')->where('cinema_id', $request->input('cinema_id'))->ignore($roomId)],
            'type'        => ['required', 'in:2D,3D,IMAX,VIP'],
            'total_seats' => ['nullable', 'integer', 'min:0', 'max:260'],
            'status'      => ['nullable', 'in:active,inactive,maintenance'],
        ]);

        if (empty($data['status'])) {
            $data['status'] = 'active';
        }

        return $data;
    }

    /**
     * Tự động sinh ghế cho phòng dựa trên total_seats (nếu có).
     * Hiện tại sẽ xoá ghế cũ và tạo lại với cấu trúc A1..A10, B1..B10, ...
     */
    private function generateSeats(Room $room): void
    {
        app(RoomSeatSyncService::class)->sync($room);
    }
}
