<?php

/**
 * Isolated MySQL QA only. Runs two workers against the same paid booking.
 * TD_QA_TICKET_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_PORT=3318 php tests/qa/mysql_ticket_checkin_race.php
 */

use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\RefundController;
use App\Models\{Cinema, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, TicketCheckin, User};
use App\Services\MembershipService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (PHP_SAPI !== 'cli' || getenv('TD_QA_TICKET_RACE') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
    || (string) DB::connection()->getConfig('port') !== '3318'
    || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "Refusing ticket race test outside the isolated MySQL QA database.\n");
    exit(2);
}

function checkinQaBooking(int $ticketId, int $actorId, string $selection): void
{
    $actor = User::findOrFail($actorId);
    $ticket = Ticket::findOrFail($ticketId);
    $payload = ['selection' => $selection];
    if ($selection === 'selected') $payload['ticket_ids'] = [$ticketId];
    $request = Request::create('/admin/tickets/'.$ticketId.'/booking-checkin', 'POST', $payload);
    $request->setUserResolver(fn () => $actor);
    app(TicketController::class)->checkinBooking($request, $ticket);
}

function approveQaRefund(int $refundId, int $actorId): void
{
    $request = Request::create('/admin/refunds/'.$refundId.'/approve', 'POST');
    $request->setUserResolver(fn () => User::findOrFail($actorId));
    app(RefundController::class)->approve($request, RefundRequest::findOrFail($refundId),
        app(MembershipService::class));
}

if (($argv[1] ?? '') === 'worker') {
    [$mode, $ticketId, $actorId, $selection, $barrier] = array_slice($argv, 2) + array_fill(0, 5, '');
    $started = microtime(true);
    try {
        if ($mode === 'hold') {
            DB::transaction(function () use ($ticketId, $actorId, $selection, $barrier) {
                $showtimeId = Ticket::findOrFail((int) $ticketId)->showtime_id;
                Showtime::whereKey($showtimeId)->lockForUpdate()->firstOrFail();
                file_put_contents($barrier, 'locked');
                usleep(2000000);
                checkinQaBooking((int) $ticketId, (int) $actorId, $selection);
            }, 1);
        } elseif ($mode === 'contend') {
            checkinQaBooking((int) $ticketId, (int) $actorId, $selection);
        } else {
            throw new RuntimeException('Unknown ticket race worker mode.');
        }
        $status = 'success';
        $exit = 0;
    } catch (ValidationException) {
        $status = 'rejected';
        $exit = 3;
    } catch (Throwable $error) {
        $status = 'error:'.get_class($error).':'.$error->getMessage();
        $exit = 1;
    }
    echo json_encode(['status' => $status,
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000)]).PHP_EOL;
    exit($exit);
}

if (($argv[1] ?? '') === 'refund-worker') {
    [$mode, $ticketId, $refundId, $checkinActorId, $refundActorId, $barrier] =
        array_slice($argv, 2) + array_fill(0, 6, '');
    $started = microtime(true);
    try {
        if ($mode === 'hold-refund') {
            DB::transaction(function () use ($refundId, $refundActorId, $barrier) {
                $refund = RefundRequest::findOrFail((int) $refundId);
                DB::table('cinemas')->where('id', $refund->cinema_id)
                    ->update(['address' => 'QA refund race lock marker']);
                Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
                file_put_contents($barrier, 'locked');
                usleep(2000000);
                approveQaRefund((int) $refundId, (int) $refundActorId);
            }, 1);
        } elseif ($mode === 'contend-checkin') {
            checkinQaBooking((int) $ticketId, (int) $checkinActorId, 'selected');
        } else {
            throw new RuntimeException('Unknown refund race worker mode.');
        }
        $status = 'success';
        $exit = 0;
    } catch (ValidationException) {
        $status = 'rejected';
        $exit = 3;
    } catch (Throwable $error) {
        $status = 'error:'.get_class($error).':'.$error->getMessage();
        $exit = 1;
    }
    echo json_encode(['status' => $status,
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000)]).PHP_EOL;
    exit($exit);
}

