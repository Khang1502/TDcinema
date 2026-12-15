<?php

namespace App\Services;

use App\Models\Room;
use App\Models\Seat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class RoomSeatSyncService
{
    public function sync(Room $room, int $previousCapacity = 0): void
    {
        $capacity = (int) $room->total_seats;
        DB::transaction(function () use ($room, $capacity, $previousCapacity) {
            Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $seats = Seat::where('room_id', $room->id)->lockForUpdate()->get()
                ->keyBy(fn (Seat $seat) => $seat->seat_row.':'.$seat->seat_number);
            $target = [];
            for ($index = 0; $index < $capacity; $index++) {
                $row = chr(65 + intdiv($index, 10));
                $number = $index % 10 + 1;
                $code = $row.':'.$number;
                $target[$code] = true;
            }
            $outside = $seats->filter(fn (Seat $seat, string $code) => ! isset($target[$code]));
            foreach ($outside as $seat) {
                if ($seat->tickets()->where('status', '!=', 'cancelled')
                    ->whereHas('showtime', fn ($query) => $query->where('status', 'active')->where('end_time', '>', now()))->exists()) {
                    throw ValidationException::withMessages(['total_seats' => 'Không thể bỏ ghế đã bán cho suất chiếu sắp tới.']);
                }
            }
            if ($outside->isNotEmpty()) {
                foreach ($room->showtimes()->where('status', 'active')->where('end_time', '>', now())->select('id')->cursor() as $showtime) {
                    $keys = $outside->map(fn (Seat $seat) => "booking-hold:{$showtime->id}:".strtoupper($seat->seat_row.$seat->seat_number));
                    foreach ($keys->chunk(100) as $chunk) {
                        foreach (Cache::many($chunk->values()->all()) as $hold) {
                            if (is_array($hold) && (int) ($hold['expires_at'] ?? 0) > now()->timestamp) {
                                throw ValidationException::withMessages(['total_seats' => 'Không thể bỏ ghế đang được khách giữ online.']);
                            }
                        }
                    }
                }
            }
            for ($index = 0; $index < $capacity; $index++) {
                $row = chr(65 + intdiv($index, 10));
                $number = $index % 10 + 1;
                $code = $row.':'.$number;
                $existing = $seats->get($code);
                if ($existing) {
                    // Re-enable only positions that were outside the previous capacity.
                    if ($index >= $previousCapacity && (int) $existing->status === 0) {
                        $existing->update(['status' => 1]);
                    }
                    continue;
                }
                Seat::create(['room_id' => $room->id, 'seat_row' => $row,
                    'seat_number' => $number, 'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
            }
            // Historical tickets may reference these IDs; retain the rows and hide them from new sales.
            foreach ($seats as $code => $seat) {
                if (! isset($target[$code]) && (int) $seat->status !== 0) $seat->update(['status' => 0]);
            }
        });
    }
}
