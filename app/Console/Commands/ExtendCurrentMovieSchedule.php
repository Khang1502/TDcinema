<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\Room;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExtendCurrentMovieSchedule extends Command
{
    protected $signature = 'movies:extend-current-schedule
        {--from= : Ngày bắt đầu, mặc định ngày mai}
        {--to=2027-12-31 : Ngày cuối cùng cần có lịch}
        {--dry-run : Chỉ tính số suất cần đổi hoặc tạo}';

    protected $description = 'Bổ sung lịch cho phim đang chiếu, giữ nguyên suất đã có vé và tránh trùng phòng';

    private const TIMES = ['09:00', '12:45', '16:30', '20:15'];

    public function handle(): int
    {
        $from = $this->date($this->option('from') ?: now()->addDay()->toDateString());
        $to = $this->date((string) $this->option('to'));
        if (! $from || ! $to || $from->gt($to)) {
            $this->error('Khoảng ngày không hợp lệ. Dùng định dạng YYYY-MM-DD.');
            return self::FAILURE;
        }

        $movies = Movie::where('status', 'now_showing')->orderBy('id')->get(['id', 'duration', 'is_imax']);
        $rooms = Room::where('status', 'active')
            ->whereHas('cinema', fn ($query) => $query->where('status', 'active'))
            ->whereHas('seats', fn ($query) => $query->where('status', true))
            ->orderBy('cinema_id')->orderBy('id')->get(['id', 'cinema_id', 'type']);
        if ($movies->isEmpty() || $rooms->isEmpty()) {
            $this->error('Không có phim đang chiếu hoặc phòng hoạt động có ghế.');
            return self::FAILURE;
        }

        $roomMap = $rooms->keyBy('id');
        $roomsByCinema = $rooms->groupBy('cinema_id');
        $movieMap = $movies->keyBy('id');
        $totals = ['reassigned' => 0, 'created' => 0, 'missing' => 0];
        $dryRun = (bool) $this->option('dry-run');
        $this->info(($dryRun ? 'Xem trước' : 'Bổ sung').' lịch cho '.$movies->count().' phim từ '.$from->format('d/m/Y').' đến '.$to->format('d/m/Y').'.');
        $progress = $this->output->createProgressBar((int) $from->diffInDays($to) + 1);
        $progress->start();

        foreach (CarbonPeriod::create($from, $to) as $date) {
            $dayOffset = (int) $from->diffInDays($date);
            try {
                $daily = DB::transaction(function () use ($date, $dayOffset, $rooms, $roomMap, $roomsByCinema, $movies, $movieMap, $dryRun) {
                    $day = $date->toDateString();
                    $rows = DB::table('showtimes')->whereIn('room_id', $rooms->pluck('id'))
                        ->where('status', 'active')
                        ->whereBetween('start_time', [$day.' 00:00:00', $day.' 23:59:59'])
                        ->orderBy('room_id')->orderBy('start_time')->lockForUpdate()
                        ->get(['id', 'movie_id', 'room_id', 'start_time', 'end_time', 'base_price', 'source']);
                    $ticketed = DB::table('tickets')->whereIn('showtime_id', $rows->pluck('id'))
                        ->distinct()->pluck('showtime_id')->flip();
                    $showsByCinema = $rows->groupBy(fn ($show) => $roomMap[$show->room_id]->cinema_id);
                    $daily = ['reassigned' => 0, 'created' => 0, 'missing' => 0];

                    foreach ($roomsByCinema as $cinemaId => $cinemaRooms) {
                        $shows = ($showsByCinema[$cinemaId] ?? collect())->values()->all();
                        foreach (collect($shows)->groupBy('room_id') as $roomShows) {
                            $ordered = $roomShows->sortBy('start_time')->values();
                            foreach ($ordered as $index => $show) {
                                $next = $ordered->get($index + 1);
                                $previous = $ordered->get($index - 1);
                                $lastEnd = $next ? strtotime($next->start_time) - 900 : strtotime($day.' 23:59:59');
                                $show->available_minutes = (int) floor(($lastEnd - strtotime($show->start_time)) / 60);
                                $show->clear_start = ! $previous || strtotime($previous->end_time) + 900 <= strtotime($show->start_time);
                            }
                        }
                        $counts = [];
                        foreach ($shows as $show) {
                            if ($movieMap->has($show->movie_id)) {
                                $counts[$show->movie_id] = ($counts[$show->movie_id] ?? 0) + 1;
                            }
                        }

                        // Rạp ít phòng xoay vòng phim theo ngày; rạp đủ suất có đủ mọi phim mỗi ngày.
                        $limit = min($movies->count(), max(count($shows), $cinemaRooms->count() * count(self::TIMES)));
                        $targets = array_keys($counts);
                        if (count($targets) < $limit) {
                            $offset = ($dayOffset * max(1, $limit - count($targets))) % $movies->count();
                            for ($i = 0; $i < $movies->count() && count($targets) < $limit; $i++) {
                                $movieId = $movies[($offset + $i) % $movies->count()]->id;
                                if (! in_array($movieId, $targets, true)) $targets[] = $movieId;
                            }
                        }

                        foreach ($targets as $movieId) {
                            if (($counts[$movieId] ?? 0) > 0) continue;
                            $movie = $movieMap[$movieId];
                            $duration = max(30, (int) $movie->duration);
                            $donor = $this->donor($shows, $movie, $duration, $counts, $movieMap, $ticketed, $roomMap);
                            if ($donor) {
                                $end = Carbon::parse($donor->start_time)->addMinutes($duration)->format('Y-m-d H:i:s');
                                if (! $dryRun) {
                                    DB::table('showtimes')->where('id', $donor->id)->update([
                                        'movie_id' => $movieId, 'end_time' => $end, 'updated_at' => now(),
                                    ]);
                                }
                                if ($movieMap->has($donor->movie_id)) $counts[$donor->movie_id]--;
                                $donor->movie_id = $movieId;
                                $donor->end_time = $end;
                                $counts[$movieId] = 1;
                                $daily['reassigned']++;
                                continue;
                            }

                            $slot = $this->freeSlot($shows, $cinemaRooms, $movie, $duration, $day);
                            if (! $slot) {
                                $daily['missing']++;
                                continue;
                            }
                            [$room, $start, $end] = $slot;
                            $attributes = [
                                'movie_id' => $movieId, 'room_id' => $room->id,
                                'start_time' => $start, 'end_time' => $end,
                                'base_price' => match (strtoupper($room->type)) {
                                    'IMAX' => 110000, 'VIP' => 130000, '3D' => 100000, default => 80000,
                                },
                                'status' => 'active', 'source' => 'local_schedule',
                                'created_at' => now(), 'updated_at' => now(),
                            ];
                            $id = $dryRun ? -$daily['created'] - 1 : DB::table('showtimes')->insertGetId($attributes);
                            $shows[] = (object) array_merge(['id' => $id], $attributes);
                            $counts[$movieId] = 1;
                            $daily['created']++;
                        }
                    }
                    return $daily;
                }, 3);
            } catch (Throwable $exception) {
                $progress->finish();
                $this->newLine();
                $this->error($date->toDateString().': '.$exception->getMessage());
                return self::FAILURE;
            }
            foreach ($totals as $key => $value) $totals[$key] += $daily[$key];
            $progress->advance();
        }

        $progress->finish();
        $this->newLine(2);
        $this->info("Đổi phim ở {$totals['reassigned']} suất trống; tạo {$totals['created']} suất mới.");
        if ($totals['missing']) $this->warn("Còn {$totals['missing']} lịch phim/rạp/ngày không đủ chỗ.");
        return $totals['missing'] ? self::FAILURE : self::SUCCESS;
    }

    private function date(string $value): ?Carbon
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
            return $date && $date->format('Y-m-d') === $value ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function donor(array $shows, Movie $movie, int $duration, array $counts, $movieMap, $ticketed, $roomMap): ?object
    {
        $candidates = [];
        foreach ($shows as $show) {
            if ($ticketed->has($show->id) || ! in_array($show->source, [null, 'local_schedule'], true)) continue;
            if ($movieMap->has($show->movie_id) && ($counts[$show->movie_id] ?? 0) <= 1) continue;
            if (! $show->clear_start || $show->available_minutes < $duration) continue;
            $isImaxRoom = strtoupper($roomMap[$show->room_id]->type) === 'IMAX';
            $candidates[] = [
                ($movieMap->has($show->movie_id) ? 2 : 0) + ($movie->is_imax === $isImaxRoom ? 0 : 1),
                $show,
            ];
        }
        usort($candidates, fn ($a, $b) => $a[0] <=> $b[0] ?: $a[1]->id <=> $b[1]->id);
        return $candidates[0][1] ?? null;
    }

    private function freeSlot(array $shows, $rooms, Movie $movie, int $duration, string $day): ?array
    {
        $preferred = $rooms->sortBy(fn ($room) => (strtoupper($room->type) === 'IMAX') === (bool) $movie->is_imax ? 0 : 1);
        foreach ($preferred as $room) {
            foreach (self::TIMES as $clock) {
                $start = Carbon::parse($day.' '.$clock);
                $end = $start->copy()->addMinutes($duration);
                if ($end->toDateString() !== $day) continue;
                $conflict = false;
                foreach ($shows as $show) {
                    if ($show->room_id !== $room->id) continue;
                    if (Carbon::parse($show->start_time)->lt($end->copy()->addMinutes(15))
                        && Carbon::parse($show->end_time)->gt($start->copy()->subMinutes(15))) {
                        $conflict = true;
                        break;
                    }
                }
                if (! $conflict) return [$room, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
            }
        }
        return null;
    }
}
