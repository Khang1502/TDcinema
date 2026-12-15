<?php

/**
 * Signed VNPay IPN concurrency on an isolated MySQL QA server only.
 * TD_QA_IPN_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_HOST=127.0.0.1 DB_PORT=3318 php tests/qa/mysql_vnpay_ipn_http_race.php
 */
if (PHP_SAPI !== 'cli' || getenv('TD_QA_IPN_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing IPN HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use App\Services\PaymentAttemptService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// The callback and the parent must see the same held-seat cache.
putenv('CACHE_STORE=file');
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = qaMysqlDatabaseOrRefuse();

function qaSignedIpn(PaymentAttempt $attempt, string $providerId, string $secret,
    array $changes = []): array
{
    $fields = array_replace([
        'vnp_TmnCode' => 'TESTCODE',
        'vnp_Amount' => (string) ($attempt->amount_vnd * 100),
        'vnp_CurrCode' => 'VND', 'vnp_TxnRef' => $attempt->reference,
        'vnp_TransactionNo' => $providerId, 'vnp_ResponseCode' => '00',
        'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'QA callback',
    ], $changes);
    ksort($fields, SORT_STRING);
    $fields['vnp_SecureHash'] = hash_hmac('sha512',
        http_build_query($fields, '', '&', PHP_QUERY_RFC1738), $secret);

    return $fields;
}

function qaIpnUrl(int $port, array $fields): string
{
    return 'http://127.0.0.1:'.$port.'/booking/payment/vnpay/ipn?'
        .http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
}

function qaIpnReply(CurlHandle $handle, string $url): array
{
    [$status, $body] = qaHttp($handle, $url, headers: ['Accept: application/json']);
    $reply = json_decode($body, true);
    if ($status !== 200 || ! is_array($reply) || ! isset($reply['RspCode'])) {
        throw new RuntimeException('Unexpected IPN HTTP reply '.$status.' '.substr($body, 0, 200));
    }

    return [$status, (string) $reply['RspCode']];
}

function qaIpnLockWaiters(PaymentAttempt $attempt): int
{
    // The controller first reads by the unique reference; record() then locks
    // the primary row. Both indexes identify this same attempt.
    return (int) DB::selectOne(
        'SELECT COUNT(DISTINCT waits.REQUESTING_ENGINE_TRANSACTION_ID) AS total
         FROM performance_schema.data_lock_waits AS waits
         INNER JOIN performance_schema.data_locks AS requested
           ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
         WHERE requested.OBJECT_SCHEMA = ? AND requested.OBJECT_NAME = ?
           AND ((requested.INDEX_NAME = ? AND requested.LOCK_DATA = ?)
             OR (requested.INDEX_NAME = ? AND requested.LOCK_DATA = ?))',
        [DB::connection()->getDatabaseName(), 'payment_attempts',
            'PRIMARY', (string) $attempt->id,
            'payment_attempts_reference_unique',
            "'".$attempt->reference."', ".$attempt->id]
    )->total;
}

function qaConcurrentIpns(PaymentAttempt $attempt, array $urls): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $port => $url) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        curl_multi_add_handle($multi, $handle);
        $handles[$port] = $handle;
    }

    try {
        DB::beginTransaction();
        try {
            PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $deadline = microtime(true) + 8;
            $waiters = 0;
            do {
                curl_multi_exec($multi, $running);
                if ($running < 2) {
                    throw new RuntimeException('An IPN finished before the attempt lock was released.');
                }
                $waiters = qaIpnLockWaiters($attempt);
                if ($waiters >= 2) {
                    break;
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 2) {
                $locks = DB::select(
                    'SELECT requested.OBJECT_NAME AS table_name,
                            requested.INDEX_NAME AS index_name,
                            requested.LOCK_DATA AS row_data,
                            COUNT(*) AS total
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.data_locks AS requested
                       ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                     WHERE requested.OBJECT_SCHEMA = ?
                     GROUP BY requested.OBJECT_NAME, requested.INDEX_NAME, requested.LOCK_DATA',
                    [DB::connection()->getDatabaseName()]
                );
                throw new RuntimeException('Both HTTP IPNs did not wait on the attempt row; '
                    .'waiters='.$waiters.' locks='.json_encode($locks));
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
            throw new RuntimeException('Concurrent IPNs timed out.');
        }

        $codes = [];
        foreach ($handles as $handle) {
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $reply = json_decode((string) curl_multi_getcontent($handle), true);
            if ($status !== 200 || ! is_array($reply) || ! isset($reply['RspCode'])) {
                throw new RuntimeException('Concurrent IPN returned invalid HTTP response: '.$status);
            }
            $codes[] = (string) $reply['RspCode'];
        }
        sort($codes);
        if ($codes !== ['00', '02']) {
            throw new RuntimeException('Concurrent IPNs did not distinguish first and duplicate: '.json_encode($codes));
        }

        return ['response_codes' => $codes, 'lock_waiters' => $waiters];
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
    }
}

$servers = [];
$exitCode = 0;
$client = null;
$secret = bin2hex(random_bytes(32));
try {
    $token = strtoupper(bin2hex(random_bytes(8)));
    $cinema = Cinema::create(['name' => 'QA IPN '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id,
        'name' => 'QA IPN '.$token, 'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA IPN '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id,
        'room_id' => $room->id, 'start_time' => now()->addDays(2),
        'end_time' => now()->addDays(2)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    Seat::create(['room_id' => $room->id, 'seat_row' => 'A',
        'seat_number' => 1, 'seat_type' => 'normal',
        'extra_price' => 0, 'status' => 1]);
    $buyer = User::factory()->create(['role' => 'customer',
        'email_verified_at' => now()]);
    $hold = ['token' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $buyer->id, 'showtime_id' => $showtime->id,
        'seats' => ['A1'], 'expires_at' => now()->addMinutes(9)->timestamp];
    Cache::put('booking-hold:'.$showtime->id.':A1', $hold,
        now()->setTimestamp($hold['expires_at']));
    $attempt = app(PaymentAttemptService::class)->open($buyer, $hold,
        80000, [], null);
    $providerId = (string) random_int(100000000, 999999999);
    $servers = qaStartServers([8787, 8788], $database,
        ['VNPAY_TMN_CODE' => 'TESTCODE', 'VNPAY_HASH_SECRET' => $secret]);
    qaWaitForServers($servers);
    $client = curl_init();
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 3]);

    $valid = qaSignedIpn($attempt, $providerId, $secret);
    $tampered = $valid;
    $tampered['vnp_Amount'] = '9000000';
    [, $badSignature] = qaIpnReply($client, qaIpnUrl(8787, $tampered));
    [, $badAmount] = qaIpnReply($client, qaIpnUrl(8787,
        qaSignedIpn($attempt, $providerId, $secret,
            ['vnp_Amount' => '9000000'])));
    if ($badSignature !== '97' || $badAmount !== '04'
        || $attempt->fresh()->status !== 'pending'
        || Order::where('user_id', $buyer->id)->exists()) {
        throw new RuntimeException('IPN signature/amount rejection did not fail closed.');
    }

    $race = qaConcurrentIpns($attempt, [
        8787 => qaIpnUrl(8787, $valid),
        8788 => qaIpnUrl(8788, $valid),
    ]);
    $fresh = $attempt->fresh();
    $order = Order::where('idempotency_key', $attempt->idempotency_key)->first();
    if ($fresh->status !== 'finalized' || ! $order
        || $order->status !== 'paid' || (int) $order->total_amount !== 80000
        || $fresh->order_id !== $order->id
        || $fresh->provider_transaction_id !== $providerId
        || Order::where('idempotency_key', $attempt->idempotency_key)->count() !== 1
        || Ticket::where('order_id', $order->id)->count() !== 1
        || Payment::where('order_id', $order->id)->count() !== 1
        || Payment::where('order_id', $order->id)->where('status', 'paid')
            ->where('method', 'vnpay')->count() !== 1
        || (int) Payment::where('order_id', $order->id)->sum('amount') !== 80000) {
        throw new RuntimeException('Concurrent IPNs did not leave one paid booking.');
    }

    $expired = PaymentAttempt::create([
        'reference' => 'TD'.strtoupper(bin2hex(random_bytes(12))),
        'idempotency_key' => bin2hex(random_bytes(32)),
        'user_id' => $buyer->id, 'showtime_id' => $showtime->id,
        'method' => 'vnpay', 'hold_token' => (string) \Illuminate\Support\Str::uuid(),
        'seat_codes' => ['A1'], 'combo_items' => [],
        'amount_vnd' => 80000, 'currency' => 'VND',
        'status' => 'pending', 'expires_at' => now()->subMinute(),
    ]);
    [, $expiredReply] = qaIpnReply($client, qaIpnUrl(8787,
        qaSignedIpn($expired, (string) random_int(100000000, 999999999), $secret)));
    if ($expiredReply !== '00' || $expired->fresh()->status !== 'refund_required'
        || Order::where('user_id', $buyer->id)->count() !== 1
        || Ticket::where('order_id', $order->id)->count() !== 1
        || Payment::where('order_id', $order->id)->count() !== 1) {
        throw new RuntimeException('Late captured IPN did not preserve a refund obligation.');
    }

    echo json_encode(['database' => $database, 'server_ports' => [8787, 8788],
        'bad_signature' => $badSignature, 'bad_amount' => $badAmount,
        'concurrent' => $race, 'orders' => 1, 'tickets' => 1,
        'paid_captures' => 1, 'late_capture' => $expired->fresh()->status],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA IPN HTTP race failed: '.$error->getMessage().PHP_EOL);
    foreach ($servers as $port => $server) {
        fwrite(STDERR, 'HTTP server '.$port.' recent error output: '
            .substr($server->getErrorOutput(), -1200).PHP_EOL);
    }
    $exitCode = 1;
} finally {
    if ($client) {
        curl_close($client);
    }
    foreach ($servers as $server) {
        if ($server->isRunning()) {
            $server->stop(1);
        }
    }
    $secret = '';
}
exit($exitCode);
