<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Models\Ticket;
use App\Services\TicketExpiryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function dashboard(Request $request, TicketExpiryService $expiry): View
    {
        $user = $request->user();
        $expiry->expireOverdue(userId: $user->id);
        $paidTickets = Ticket::where('user_id', $user->id)->wherePaidCapture();
        $nextTicket = (clone $paidTickets)->with(['showtime.movie', 'showtime.room.cinema', 'seat'])
            ->where('tickets.status', 'confirmed')
            ->whereHas('showtime', fn ($query) => $query->where('status', 'active')
                ->where('start_time', '>', now()))
            ->join('showtimes', 'showtimes.id', '=', 'tickets.showtime_id')
            ->orderBy('showtimes.start_time')->orderBy('tickets.id')
            ->select('tickets.*')->first();

        return view('customer.dashboard.index', [
            'ticketCount' => (clone $paidTickets)->count(),
            'nextTicket' => $nextTicket,
            'giftCount' => Promotion::available()->eligibleFor($user)
                ->where('is_member_gift', true)->count(),
        ]);
    }

    public function notifications(Request $request, TicketExpiryService $expiry): View
    {
        $expiry->expireOverdue(userId: $request->user()->id);
        $now = now();
        $upcomingTickets = Ticket::with(['showtime.movie', 'showtime.room.cinema', 'seat'])
            ->where('user_id', $request->user()->id)
            ->whereHas('showtime', fn ($query) => $query
                ->where('start_time', '>', $now)
                ->where('start_time', '<=', $now->copy()->addHours(2)))
            ->whereNotIn('status', ['cancelled'])
            ->latest('booked_at')
            ->take(6)
            ->get();
        $expiredTickets = Ticket::with(['showtime.movie', 'showtime.room.cinema', 'seat'])
            ->where('user_id', $request->user()->id)
            ->where(function ($query) {
                $query->where('status', 'no_show')
                    ->orWhere(fn ($cancelled) => $cancelled->where('status', 'cancelled')
                        ->where('cancellation_reason', Ticket::EXPIRED_REASON));
            })
            ->whereHas('showtime', fn ($query) => $query->where('end_time', '<=', $now))
            ->orderByDesc('updated_at')->orderByDesc('id')->take(20)->get();

        return view('customer.account.section', [
            'section' => 'notifications',
            'upcomingTickets' => $upcomingTickets,
            'expiredTickets' => $expiredTickets,
            'readAt' => session('account.notifications_read_at'),
        ]);
    }

    public function markNotificationsRead(): RedirectResponse
    {
        session()->put('account.notifications_read_at', now()->toIso8601String());

        return redirect()->route('customer.notifications')
            ->with('status', 'notifications-read');
    }

    public function gifts(): View
    {
        $promotions = Promotion::available()->eligibleFor(auth()->user())
            ->where('is_member_gift', true)
            ->orderBy('sort_order')
            ->orderBy('end_date')
            ->get();

        return view('customer.account.section', [
            'section' => 'gifts',
            'promotions' => $promotions,
        ]);
    }

    public function policy(Request $request, \App\Services\MembershipService $membership): View
    {
        return view('frontend.membership', $membership->pageData($request->user()));
    }
}
