<?php

/**
 * Authenticated HTTP check-in race on a disposable MySQL QA server only.
 * TD_QA_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_PORT=3318 php tests/qa/mysql_ticket_http_race.php
 */

if (PHP_SAPI !== 'cli' || getenv('TD_QA_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing ticket HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\{Cinema, Movie, Order, Payment, Room, Seat, Showtime, Ticket, TicketCheckin, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = qaMysqlDatabaseOrRefuse();

function qaRaceHttpCheckin(Showtime $showtime, array $sessions,
    int $ticketId, string $selection): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($sessions as $port => [$handle, $token]) {
        $form = ['_token' => $token, 'selection' => $selection];
        if ($selection === 'selected') $form['ticket_ids'] = [$ticketId];
        curl_setopt_array($handle, [
            CURLOPT_URL => 'http://127.0.0.1:'.$port.'/admin/tickets/'.$ticketId.'/booking-checkin',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_HTTPHEADER => ['Accept: application/json',
                'Referer: http://127.0.0.1:'.$port.'/admin/tickets/'.$ticketId],
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$port] = $handle;
    }

    DB::beginTransaction();
    try {
        Showtime::whereKey($showtime->id)->lockForUpdate()->firstOrFail();
        $deadline = microtime(true) + 5;
        $waiters = 0;
        do {
            curl_multi_exec($multi, $running);
            if ($running < 2) throw new RuntimeException('HTTP requests finished before showtime lock was released.');
            $waiters = qaLockWaiters(DB::connection()->getDatabaseName(), 'showtimes', $showtime->id);
            if ($waiters >= 2) break;
            curl_multi_select($multi, 0.1);
        } while (microtime(true) < $deadline);
        if ($waiters < 2) throw new RuntimeException('Both HTTP requests did not wait on the showtime row.');
    } finally {
        DB::commit();
    }

    try {
        $deadline = microtime(true) + 20;
        do {
            curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 0.2);
        } while ($running && microtime(true) < $deadline);
        if ($running) throw new RuntimeException('HTTP check-in race timed out.');

        $statuses = [];
        foreach ($handles as $port => $handle) {
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $body = (string) curl_multi_getcontent($handle);
            if ($status === 422) {
                $error = json_decode($body, true);
                $message = (string) ($error['message'] ?? '');
                if (! preg_match('/(đã check-in|không còn ghế|Lượt đặt không còn)/u', $message)
                    || ! array_intersect(['ticket_ids', 'status'], array_keys($error['errors'] ?? []))) {
                    throw new RuntimeException('HTTP 422 was not a check-in business rejection: '.$message);
                }
            }
            $statuses[] = $status;
        }
        sort($statuses);
        if ($statuses !== [302, 422]) {
            throw new RuntimeException('Expected one success and one business rejection; got '.json_encode($statuses));
        }

        return ['statuses' => $statuses, 'lock_waiters' => $waiters];
    } finally {
        foreach ($handles as $handle) curl_multi_remove_handle($multi, $handle);
        curl_multi_close($multi);
    }
}

$servers = [];
$sessions = [];
$exitCode = 0;
try {
    $token = substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 16);
    $cinema = Cinema::create(['name' => 'QA HTTP ticket '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'QA HTTP '.$token,
        'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA HTTP ticket '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
        'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    $buyer = User::factory()->create(['role' => 'customer']);
    $remoteCinema = Cinema::create(['name' => 'QA HTTP remote '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $remoteRoom = Room::create(['cinema_id' => $remoteCinema->id,
        'name' => 'QA remote '.$token, 'type' => '2D', 'status' => 'active']);
    $remoteShowtime = Showtime::create(['movie_id' => $movie->id,
        'room_id' => $remoteRoom->id, 'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(3)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    $remoteSeat = Seat::create(['room_id' => $remoteRoom->id,
        'seat_row' => 'Q', 'seat_number' => 1]);
    $remoteTicket = Ticket::create(['user_id' => $buyer->id,
        'showtime_id' => $remoteShowtime->id, 'seat_id' => $remoteSeat->id,
        'price' => '80000.00', 'status' => 'confirmed', 'booked_at' => now()]);
    $password = bin2hex(random_bytes(16));
    $staff = [];
    foreach ([8783, 8784] as $port) {
        $staff[$port] = User::factory()->create(['role' => 'staff',
            'cinema_id' => $cinema->id, 'password' => Hash::make($password)]);
    }
    $servers = qaStartServers([8783, 8784], $database);
    qaWaitForServers($servers);

    $results = [];
    foreach (['selected' => 1, 'all' => 2] as $selection => $seatCount) {
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => (string) (80000 * $seatCount).'.00']);
        $tickets = collect(range(1, $seatCount))->map(function ($number) use ($room, $showtime, $order, $buyer) {
            $seat = Seat::create(['room_id' => $room->id,
                'seat_row' => $number === 1 ? 'H' : 'J', 'seat_number' => $order->id]);
            $ticket = Ticket::create(['order_id' => $order->id, 'user_id' => $buyer->id,
                'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
                'price' => '80000.00', 'status' => 'confirmed',
                'qr_code' => $order->qr_token, 'booked_at' => now()]);
            Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'amount' => '80000.00', 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

            return $ticket;
        });
        foreach ($staff as $port => $user) {
            $sessions[$port] = qaSession('http://127.0.0.1:'.$port,
                $user->email, $password,
                '/admin/tickets/'.$tickets->first()->id, 'ticket-checkin-title');
            [$remoteStatus] = qaHttp($sessions[$port][0],
                'http://127.0.0.1:'.$port.'/admin/tickets/'.$remoteTicket->id);
            if ($remoteStatus !== 403) {
                throw new RuntimeException('Staff from another cinema was not denied over HTTP: '.$remoteStatus);
            }
        }
        $race = qaRaceHttpCheckin($showtime, $sessions, $tickets->first()->id, $selection);
        $ids = $tickets->pluck('id');
        $ledger = TicketCheckin::whereIn('ticket_id', $ids)->get();
        if ($ledger->count() !== $seatCount || $ledger->pluck('ticket_id')->unique()->count() !== $seatCount
            || Ticket::whereIn('id', $ids)->where('status', 'used')->count() !== $seatCount) {
            throw new RuntimeException('HTTP race left inconsistent check-in ledger for '.$selection.'.');
        }
        if ($selection === 'selected') {
            [$withoutCsrf] = qaHttp($sessions[8783][0],
                'http://127.0.0.1:8783/admin/tickets/'.$tickets->first()->id.'/booking-checkin',
                'POST', ['selection' => 'all'], ['Accept: application/json']);
            if ($withoutCsrf !== 419) {
                throw new RuntimeException('Authenticated POST without CSRF was not rejected: '.$withoutCsrf);
            }
        }
        $results[$selection] = ['order_id' => $order->id, 'seats' => $seatCount,
            'http_statuses' => $race['statuses'], 'lock_waiters' => $race['lock_waiters'],
            'checkin_rows' => $ledger->count()];
        foreach ($sessions as [$handle]) curl_close($handle);
        $sessions = [];
    }
    echo json_encode(['database' => $database, 'server_ports' => [8783, 8784],
        'remote_cinema_http' => 403, 'post_without_csrf_http' => 419,
        'cases' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA HTTP ticket race failed: '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    foreach ($sessions as [$handle]) curl_close($handle);
    foreach ($servers as $server) if ($server->isRunning()) $server->stop(1);
}
exit($exitCode);
