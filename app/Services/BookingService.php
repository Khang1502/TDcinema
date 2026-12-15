<?php

namespace App\Services;

use App\Models\Showtime;
use App\Models\Seat;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BookingService
{
    public function __construct(private readonly TicketPricingService $pricing)
    {
    }

    public function parseSeatCodes(?string $seatParam): Collection
    {
        return collect(explode(',', (string) $seatParam))
            ->map(fn ($s) => trim($s))
            ->filter()
            ->values();
    }

    public function areSameSeatCodes(Collection $left, Collection $right): bool
    {
        return $left->sort()->values()->all() === $right->sort()->values()->all();
    }

    public function calculateTicketTotal(Showtime $showtime, Collection $seatCodes, ?User $customer = null): float
    {
        if ($seatCodes->isEmpty()) {
            return 0.0;
        }

        $seats = Seat::where('room_id', $showtime->room_id)
            ->whereIn(DB::raw("CONCAT(seat_row, seat_number)"), $seatCodes->all())
            ->get()->keyBy(fn ($seat) => $seat->seat_row.$seat->seat_number);

        return (float) $seatCodes->sum(function ($code) use ($seats, $showtime, $customer) {
            $seat = $seats->get($code);
            return $seat ? (int) round($this->pricing->quote($showtime, $seat, $customer)['final_price'] / 100) : 0;
        });
    }
}
