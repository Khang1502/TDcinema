<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\Movie;
use App\Models\PaymentAttempt;
use App\Models\PaymentMethod;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class VnPayCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function booking(): Showtime
    {
        Cache::flush();
        config()->set('payments.demo_enabled', false);
        config()->set('payments.vnpay.checkout_enabled', true);
        config()->set('payments.vnpay.merchant_code', 'TESTCODE');
        config()->set('payments.vnpay.hash_secret', 'qa-only-secret');
        config()->set('payments.vnpay.payment_url', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html');
        config()->set('app.url', 'https://cinema.example');
        PaymentMethod::where('code', 'vnpay')->firstOrFail()->update(['is_enabled' => true]);

        $cinema = Cinema::create(['name' => 'TD QA', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 1]);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1,
            'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim QA', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 50000, 'status' => 'active']);
        $this->actingAs(User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]));
        $this->postJson(route('booking.hold', $showtime), ['seats' => ['A1']])->assertOk();

        return $showtime;
    }

    public function test_configured_vnpay_redirects_to_provider_with_one_unpaid_attempt(): void
    {
        $showtime = $this->booking();
        $this->get(route('booking.payment', $showtime))->assertOk()
            ->assertSee('value="vnpay"', false)
            ->assertDontSee('value="onepay"', false);

        $response = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 50000,
        ])->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $attempt = PaymentAttempt::sole();
        $this->assertSame($attempt->reference, $query['vnp_TxnRef']);
        $this->assertSame('5000000', $query['vnp_Amount']);
        $this->assertSame('https://cinema.example/booking/payment/vnpay/return', $query['vnp_ReturnUrl']);
        $this->assertSame('pending', $attempt->status);
        $this->assertSame(['A1'], $attempt->seat_codes);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);

        $retry = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 50000,
        ])->assertRedirect();
        parse_str((string) parse_url($retry->headers->get('Location'), PHP_URL_QUERY), $retryQuery);
        $this->assertSame($attempt->reference, $retryQuery['vnp_TxnRef']);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_changed_combo_price_is_rejected_before_opening_real_payment(): void
    {
        $showtime = $this->booking();
        $combo = FoodItem::create(['name' => 'QA Combo', 'price' => 20000, 'status' => 'available']);
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))->assertOk();
        $combo->update(['price' => 25000]);

        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 70000,
        ])->assertRedirect(route('booking.payment', $showtime))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_fractional_combo_price_quotes_the_same_whole_vnd_as_the_server(): void
    {
        $showtime = $this->booking();
        $combo = FoodItem::create(['name' => 'QA fractional combo', 'price' => '20000.50', 'status' => 'available']);

        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))
            ->assertOk()->assertSee('id="payQuotedAmount" value="70001"', false);
        $response = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 70001,
        ])->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('7000100', $query['vnp_Amount']);
        $this->assertSame(70001, PaymentAttempt::sole()->amount_vnd);
    }

    public function test_already_sold_seat_cannot_start_another_provider_charge(): void
    {
        $showtime = $this->booking();
        $seat = Seat::where('room_id', $showtime->room_id)->firstOrFail();
        Ticket::create(['user_id' => auth()->id(), 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 50000, 'qr_code' => 'QA-SOLD',
            'status' => 'confirmed', 'booked_at' => now()]);

        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 50000,
        ])->assertRedirect(route('booking.payment', $showtime))->assertSessionHas('error');
        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_started_showtime_cannot_start_a_provider_charge(): void
    {
        $showtime = $this->booking();
        $showtime->update(['start_time' => now()->subMinute(), 'end_time' => now()->addHour()]);

        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 50000,
        ])->assertRedirect(route('booking.payment', $showtime))->assertSessionHas('error');
        $this->assertDatabaseCount('payment_attempts', 0);
    }

    private function pendingAttempt(): PaymentAttempt
    {
        $showtime = $this->booking();
        $this->get(route('booking.payment', $showtime))->assertOk();
        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'vnpay', 'quoted_amount' => 50000,
        ])->assertRedirect();

        return PaymentAttempt::sole();
    }

    public function test_browser_return_cannot_turn_an_unverified_attempt_into_a_ticket(): void
    {
        $attempt = $this->pendingAttempt();
        $this->get('/booking/payment/vnpay/return?vnp_TxnRef='.$attempt->reference.'&vnp_ResponseCode=00')
            ->assertOk()->assertSee('Đang xác minh thanh toán')
            ->assertDontSee('Xem vé của tôi');

        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);

        $this->actingAs(User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]));
        $this->get('/booking/payment/vnpay/return?vnp_TxnRef='.$attempt->reference)->assertNotFound();
    }

    public function test_verified_ipn_then_browser_return_shows_a_real_order(): void
    {
        $attempt = $this->pendingAttempt();
        $fields = [
            'vnp_TmnCode' => 'TESTCODE', 'vnp_Amount' => '5000000',
            'vnp_CurrCode' => 'VND', 'vnp_TxnRef' => $attempt->reference,
            'vnp_TransactionNo' => '123456789', 'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'TD Cinema QA',
        ];
        ksort($fields);
        $fields['vnp_SecureHash'] = hash_hmac('sha512',
            http_build_query($fields, '', '&', PHP_QUERY_RFC1738), 'qa-only-secret');
        $this->getJson(route('booking.payment.vnpay.ipn', $fields))
            ->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('finalized', $attempt->fresh()->status);

        $this->get('/booking/payment/vnpay/return?vnp_TxnRef='.$attempt->reference)
            ->assertOk()->assertSee('Thanh toán đã xác nhận')
            ->assertSee(route('customer.tickets'), false);
        $this->assertDatabaseCount('tickets', 1);
    }
}
