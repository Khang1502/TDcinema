<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Showtime;
use App\Models\Movie;
use App\Models\Room;
use App\Models\RefundRequest;
use App\Models\ShowtimeCancellationIssue;
use App\Support\AssignedCinema;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ShowtimeController extends Controller
{
    /**
     * Danh sách lịch chiếu (lọc theo ngày + phim).
     */
    public function index(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $data = $request->validate(['q'=>['nullable','string','max:150'], 'date'=>['nullable','date_format:Y-m-d'],
            'movie_id'=>['nullable','integer','exists:movies,id'], 'cinema_id'=>['nullable','integer','exists:cinemas,id']]);
        $date = $request->has('date') ? ($data['date'] ?? null) : Carbon::today()->toDateString();
        $movieId = $data['movie_id'] ?? null;
        $cinemaId = $assignedCinemaId ?? ($data['cinema_id'] ?? null);
        $keyword = trim(preg_replace('/\s+/u',' ',$data['q'] ?? ''));
        $movies = Movie::orderBy('title')->get(['id','title','status']);
        $cinemas = \App\Models\Cinema::when($assignedCinemaId, fn ($q) => $q->whereKey($assignedCinemaId))
            ->orderBy('name')->get(['id','name']);
        $query = Showtime::with(['room.cinema','movie'])->withCount(['tickets as confirmed_tickets_count'=>fn ($q)=>$q->whereIn('status',['confirmed','used','no_show'])]);
        if ($date) {
            $day = Carbon::createFromFormat('Y-m-d',$date)->startOfDay();
            $query->where('start_time','>=',$day)->where('start_time','<',$day->copy()->addDay());
        }
        if ($movieId) $query->where('movie_id',$movieId);
        if ($cinemaId) $query->whereHas('room',fn ($q)=>$q->where('cinema_id',$cinemaId));
        if ($keyword !== '') $query->whereIn('movie_id',\App\Support\KeywordSearch::matchingIds($movies,$keyword));
        $showtimes = $query->orderBy('start_time')->orderBy('id')->paginate(20)->withQueryString();
        $cancellationIssues = collect();
        $resolvedIssues = collect();
        $openIssueCount = 0;
        $cancellationRefunds = collect();
        $openRefundCount = 0;
        if (in_array($request->user()->role, ['admin', 'manager'], true)
            && Schema::hasTable('showtime_cancellation_issues')) {
            $issueQuery = ShowtimeCancellationIssue::with(['ticket.seat', 'showtime.movie', 'showtime.room.cinema'])
                ->where('status', 'open')
                ->when($assignedCinemaId, fn ($issues) => $issues->whereHas('showtime.room',
                    fn ($rooms) => $rooms->where('cinema_id', $assignedCinemaId)));
            $cancellationIssues = $issueQuery->orderBy('id')
                ->paginate(20, ['*'], 'issues_page')->withQueryString();
            $openIssueCount = $cancellationIssues->total();
            if (Schema::hasColumn('showtime_cancellation_issues', 'resolved_at')) {
                $resolvedIssues = ShowtimeCancellationIssue::with(['showtime.movie', 'resolver'])
                    ->where('status', 'resolved')
                    ->when($assignedCinemaId, fn ($issues) => $issues->whereHas('showtime.room',
                        fn ($rooms) => $rooms->where('cinema_id', $assignedCinemaId)))
                    ->orderByDesc('resolved_at')->orderByDesc('id')
                    ->paginate(10, ['*'], 'resolved_page')->withQueryString();
            }
            $cancellationRefunds = RefundRequest::with(['ticket.seat', 'ticket.showtime.movie'])
                ->where('cause', 'showtime_cancelled')
                ->whereIn('status', ['pending', 'approved'])
                ->when($assignedCinemaId, fn ($refunds) => $refunds->where('cinema_id', $assignedCinemaId))
                ->orderBy('id')->paginate(20, ['*'], 'refunds_page')->withQueryString();
            $openRefundCount = $cancellationRefunds->total();
        }
        return view('admin.showtimes.index',compact('showtimes','movies','cinemas','date','movieId','cinemaId','keyword',
            'cancellationIssues','resolvedIssues','openIssueCount','cancellationRefunds','openRefundCount'));
    }

    /**
     * Màn hình Lịch chiếu (lọc theo ngày + phim, hiển thị theo mock).
     */
    public function schedule(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $date = $request->input('date', Carbon::today()->format('Y-m-d'));
        $movies = Movie::orderBy('title')->get();

        // Chọn phim mặc định: phim truyền vào, hoặc phim đầu tiên nếu có danh sách
        $movieId = $request->input('movie_id');
        if (!$movieId && $movies->count() > 0) {
            $movieId = $movies->first()->id;
        }

        $showtimes = collect();
        if ($movieId) {
            $selectedDay = Carbon::parse($date);
            $showtimes = Showtime::with(['room.cinema', 'movie'])
                ->when($assignedCinemaId, fn ($q) => $q->whereHas('room', fn ($rooms) => $rooms->where('cinema_id', $assignedCinemaId)))
                ->whereBetween('start_time', [$selectedDay->copy()->startOfDay(), $selectedDay->copy()->endOfDay()])
                ->where('movie_id', $movieId)
                ->orderBy('start_time')
                ->get();
        }

        return view('admin.showtimes.schedule', compact('showtimes', 'movies', 'date', 'movieId'));
    }

    public function create(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $movies = Movie::where('status','now_showing')->orderBy('title')->get();
        $rooms = Room::with('cinema')
            ->when($assignedCinemaId, fn ($q) => $q->where('cinema_id', $assignedCinemaId))
            ->orderBy('cinema_id')
            ->orderBy('id')
            ->get();

        // Prefill khi nhấn “Thêm suất chiếu” từ trang lịch/schedule
        $prefillMovie = $request->query('movie_id');
        $prefillRoom  = $request->query('room_id');
        $prefillDate  = $request->query('date') ?: Carbon::today()->toDateString();

        // Giờ mặc định: 09:00 - 11:00 của ngày được chọn (có thể override qua query start_time/end_time)
        $defaultStart = $request->query('start_time')
            ? Carbon::parse($request->query('start_time'))
            : Carbon::parse($prefillDate . ' 09:00');

        $defaultEnd = $request->query('end_time')
            ? Carbon::parse($request->query('end_time'))
            : (clone $defaultStart)->addHours(2);
        if ($defaultStart <= now()) {
            $defaultStart = now()->addHour()->startOfHour();
            $defaultEnd = $defaultStart->copy()->addHours(2);
        } elseif ($defaultEnd <= $defaultStart) {
            $defaultEnd = $defaultStart->copy()->addHours(2);
        }

        return view('admin.showtimes.create', compact(
            'movies',
            'rooms',
            'prefillMovie',
            'prefillRoom',
            'prefillDate',
            'defaultStart',
            'defaultEnd'
        ));
    }

    public function store(Request $request)
    {
        $data = $this->validatedData($request);
        return DB::transaction(function () use ($data) {
            $room = Room::with('cinema')->whereKey($data['room_id'])->lockForUpdate()->firstOrFail();
            $this->assertFutureStart($data['start_time']);
            $this->assertActiveSchedule($data, $room);
            $conflicts = $this->findConflicts($data);
            if ($conflicts->isNotEmpty()) {
                return back()->withInput()->withErrors([
                    'start_time' => 'Phòng đã có suất trùng: '.$this->formatConflicts($conflicts),
                ]);
            }
            Showtime::create($data);

            return redirect()->route('admin.showtimes.index')->with('success', 'Đã thêm suất chiếu.');
        }, 3);
    }

    public function edit(Showtime $showtime)
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        abort_if($assignedCinemaId && (int) $showtime->room?->cinema_id !== $assignedCinemaId, 403);
        $movies = Movie::orderBy('title')->get();
        $rooms = Room::with('cinema')
            ->when($assignedCinemaId, fn ($q) => $q->where('cinema_id', $assignedCinemaId))
            ->orderBy('cinema_id')
            ->orderBy('id')
            ->get();
        return view('admin.showtimes.edit', compact('showtime', 'movies', 'rooms'));
    }

    public function update(Request $request, Showtime $showtime, \App\Services\ShowtimeCancellationService $cancellations)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        abort_if($assignedCinemaId && (int) $showtime->room?->cinema_id !== $assignedCinemaId, 403);
        $data = $this->validatedData($request);
        return DB::transaction(function () use ($data, $showtime, $request, $cancellations) {
            $roomIds = collect([$showtime->room_id, $data['room_id']])->unique()->sort()->values()->all();
            $rooms = Room::with('cinema')->whereIn('id', $roomIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current = Showtime::whereKey($showtime->id)->lockForUpdate()->firstOrFail();
            if ((int) $current->room_id !== (int) $showtime->room_id) {
                return back()->withInput()->withErrors(['room_id' => 'Suất chiếu đã được chuyển phòng. Vui lòng tải lại trang.']);
            }
            if ($current->start_time->format('Y-m-d\TH:i') !== $data['start_time']) {
                $this->assertFutureStart($data['start_time']);
            }
            if ($current->status === 'cancelled' && $data['status'] === 'active'
                && $current->tickets()->exists()) {
                return back()->withInput()->withErrors([
                    'showtime' => 'Suất đã hủy có vé và nghĩa vụ hoàn tiền; tạo suất mới thay vì mở bán lại suất này.',
                ]);
            }
            $this->assertActiveSchedule($data, $rooms[$data['room_id']] ?? null);
            if ($current->tickets()->exists() && (
                (int) $current->movie_id !== (int) $data['movie_id']
                || (int) $current->room_id !== (int) $data['room_id']
                || $current->start_time->format('Y-m-d\TH:i') !== $data['start_time']
                || $current->end_time->format('Y-m-d\TH:i') !== $data['end_time']
                || (float) $current->base_price !== (float) $data['base_price']
            )) {
                return back()->withInput()->withErrors(['showtime' => 'Suất chiếu đã có vé; không thể đổi phim, phòng, thời gian hoặc giá. Có thể chuyển trạng thái sang hủy.']);
            }
            $conflicts = $this->findConflicts($data, $current->id);
            if ($conflicts->isNotEmpty()) {
                return back()->withInput()->withErrors([
                    'start_time' => 'Phòng đã có suất trùng: '.$this->formatConflicts($conflicts),
                ]);
            }
            $current->update($data);
            if ($data['status'] === 'cancelled' && $current->tickets()->exists()) {
                $result = $cancellations->cancel($current->id, $request->user()->id,
                    'Quản trị viên hủy suất chiếu');
                return redirect()->route('admin.showtimes.index')->with(
                    $result['issues'] ? 'warning' : 'success',
                    "Đã hủy suất chiếu; tạo {$result['pending_refunds']} yêu cầu hoàn tiền, {$result['issues']} ngoại lệ cần đối soát."
                );
            }

            return redirect()->route('admin.showtimes.index')->with('success', 'Đã cập nhật suất chiếu.');
        }, 3);
    }

    public function destroy(Showtime $showtime, \App\Services\ShowtimeCancellationService $cancellations)
    {
        $assignedCinemaId = AssignedCinema::id(auth()->user());
        abort_if($assignedCinemaId && (int) $showtime->room?->cinema_id !== $assignedCinemaId, 403);
        if ($showtime->tickets()->exists()) {
            $result = $cancellations->cancel($showtime->id, auth()->id(), 'Quản trị viên hủy suất chiếu');
            return redirect()->route('admin.showtimes.index')->with(
                $result['issues'] ? 'warning' : 'success',
                "Đã hủy suất chiếu; tạo {$result['pending_refunds']} yêu cầu hoàn tiền, {$result['issues']} ngoại lệ cần đối soát."
            );
        }
        $showtime->delete();
        return redirect()->route('admin.showtimes.index')->with('success', 'Đã xóa suất chiếu.');
    }

    public function refreshSchedule(Request $request, \App\Services\MovieScheduleService $schedules)
    {
        abort_if(AssignedCinema::id($request->user()) !== null, 403, 'Chỉ super admin được lập lịch toàn hệ thống.');
        $data = $request->validate(['days'=>['required','integer','between:1,30']]);
        $result = $schedules->fill((int) $data['days']);
        $message = "Đã thêm {$result['created']} suất, cân đối {$result['reassigned']} suất cho phim đang chiếu, gỡ {$result['deleted']} suất sắp chiếu và đóng {$result['closed']} suất có vé.";
        if ($result['missing']) $message .= ' Có '.count($result['missing']).' lịch chưa đủ phòng trống.';
        return back()->with($result['missing'] ? 'warning' : 'success', $message);
    }

    private function validatedData(Request $request): array
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $data = $request->validate([
            'movie_id'    => ['required', \Illuminate\Validation\Rule::exists('movies', 'id')->where('status', 'now_showing')],
            'room_id'     => ['required', \Illuminate\Validation\Rule::exists('rooms', 'id')
                ->when($assignedCinemaId, fn ($rule) => $rule->where('cinema_id', $assignedCinemaId))],
            'start_time'  => ['required', 'date_format:Y-m-d\\TH:i'],
            'end_time'    => ['required', 'date_format:Y-m-d\\TH:i', 'after:start_time'],
            'base_price'  => ['required', 'numeric', 'between:0,99999999.99', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'status'      => ['required', 'in:active,cancelled'],
        ]);
        $this->assertActiveSchedule($data);

        return $data;
    }

    private function assertActiveSchedule(array $data, ?Room $room = null): void
    {
        if ($data['status'] !== 'active') {
            return;
        }
        $room ??= Room::with('cinema')->findOrFail($data['room_id']);
        if ($room->status !== 'active' || $room->cinema?->status !== 'active') {
            throw ValidationException::withMessages(['room_id' => 'Phòng hoặc rạp đang ngừng hoạt động.']);
        }
        if (! $room->seats()->where('status', true)->exists()) {
            throw ValidationException::withMessages(['room_id' => 'Phòng cần có ít nhất một ghế đang sử dụng trước khi mở suất chiếu.']);
        }
        $movie = Movie::findOrFail($data['movie_id']);
        $minutes = Carbon::parse($data['start_time'])->diffInMinutes(Carbon::parse($data['end_time']));
        if ($minutes < (int) $movie->duration) {
            throw ValidationException::withMessages(['end_time' => 'Suất chiếu phải đủ thời lượng phim.']);
        }
    }

    private function assertFutureStart(string $startTime): void
    {
        if (Carbon::parse($startTime) <= now()) {
            throw ValidationException::withMessages([
                'start_time' => 'Thời gian bắt đầu phải ở tương lai; không thể tạo hoặc dời suất chiếu về ngày giờ đã qua.',
            ]);
        }
    }

    /**
     * Nhân bản lịch chiếu từ một ngày sang ngày khác cho cùng phim.
     */
    public function cloneDay(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $data = $request->validate([
            'movie_id'    => ['required', \Illuminate\Validation\Rule::exists('movies', 'id')->where('status', 'now_showing')],
            'source_date' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'room_id'     => ['nullable', \Illuminate\Validation\Rule::exists('rooms', 'id')
                ->when($assignedCinemaId, fn ($rule) => $rule->where('cinema_id', $assignedCinemaId))],
        ]);

        $sourceDate = Carbon::parse($data['source_date'])->toDateString();
        $targetDate = Carbon::parse($data['target_date'])->toDateString();

        if ($sourceDate === $targetDate) {
            return back()->withInput()->withErrors(['target_date' => 'Ngày đích phải khác ngày nguồn.']);
        }

        $query = Showtime::with(['room.cinema', 'movie'])
            ->when($assignedCinemaId, fn ($q) => $q->whereHas('room', fn ($rooms) => $rooms->where('cinema_id', $assignedCinemaId)))
            ->where('movie_id', $data['movie_id'])
            ->whereBetween('start_time', [
                Carbon::parse($sourceDate)->startOfDay(),
                Carbon::parse($sourceDate)->endOfDay(),
            ]);

        if (!empty($data['room_id'])) {
            $query->where('room_id', $data['room_id']);
        }

        $sourceShowtimes = $query->get();
        if ($sourceShowtimes->isEmpty()) {
            return back()->with('warning', 'Không có suất chiếu để sao chép cho ngày nguồn đã chọn.');
        }

        $created = 0;
        $skipped = [];
        $targetDay = Carbon::parse($targetDate);

        foreach ($sourceShowtimes as $source) {
            $startTime = Carbon::parse($source->start_time)->setDate($targetDay->year, $targetDay->month, $targetDay->day);
            if ($startTime <= now()) {
                $skipped[] = 'Suất #'.$source->id.' có giờ bắt đầu đã qua';
                continue;
            }
            $durationSeconds = (int)$source->start_time->diffInSeconds($source->end_time,false);
            if ($durationSeconds <= 0) {
                $skipped[] = 'Suất #'.$source->id.' có thời gian kết thúc không hợp lệ';
                continue;
            }
            $endTime = $startTime->copy()->addSeconds($durationSeconds);

            $payload = [
                'movie_id'   => $source->movie_id,
                'room_id'    => $source->room_id,
                'start_time' => $startTime->format('Y-m-d\TH:i'),
                'end_time'   => $endTime->format('Y-m-d\TH:i'),
                'base_price' => $source->base_price,
                'status'     => $source->status,
            ];

            $skipReason = DB::transaction(function () use ($payload) {
                $room = Room::with('cinema')->whereKey($payload['room_id'])->lockForUpdate()->first();
                if (! $room) {
                    return 'Phòng của suất nguồn không còn tồn tại';
                }
                try {
                    $this->assertActiveSchedule($payload, $room);
                } catch (ValidationException $exception) {
                    return $exception->getMessage();
                }
                $conflict = $this->findConflicts($payload);
                if ($conflict->isNotEmpty()) {
                    return $this->formatConflicts($conflict);
                }
                Showtime::create($payload);

                return null;
            }, 3);
            if ($skipReason !== null) {
                $skipped[] = $skipReason;
                continue;
            }
            $created++;
        }

        $message = "Đã sao chép {$created} suất chiếu sang {$targetDate}.";
        if (!empty($skipped)) {
            $message .= ' Bỏ qua: ' . implode(' | ', $skipped);
            return redirect()->back()->with('warning', $message);
        }

        return redirect()->back()->with('success', $message);
    }

    private function findConflicts(array $data, ?int $ignoreId = null): Collection
    {
        $start = Carbon::parse($data['start_time']);
        $end = Carbon::parse($data['end_time']);

        if ($data['status'] !== 'active') {
            return collect();
        }
        $query = Showtime::with(['movie', 'room'])
            ->where('status', 'active')
            ->where('room_id', $data['room_id'])
            ->where(function ($q) use ($start, $end) {
                $q->where('start_time', '<', $end)
                    ->where('end_time', '>', $start);
            });

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->lockForUpdate()->get();
    }

    private function formatConflicts(Collection $conflicts): string
    {
        return $conflicts->map(function (Showtime $conflict) {
            $start = Carbon::parse($conflict->start_time)->format('H:i');
            $end = Carbon::parse($conflict->end_time)->format('H:i');
            $room = $conflict->room->name ?? 'Phòng ?';
            $movie = $conflict->movie->title ?? 'Phim ?';
            return "{$movie} ({$room}, {$start}-{$end})";
        })->implode('; ');
    }
}
