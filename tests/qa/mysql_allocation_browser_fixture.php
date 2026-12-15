<?php

/** Disposable QA clone only; creates one unallocated mixed payment for browser review. */

use App\Models\{Cinema, FoodItem, FoodOrder, Movie, Order, Payment, Room, Seat, Showtime, Ticket, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (PHP_SAPI !== 'cli' || getenv('TD_QA_ALLOCATION_BROWSER') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
    || getenv('DB_PORT') !== '3318') {
    fwrite(STDERR, "Refusing browser fixture outside the disposable MySQL QA clone.\n");
    exit(2);
}

$token = substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 12);
$cinema = Cinema::create(['name' => 'QA UI phân bổ '.$token,
    'address' => 'QA only', 'city' => 'QA']);
$manager = User::factory()->create(['name' => 'QA Manager Allocation',
    'email' => 'qa-allocation-'.$token.'@example.test',
    'role' => 'manager', 'cinema_id' => $cinema->id]);
$customer = User::factory()->create();
$room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng QA',
    'type' => '2D', 'status' => 'active']);
$movie = Movie::create(['title' => 'Phim QA phân bổ '.$token,
    'duration' => 90, 'status' => 'now_showing']);
$showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
    'start_time' => now()->addDays(3), 'end_time' => now()->addDays(3)->addHours(2),
    'base_price' => '80000.00', 'status' => 'active']);
$seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'Z',
    'seat_number' => 1, 'seat_type' => 'normal', 'status' => 1]);
$order = Order::create(['cinema_id' => $cinema->id, 'user_id' => $customer->id,
    'source' => 'online', 'status' => 'paid', 'total_amount' => '120000.00']);
$ticket = Ticket::create(['order_id' => $order->id, 'user_id' => $customer->id,
    'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
    'price' => '80000.00', 'status' => 'confirmed', 'booked_at' => now()]);
$food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
    'user_id' => $customer->id, 'total_price' => '40000.00',
    'status' => 'completed', 'pickup_code' => 'QA-FOOD-'.$token]);
$item = FoodItem::create(['name' => 'Combo QA '.$token,
    'price' => '40000.00', 'status' => 'available']);
$food->items()->create(['food_item_id' => $item->id, 'quantity' => 1,
    'price' => '40000.00', 'fulfilled_quantity' => 0]);
$payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
    'amount' => '120000.00', 'method' => 'bank_transfer', 'status' => 'paid',
    'paid_at' => now()]);

echo json_encode(['database' => $database, 'cinema_id' => $cinema->id,
    'manager_email' => $manager->email, 'payment_id' => $payment->id,
    'ticket_id' => $ticket->id, 'food_order_id' => $food->id,
    'expected_ticket_amount' => '80000.00', 'expected_food_amount' => '40000.00'],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
