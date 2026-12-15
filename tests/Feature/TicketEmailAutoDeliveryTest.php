<?php

namespace Tests\Feature;

use App\Mail\TicketConfirmationMail;
use App\Models\Cinema;
use App\Models\CashierShift;
use App\Models\Movie;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\User;
use App\Payments\OnlineCheckoutRequest;
use App\Services\BookingHoldService;
use App\Services\OnlineOrderFinalizer;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketEmailAutoDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function checkout(): OnlineCheckoutRequest
    {
        Cache::flush();
        $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'Rạp Mail Auto', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D']);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1,
            'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim Mail Auto', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 100000, 'status' => 'active']);
        $hold = app(BookingHoldService::class)->start($user->id, $showtime->id, collect(['A1']));

        return new OnlineCheckoutRequest($user->id, $showtime->id, ['A1'], [], null,
            100000, 'mail-auto-test-1', 'vnpay', $hold['token'], $hold['expires_at']);
    }

    public function test_new_paid_order_sends_once_after_outer_commit_and_retry_does_not_resend(): void
    {
        Mail::fake();
        $checkout = $this->checkout();
        $service = app(OnlineOrderFinalizer::class);

        $first = DB::transaction(function () use ($service, $checkout) {
            $order = $service->finalize($checkout);
            Mail::assertNothingSent();

            return $order;
        });
        Mail::assertSent(TicketConfirmationMail::class, 1);

        $again = $service->finalize($checkout);
        $this->assertSame($first->id, $again->id);
        Mail::assertSent(TicketConfirmationMail::class, 1);
    }

    public function test_mail_transport_failure_does_not_undo_paid_order(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('mail transport down'));
        $checkout = $this->checkout();

        $order = app(OnlineOrderFinalizer::class)->finalize($checkout);

        $this->assertSame('paid', $order->status);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_counter_member_gets_one_confirmation_but_guest_does_not(): void
    {
        Mail::fake();
        $cinema = Cinema::create(['name' => 'Rạp Mail Quầy', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D']);
        $seats = collect([1, 2])->map(fn ($number) => Seat::create([
            'room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number,
            'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1,
        ]));
        $movie = Movie::create(['title' => 'Phim Mail Quầy', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 70000, 'status' => 'active']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $member = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 0, 'opened_at' => now()]);
        PaymentMethod::firstOrCreate(['code' => 'cash'], ['name' => 'Tiền mặt',
            'is_online' => false, 'is_enabled' => true]);
        $this->actingAs($staff);

        $memberPayload = ['showtime_id' => $showtime->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id,
            'payment_method' => 'cash', 'cash_received' => 100000,
            'sale_token' => (string) Str::uuid()];
        $this->post(route('admin.tickets.store'), $memberPayload)->assertSessionHasNoErrors();
        Mail::assertSent(TicketConfirmationMail::class, 1);

        $this->post(route('admin.tickets.store'), $memberPayload)->assertSessionHasNoErrors();
        Mail::assertSent(TicketConfirmationMail::class, 1);

        $this->post(route('admin.tickets.store'), ['showtime_id' => $showtime->id,
            'seat_ids' => [$seats[1]->id], 'customer_type' => 'guest',
            'payment_method' => 'cash', 'cash_received' => 100000,
            'sale_token' => (string) Str::uuid()])->assertSessionHasNoErrors();
        Mail::assertSent(TicketConfirmationMail::class, 1);
    }
}
