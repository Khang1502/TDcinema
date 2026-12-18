<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cinema;
use App\Models\Banner;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Order;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\RoomSeatSyncService;
use App\Support\CinemaRegions;
use App\Support\AssignedCinema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class CinemaController extends Controller
{
    public function index(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $directory = Cinema::when($assignedCinemaId, fn ($query) => $query->whereKey($assignedCinemaId))
            ->orderBy('name')->get(['id', 'name', 'city', 'region', 'status']);
        $regions = CinemaRegions::groups($directory);
        $cinemaCount = $directory->count();
        $selectedRegion = array_key_exists($request->string('region')->toString(), CinemaRegions::LABELS)
            ? $request->string('region')->toString() : '';
        $cities = $directory->when($selectedRegion !== '', fn ($items) => $items->where('region_key', $selectedRegion))
            ->pluck('city')->filter()->unique()->sort()->values();
        $filters = [
            'region' => $selectedRegion,
            'city' => $cities->contains($request->query('city')) ? $request->query('city') : '',
            'status' => in_array($request->query('status'), ['active', 'inactive', 'maintenance'], true) ? $request->query('status') : '',
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 255),
            'view'=>$request->query('view') === 'list' ? 'list' : 'grid',
        ];
        $cinemas = Cinema::withCount('rooms')
            ->when($assignedCinemaId, fn ($query) => $query->whereKey($assignedCinemaId))
            ->when($filters['region'] !== '', fn ($query) => $query->whereIn('id', $regions[$selectedRegion]['cinemas']->pluck('id')))
            ->when($filters['city'] !== '', fn ($query) => $query->where('city', $filters['city']))
            ->when($filters['status'] !== '', fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['q'] !== '', function ($query) use ($filters) {
                $query->where(function ($query) use ($filters) {
                    $query->where('name', 'like', '%'.$filters['q'].'%')->orWhere('address', 'like', '%'.$filters['q'].'%');
                });
            })
            ->orderBy('name')
            ->paginate(10)->withQueryString();

        $counts = ['active'=>$directory->where('status','active')->count(),'maintenance'=>$directory->where('status','maintenance')->count(),
            'inactive'=>$directory->where('status','inactive')->count(),'rooms'=>Room::when($assignedCinemaId, fn ($query) => $query->where('cinema_id', $assignedCinemaId))->count()];
        return view('admin.cinemas.index', compact('cinemas','regions','cities','filters','cinemaCount','counts'));
    }

    public function create()
    {
        abort_if(AssignedCinema::id(auth()->user()) !== null, 403);
        $regionOptions = CinemaRegions::LABELS;
        $citySuggestions = CinemaRegions::citySuggestions(Cinema::get(['city']));

        return view('admin.cinemas.create', compact('regionOptions', 'citySuggestions'));
    }

    public function store(Request $request)
    {
        abort_if(AssignedCinema::id($request->user()) !== null, 403);
        $data = $this->validatedData($request);
        $path = $this->uploadedImage($request);
        try {
            $cinema = Cinema::create([...$data, 'image_path' => $path]);
        } catch (Throwable $exception) {
            $this->deleteOwnedImage($path);
            throw $exception;
        }

        // Sau khi tạo rạp, chuyển thẳng sang trang Sửa để thêm phòng chiếu
        return redirect()
            ->route('admin.cinemas.edit', $cinema)
            ->with('success', 'Đã tạo rạp. Thêm phòng chiếu cho rạp này.');
    }

    public function edit(Cinema $cinema)
    {
        $this->authorizeCinema($cinema);
        $cinema->loadCount('rooms')->load(['rooms' => fn ($query) => $query->orderBy('id')]);
        $regionOptions = CinemaRegions::LABELS;
        $citySuggestions = CinemaRegions::citySuggestions(Cinema::whereKey($cinema->id)->get(['city']));

        return view('admin.cinemas.edit', compact('cinema', 'regionOptions', 'citySuggestions'));
    }

    public function update(Request $request, Cinema $cinema)
    {
        $this->authorizeCinema($cinema);
        $data = $this->validatedData($request, $cinema->id);
        if ($cinema->status === 'active' && $data['status'] !== 'active'
            && $cinema->rooms()->whereHas('showtimes', fn ($query) => $query
                ->where('status', 'active')->where('start_time', '>', now()))->exists()) {
            throw ValidationException::withMessages(['status' => 'Rạp còn suất chiếu tương lai. Hãy xử lý các suất này trước khi ngừng hoạt động.']);
        }
        $oldPath = $cinema->image_path;
        $newPath = $request->hasFile('image') ? $this->uploadedImage($request) : null;
        $path = $newPath ?? ($request->boolean('remove_image') ? null : $oldPath);
        try {
            $cinema->update([...$data, 'image_path' => $path]);
        } catch (Throwable $exception) {
            $this->deleteOwnedImage($newPath);
            throw $exception;
        }
        if ($oldPath !== $path) $this->deleteOwnedImage($oldPath);

        return redirect()->route('admin.cinemas.index')->with('success', 'Đã cập nhật rạp.');
    }

    public function destroy(Cinema $cinema)
    {
        $this->authorizeCinema($cinema);
        if ($cinema->rooms()->whereHas('showtimes', fn ($query) => $query
            ->where('status', 'active')->where('start_time', '>', now()))->exists()) {
            throw ValidationException::withMessages(['status' => 'Rạp còn suất chiếu tương lai. Hãy xử lý các suất này trước khi xóa.']);
        }
        $hasShowtimes = $cinema->rooms()->whereHas('showtimes')->exists()
            || Order::where('cinema_id', $cinema->id)->exists()
            || CashierShift::where('cinema_id', $cinema->id)->exists()
            || User::where('cinema_id', $cinema->id)->exists();

        if ($hasShowtimes) {
            $cinema->update(['status' => 'inactive']);
            return redirect()->route('admin.cinemas.index')->with('warning', 'Rạp có suất chiếu/vé. Đã chuyển sang trạng thái ngưng hoạt động.');
        }

        $path = $cinema->image_path;
        DB::transaction(function () use ($cinema) {
            foreach ($cinema->rooms()->lockForUpdate()->get() as $room) {
                Seat::where('room_id', $room->id)->delete();
                $room->delete();
            }
            $cinema->delete();
        });
        $this->deleteOwnedImage($path);

        return redirect()->route('admin.cinemas.index')->with('success', 'Đã xoá rạp.');
    }

    private function validatedData(Request $request, $cinemaId = null): array
    {
        $data = $request->validate([
            'name'    => ['required', 'string', 'max:255', new \App\Rules\StartsWithLetterOrNumber(), 'unique:cinemas,name' . ($cinemaId ? ',' . $cinemaId : '')],
            'address' => ['nullable', 'string', 'max:255'],
            'city'    => ['nullable', 'string', 'max:255'],
            'region'  => ['nullable', Rule::in(array_keys(CinemaRegions::LABELS))],
            'status'  => ['nullable', 'in:active,inactive,maintenance'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_image' => ['nullable', 'boolean'],
        ], [
            'image.image' => 'Vui lòng chọn một tệp hình ảnh hợp lệ.',
            'image.mimes' => 'Ảnh rạp phải có định dạng JPG, PNG hoặc WEBP.',
            'image.max' => 'Ảnh rạp không được vượt quá 4 MB.',
        ], ['image' => 'ảnh rạp', 'remove_image' => 'gỡ ảnh rạp']);
        unset($data['image'], $data['remove_image']);

        // Mặc định nếu không chọn sẽ là active
        if (empty($data['status'])) {
            $data['status'] = 'active';
        }

        return $data;
    }

    private function uploadedImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) return null;

        $path = $request->file('image')->store('cinemas', 'public');
        if (! $path) {
            throw ValidationException::withMessages(['image' => 'Không thể lưu ảnh rạp. Vui lòng thử lại.']);
        }

        return $path;
    }

    private function deleteOwnedImage(?string $path): void
    {
        if ($path && preg_match('#^cinemas/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)$#', $path)
            && ! Cinema::where('image_path', $path)->exists()
            && ! Banner::where('image_path', $path)->exists()) {
            Storage::disk('public')->delete($path);
        }
    }

    // Phòng chiếu: thêm nhanh trong trang rạp
    public function storeRoom(Request $request, Cinema $cinema)
    {
        $this->authorizeCinema($cinema);
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber(),
                Rule::unique('rooms', 'name')->where('cinema_id', $cinema->id)],
            'type'        => ['required', 'in:2D,3D,IMAX,VIP'],
            'total_seats' => ['nullable', 'integer', 'min:0', 'max:260'],
            'status'      => ['nullable', 'in:active,inactive,maintenance'],
        ]);

        $data['cinema_id'] = $cinema->id;
        $room = Room::create($data);
        $this->generateSeats($room);

        return redirect()->route('admin.cinemas.edit', $cinema)->with('success', 'Đã thêm phòng chiếu.');
    }

    public function destroyRoom(Cinema $cinema, Room $room)
    {
        $this->authorizeCinema($cinema);
        if ($room->cinema_id !== $cinema->id) {
            abort(404);
        }
        if ($room->showtimes()->where('status', 'active')->where('start_time', '>', now())->exists()) {
            throw ValidationException::withMessages(['status' => 'Phòng còn suất chiếu tương lai. Hãy xử lý các suất này trước khi xóa.']);
        }
        if ($room->showtimes()->exists()) {
            $room->update(['status' => 'inactive']);
            return redirect()->route('admin.cinemas.edit', $cinema)->with('warning', 'Phòng đã có suất chiếu, hệ thống chỉ vô hiệu hoá phòng.');
        }
        DB::transaction(function () use ($room) {
            Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            Seat::where('room_id', $room->id)->delete();
            $room->delete();
        });
        return redirect()->route('admin.cinemas.edit', $cinema)->with('success', 'Đã xoá phòng chiếu.');
    }

    public function updateRoom(Request $request, Cinema $cinema, Room $room)
    {
        $this->authorizeCinema($cinema);
        if ($room->cinema_id !== $cinema->id) {
            abort(404);
        }

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber(),
                Rule::unique('rooms', 'name')->where('cinema_id', $cinema->id)->ignore($room->id)],
            'type'        => ['required', 'in:2D,3D,IMAX,VIP'],
            'total_seats' => ['nullable', 'integer', 'min:0', 'max:260'],
            'status'      => ['nullable', 'in:active,inactive,maintenance'],
        ]);
        if ($room->status === 'active' && ($data['status'] ?? 'active') !== 'active'
            && $room->showtimes()->where('status', 'active')->where('start_time', '>', now())->exists()) {
            throw ValidationException::withMessages(['status' => 'Phòng còn suất chiếu tương lai. Hãy xử lý các suất này trước khi ngừng hoạt động.']);
        }
        if (empty($data['status'])) {
            $data['status'] = 'active';
        }

        DB::transaction(function () use ($room, $data) {
            $previousCapacity = (int) $room->total_seats;
            $room->update($data);
            app(RoomSeatSyncService::class)->sync($room, $previousCapacity);
        });

        return redirect()->route('admin.cinemas.edit', [$cinema, 'edit_room' => null])->with('success', 'Đã cập nhật phòng chiếu.');
    }

    /** Đồng bộ số ghế mà không thay ID của ghế cũ. */
    private function generateSeats(Room $room): void
    {
        app(RoomSeatSyncService::class)->sync($room);
    }

    private function authorizeCinema(Cinema $cinema): void
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        abort_if($assignedCinemaId && (int) $cinema->id !== $assignedCinemaId, 403,
            'Không được thao tác rạp khác.');
    }
}
