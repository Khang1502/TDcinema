<?php

namespace App\Services;

use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TicketExpiryService
{
    public function expireOverdue(?int $ticketId = null, ?int $userId = null, ?int $cinemaId = null): int
    {
        if ($ticketId !== null && ! Ticket::query()->whereKey($ticketId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->whereHas('showtime', fn ($query) => $query->where('status', 'active')
                ->where('end_time', '<=', now()))->exists()) {
            return 0;
        }

        $overdue = Ticket::query()
            ->whereIn('status', ['pending', 'confirmed'])
            ->whereHas('showtime', fn ($query) => $query->where('status', 'active')->where('end_time', '<=', now()))
            ->when($ticketId, fn ($query) => $query->whereKey($ticketId))
            ->when($userId, fn ($query) => $query->where('user_id', $userId))
            ->when($cinemaId, fn ($query) => $query->whereHas('showtime.room', fn ($room) => $room->where('cinema_id', $cinemaId)));

        $noShows = $this->supportsNoShowStatus()
            ? (clone $overdue)->wherePaidCapture()
                ->update(['status' => 'no_show', 'active_claim' => 1, 'cancellation_reason' => Ticket::EXPIRED_REASON])
            : 0;

        $cancelled = $overdue
            ->whereNoPaidCapture()
            ->update(['status' => 'cancelled', 'active_claim' => null, 'cancellation_reason' => Ticket::EXPIRED_REASON]);

        return $noShows + $cancelled;
    }

    public function supportsNoShowStatus(): bool
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return true;
        }

        return str_contains(Schema::getColumnType('tickets', 'status', true), "'no_show'");
    }
}