function runQaTicketRace(string $selection, int $ticketId, int $actorId, string $token): array
{
    $barrier = base_path('storage/app/qa/ticket-race-'.$token.'-'.$selection);
    if (file_exists($barrier)) throw new RuntimeException('QA ticket race barrier already exists.');
    $env = ['TD_QA_TICKET_RACE' => '1', 'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => DB::connection()->getDatabaseName(), 'DB_PORT' => '3318'];
    $make = fn ($mode) => new Process([PHP_BINARY, __FILE__, 'worker', $mode,
        (string) $ticketId, (string) $actorId, $selection, $barrier], base_path(), $env);
    $holder = $make('hold');
    $contender = $make('contend');
    $holder->setTimeout(20);
    $contender->setTimeout(20);

    try {
        $holder->start();
        $deadline = microtime(true) + 7;
        while (! file_exists($barrier) && microtime(true) < $deadline && $holder->isRunning()) usleep(20000);
        if (! file_exists($barrier)) {
            throw new RuntimeException('Holder did not acquire showtime lock: '.$holder->getErrorOutput());
        }
        $contender->start();
        $holder->wait();
        $contender->wait();
        $first = json_decode(trim($holder->getOutput()), true);
        $second = json_decode(trim($contender->getOutput()), true);
        if (($first['status'] ?? null) !== 'success' || ($second['status'] ?? null) !== 'rejected'
            || ($second['elapsed_ms'] ?? 0) < 400) {
            throw new RuntimeException('Unexpected ticket race outcome: '.json_encode([$first, $second,
                $holder->getErrorOutput(), $contender->getErrorOutput()]));
        }

        return [$first, $second];
    } finally {
        if ($holder->isRunning()) $holder->stop(1);
        if ($contender->isRunning()) $contender->stop(1);
        if (file_exists($barrier)) unlink($barrier);
    }
}

function runQaRefundCheckinRace(int $ticketId, int $refundId, int $checkinActorId,
    int $refundActorId, string $token): array
{
    $barrier = base_path('storage/app/qa/ticket-refund-race-'.$token);
    if (file_exists($barrier)) throw new RuntimeException('QA refund race barrier already exists.');
    $env = ['TD_QA_TICKET_RACE' => '1', 'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => DB::connection()->getDatabaseName(), 'DB_PORT' => '3318'];
    $make = fn ($mode) => new Process([PHP_BINARY, __FILE__, 'refund-worker', $mode,
        (string) $ticketId, (string) $refundId, (string) $checkinActorId,
        (string) $refundActorId, $barrier], base_path(), $env);
    $holder = $make('hold-refund');
    $contender = $make('contend-checkin');
    $holder->setTimeout(20);
    $contender->setTimeout(20);

    try {
        $holder->start();
        $deadline = microtime(true) + 7;
        while (! file_exists($barrier) && microtime(true) < $deadline && $holder->isRunning()) usleep(20000);
        if (! file_exists($barrier)) {
            throw new RuntimeException('Refund worker did not acquire payment lock: '.$holder->getErrorOutput());
        }
        $contender->start();
        $holder->wait();
        $contender->wait();
        $first = json_decode(trim($holder->getOutput()), true);
        $second = json_decode(trim($contender->getOutput()), true);
        if (($first['status'] ?? null) !== 'success' || ($second['status'] ?? null) !== 'rejected'
            || ($second['elapsed_ms'] ?? 0) < 400) {
            throw new RuntimeException('Unexpected refund/check-in race outcome: '.json_encode([$first, $second,
                $holder->getErrorOutput(), $contender->getErrorOutput()]));
        }

        return [$first, $second];
    } finally {
        if ($holder->isRunning()) $holder->stop(1);
        if ($contender->isRunning()) $contender->stop(1);
        if (file_exists($barrier)) unlink($barrier);
    }
}

try {
    $token = substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 16);
    $cinema = Cinema::create(['name' => 'QA ticket race '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'QA room '.$token,
        'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA ticket race '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
        'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    $actor = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
    $buyer = User::factory()->create(['role' => 'customer']);
    $results = [];

    foreach (['selected' => 1, 'all' => 2] as $selection => $seatCount) {
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => (string) (80000 * $seatCount).'.00']);
        $tickets = collect(range(1, $seatCount))->map(function ($number) use ($room, $showtime, $order, $buyer) {
            $seat = Seat::create(['room_id' => $room->id,
                'seat_row' => $number === 1 ? 'A' : 'B',
                'seat_number' => $order->id]);
            $ticket = Ticket::create(['order_id' => $order->id, 'user_id' => $buyer->id,
                'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
                'price' => '80000.00', 'status' => 'confirmed',
                'qr_code' => $order->qr_token, 'booked_at' => now()]);
            Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'amount' => '80000.00', 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

            return $ticket;
        });

        $race = runQaTicketRace($selection, $tickets->first()->id, $actor->id, $token);
        $ids = $tickets->pluck('id');
        $ledger = TicketCheckin::whereIn('ticket_id', $ids)->get();
        if ($ledger->count() !== $seatCount || $ledger->pluck('ticket_id')->unique()->count() !== $seatCount
            || Ticket::whereIn('id', $ids)->where('status', 'used')->count() !== $seatCount) {
            throw new RuntimeException('Ticket status or check-in ledger inconsistent for '.$selection.'.');
        }
        $results[$selection] = ['order_id' => $order->id, 'tickets' => $seatCount,
            'workers' => $race, 'checkin_rows' => $ledger->count()];
    }

    $refundActor = User::factory()->create(['role' => 'admin']);
    $refundOrder = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
        'status' => 'paid', 'total_amount' => '80000.00']);
    $refundSeat = Seat::create(['room_id' => $room->id, 'seat_row' => 'C',
        'seat_number' => $refundOrder->id]);
    $refundTicket = Ticket::create(['order_id' => $refundOrder->id, 'user_id' => $buyer->id,
        'showtime_id' => $showtime->id, 'seat_id' => $refundSeat->id,
        'price' => '80000.00', 'status' => 'confirmed',
        'qr_code' => $refundOrder->qr_token, 'booked_at' => now()]);
    $refundPayment = Payment::create(['order_id' => $refundOrder->id,
        'ticket_id' => $refundTicket->id, 'amount' => '80000.00',
        'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
    $refund = RefundRequest::create(['order_id' => $refundOrder->id,
        'ticket_id' => $refundTicket->id, 'payment_id' => $refundPayment->id,
        'cinema_id' => $cinema->id, 'requested_by' => $refundActor->id,
        'amount' => '80000.00', 'status' => 'pending', 'reason' => 'QA race check-in và duyệt hoàn']);
    $race = runQaRefundCheckinRace($refundTicket->id, $refund->id,
        $actor->id, $refundActor->id, $token);
    if ($refundTicket->fresh()->status !== 'cancelled'
        || $refund->fresh()->status !== 'approved'
        || TicketCheckin::where('ticket_id', $refundTicket->id)->exists()) {
        throw new RuntimeException('Refund/check-in race left inconsistent ticket or refund status.');
    }
    $results['refund_vs_checkin'] = ['ticket_id' => $refundTicket->id,
        'workers' => $race, 'checkin_rows' => 0, 'refund_status' => $refund->fresh()->status];

    echo json_encode(['database' => $database, 'cinema_id' => $cinema->id,
        'cases' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'QA ticket race failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}
