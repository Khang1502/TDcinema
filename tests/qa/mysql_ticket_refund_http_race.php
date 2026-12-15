<?php

/**
 * Authenticated check-in versus refund approval on isolated MySQL QA only.
 * TD_QA_TICKET_REFUND_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_HOST=127.0.0.1 DB_PORT=3318 php tests/qa/mysql_ticket_refund_http_race.php
 */
if (PHP_SAPI !== 'cli' || getenv('TD_QA_TICKET_REFUND_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing ticket/refund HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\TicketCheckin;
use App\Models\User;
use App\Support\MoneyAmount;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = qaMysqlDatabaseOrRefuse();

function qaRefundTicketFixture(Cinema $cinema, Room $room, Showtime $showtime,
    User $buyer, User $admin, string $row): array
{
    $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
        'status' => 'paid', 'total_amount' => '80000.00']);
    $seat = Seat::create(['room_id' => $room->id,
        'seat_row' => $row, 'seat_number' => $order->id]);
    $ticket = Ticket::create(['order_id' => $order->id,
        'user_id' => $buyer->id, 'showtime_id' => $showtime->id,
        'seat_id' => $seat->id, 'price' => '80000.00',
        'status' => 'confirmed', 'qr_code' => $order->qr_token,
        'booked_at' => now()]);
    $payment = Payment::create(['order_id' => $order->id,
        'ticket_id' => $ticket->id, 'amount' => '80000.00',
        'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
    $refund = RefundRequest::create(['order_id' => $order->id,
        'ticket_id' => $ticket->id, 'payment_id' => $payment->id,
        'cinema_id' => $cinema->id, 'requested_by' => $admin->id,
        'amount' => '80000.00', 'status' => 'pending',
        'reason' => 'QA HTTP check-in versus refund approval']);

    return [$ticket, $payment, $refund];
}

function qaRefundCheckinHttpRace(Ticket $ticket, Payment $payment,
    RefundRequest $refund, array $sessions, string $first): array
{
    $lockTable = $first === 'refund' ? 'tickets' : 'payments';
    $lockId = $first === 'refund' ? $ticket->id : $payment->id;
    $multi = curl_multi_init();
    $handles = [];
    foreach (['checkin' => 8791, 'refund' => 8792] as $kind => $port) {
        [$handle, $csrf] = $sessions[$kind];
        $url = $kind === 'checkin'
            ? 'http://127.0.0.1:'.$port.'/admin/tickets/'.$ticket->id.'/booking-checkin'
            : 'http://127.0.0.1:'.$port.'/admin/refunds/'.$refund->id.'/approve';
        $form = $kind === 'checkin'
            ? ['_token' => $csrf, 'selection' => 'selected',
                'ticket_ids' => [$ticket->id]]
            : ['_token' => $csrf];
        curl_setopt_array($handle, [CURLOPT_URL => $url,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_HTTPHEADER => ['Accept: application/json',
                'Referer: http://127.0.0.1:'.$port.'/admin/tickets/'.$ticket->id]]);
        $handles[$kind] = $handle;
    }

    try {
        DB::beginTransaction();
        try {
            if ($lockTable === 'tickets') {
                Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            } else {
                Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            }
            curl_multi_add_handle($multi, $handles[$first]);
            $deadline = microtime(true) + 6;
            $waiters = 0;
            do {
                curl_multi_exec($multi, $running);
                $waiters = qaLockWaiters(DB::connection()->getDatabaseName(),
                    $lockTable, $lockId);
                if ($waiters >= 1) {
                    break;
                }
                if ($running < 1) {
                    throw new RuntimeException('First '.$first.' HTTP request finished before '
                        .$lockTable.' lock: '
                        .curl_getinfo($handles[$first], CURLINFO_RESPONSE_CODE).' '
                        .substr((string) curl_multi_getcontent($handles[$first]), 0, 350));
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 1) {
                throw new RuntimeException('First request did not wait on '.$lockTable.'.');
            }

            $second = $first === 'refund' ? 'checkin' : 'refund';
            curl_multi_add_handle($multi, $handles[$second]);
            $deadline = microtime(true) + 6;
            do {
                curl_multi_exec($multi, $running);
                $waiters = qaLockWaiters(DB::connection()->getDatabaseName(),
                    $lockTable, $lockId);
                if ($waiters >= 2) {
                    break;
                }
                if ($running < 2) {
                    throw new RuntimeException('Second HTTP request finished before '.$lockTable.' lock.');
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 2) {
                $locks = DB::select(
                    'SELECT requested.OBJECT_NAME AS table_name,
                            requested.INDEX_NAME AS index_name,
                            requested.LOCK_DATA AS row_data
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.data_locks AS requested
                       ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                     WHERE requested.OBJECT_SCHEMA = ?',
                    [DB::connection()->getDatabaseName()]
                );
                throw new RuntimeException('Only '.$waiters.' '.$lockTable.' waiters: '.json_encode($locks));
            }
        } finally {
            DB::rollBack();
        }

        $deadline = microtime(true) + 25;
        do {
            curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running && microtime(true) < $deadline);
        if ($running) {
            throw new RuntimeException('Refund/check-in HTTP race timed out.');
        }

        $statuses = [];
        $responses = [];
        foreach ($handles as $kind => $handle) {
            $statuses[] = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $responses[$kind] = (string) curl_multi_getcontent($handle);
        }
        sort($statuses);
        if ($statuses !== [302, 422]) {
            throw new RuntimeException('Expected one success and one business rejection: '
                .json_encode($statuses).' '.json_encode(array_map(
                    fn ($body) => substr($body, 0, 240), $responses)));
        }
        $ticket->refresh();
        $refund->refresh();
        $ledger = TicketCheckin::where('ticket_id', $ticket->id)->get();
        $capture = $payment->fresh();
        $order = Order::find($ticket->order_id);
        if (! $capture || $capture->status !== 'paid'
            || MoneyAmount::toCents((string) $capture->amount) !== 8000000 || $capture->paid_at === null
            || (int) $capture->ticket_id !== $ticket->id
            || (int) $capture->order_id !== $ticket->order_id
            || Payment::where('order_id', $ticket->order_id)->count() !== 1
            || ! $order || $order->status !== 'paid') {
            throw new RuntimeException('Refund/check-in race changed the original paid capture.');
        }
        $refundWon = $ticket->status === 'cancelled'
            && $refund->status === 'approved' && $ledger->isEmpty();
        $checkinWon = $ticket->status === 'used'
            && $refund->status === 'pending' && $ledger->count() === 1;
        if (! $refundWon && ! $checkinWon) {
            throw new RuntimeException('Inconsistent race state: ticket='.$ticket->status
                .' refund='.$refund->status.' checkins='.$ledger->count());
        }
        if (($first === 'refund' && ! $refundWon)
            || ($first === 'checkin' && ! $checkinWon)) {
            throw new RuntimeException('The first lock waiter did not win '.$first.' case.');
        }
        if (($refundWon && (int) curl_getinfo($handles['refund'], CURLINFO_RESPONSE_CODE) !== 302)
            || ($checkinWon && (int) curl_getinfo($handles['checkin'], CURLINFO_RESPONSE_CODE) !== 302)) {
            throw new RuntimeException('HTTP winner did not match persisted outcome.');
        }
        $loser = $refundWon ? 'checkin' : 'refund';
        $error = json_decode($responses[$loser], true);
        if (! is_array($error) || ! isset($error['errors'])
            || ! is_array($error['errors']) || $error['errors'] === []) {
            throw new RuntimeException('Losing HTTP request did not return a validation error.');
        }

        return ['first' => $first, 'winner' => $refundWon ? 'refund' : 'checkin',
            'http_statuses' => $statuses, 'lock_target' => $lockTable,
            'lock_waiters' => $waiters,
            'ticket_status' => $ticket->status, 'refund_status' => $refund->status,
            'checkin_rows' => $ledger->count()];
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
    }
}

$servers = [];
$sessions = [];
$remoteHandle = null;
$exitCode = 0;
try {
    $token = strtoupper(bin2hex(random_bytes(8)));
    $cinema = Cinema::create(['name' => 'QA HTTP refund '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id,
        'name' => 'QA refund '.$token, 'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA refund '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id,
        'room_id' => $room->id, 'start_time' => now()->addDays(2),
        'end_time' => now()->addDays(2)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    $buyer = User::factory()->create(['role' => 'customer']);
    $password = bin2hex(random_bytes(16));
    $staff = User::factory()->create(['role' => 'staff',
        'cinema_id' => $cinema->id, 'password' => Hash::make($password)]);
    $admin = User::factory()->create(['role' => 'admin',
        'password' => Hash::make($password)]);
    $servers = qaStartServers([8791, 8792], $database);
    qaWaitForServers($servers);

    $results = [];
    foreach (['refund', 'checkin'] as $first) {
        [$ticket, $payment, $refund] = qaRefundTicketFixture($cinema,
            $room, $showtime, $buyer, $admin, $first === 'refund' ? 'R' : 'C');
        $sessions['checkin'] = qaSession('http://127.0.0.1:8791',
            $staff->email, $password,
            '/admin/tickets/'.$ticket->id, 'ticket-checkin-title');
        $sessions['refund'] = qaSession('http://127.0.0.1:8792',
            $admin->email, $password,
            '/admin/tickets/'.$ticket->id, 'ticket-checkin-title');
        if ($first === 'refund') {
            [$withoutCsrf] = qaHttp($sessions['refund'][0],
                'http://127.0.0.1:8792/admin/refunds/'.$refund->id.'/approve',
                'POST', [], ['Accept: application/json']);
            if ($withoutCsrf !== 419 || $refund->fresh()->status !== 'pending') {
                throw new RuntimeException('Refund approval without CSRF was not rejected.');
            }
            [$refreshStatus, $detail] = qaHttp($sessions['refund'][0],
                'http://127.0.0.1:8792/admin/tickets/'.$ticket->id);
            if ($refreshStatus !== 200) {
                throw new RuntimeException('Could not refresh admin CSRF after 419.');
            }
            $sessions['refund'][1] = qaCsrf($detail);
        }
        $results[$first] = qaRefundCheckinHttpRace($ticket, $payment,
            $refund, $sessions, $first);
        foreach ($sessions as [$handle]) {
            curl_close($handle);
        }
        $sessions = [];
    }

    $remoteCinema = Cinema::create(['name' => 'QA remote refund '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $remoteStaff = User::factory()->create(['role' => 'staff',
        'cinema_id' => $remoteCinema->id,
        'password' => Hash::make($password)]);
    $remoteHandle = curl_init();
    curl_setopt_array($remoteHandle, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 3]);
    [$loginStatus, $loginPage] = qaHttp($remoteHandle, 'http://127.0.0.1:8791/login');
    if ($loginStatus !== 200) {
        throw new RuntimeException('Remote login page unavailable.');
    }
    [$loginStatus] = qaHttp($remoteHandle, 'http://127.0.0.1:8791/login', 'POST', [
        '_token' => qaCsrf($loginPage),
        'email' => $remoteStaff->email, 'password' => $password,
    ]);
    if ($loginStatus !== 302) {
        throw new RuntimeException('Remote staff login failed.');
    }
    [$homeStatus, $home] = qaHttp($remoteHandle, 'http://127.0.0.1:8791/');
    if ($homeStatus !== 200) {
        throw new RuntimeException('Remote staff home unavailable.');
    }
    [$remoteStatus] = qaHttp($remoteHandle,
        'http://127.0.0.1:8791/admin/tickets/'.$ticket->id.'/booking-checkin',
        'POST', ['_token' => qaCsrf($home), 'selection' => 'all'],
        ['Accept: application/json']);
    if ($remoteStatus !== 403) {
        throw new RuntimeException('Cross-cinema check-in was not forbidden: '.$remoteStatus);
    }

    echo json_encode(['database' => $database,
        'server_ports' => [8791, 8792], 'without_csrf_http' => 419,
        'cross_cinema_http' => 403,
        'cases' => $results],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA ticket/refund HTTP race failed: '.$error->getMessage().PHP_EOL);
    foreach ($servers as $port => $server) {
        fwrite(STDERR, 'HTTP server '.$port.' recent error output: '
            .substr($server->getErrorOutput(), -900).PHP_EOL);
    }
    $exitCode = 1;
} finally {
    if ($remoteHandle) {
        curl_close($remoteHandle);
    }
    foreach ($sessions as [$handle]) {
        curl_close($handle);
    }
    foreach ($servers as $server) {
        if ($server->isRunning()) {
            $server->stop(1);
        }
    }
}
exit($exitCode);
