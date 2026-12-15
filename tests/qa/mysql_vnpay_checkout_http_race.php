<?php

/**
 * Duplicate VNPay checkout POSTs on isolated MySQL QA only.
 * TD_QA_CHECKOUT_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_HOST=127.0.0.1 DB_PORT=3318 php tests/qa/mysql_vnpay_checkout_http_race.php
 */
if (PHP_SAPI !== 'cli' || getenv('TD_QA_CHECKOUT_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing checkout HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentMethod;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

putenv('CACHE_STORE=file');
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = qaMysqlDatabaseOrRefuse();

function qaCheckoutHandle(array $cookies = []): CurlHandle
{
    $handle = curl_init();
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 3]);
    foreach ($cookies as $cookie) {
        curl_setopt($handle, CURLOPT_COOKIELIST, $cookie);
    }

    return $handle;
}

function qaCheckoutRedirect(CurlHandle $handle, string $url, array $form): array
{
    $location = '';
    curl_setopt($handle, CURLOPT_HEADERFUNCTION,
        function (CurlHandle $ch, string $line) use (&$location): int {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));
            }

            return strlen($line);
        });
    try {
        [$status] = qaHttp($handle, $url, 'POST', $form);
    } finally {
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, null);
    }

    return [$status, $location];
}

function qaCheckoutReturnedLocally(string $location, int $showtimeId): bool
{
    return in_array((string) parse_url($location, PHP_URL_HOST),
        ['127.0.0.1', 'cinema.qa.test'], true)
        && (string) parse_url($location, PHP_URL_PATH)
            === '/booking/payment/'.$showtimeId;
}

function qaCheckoutRace(User $buyer, Showtime $showtime, array $cookies,
    string $csrf): array
{
    $multi = curl_multi_init();
    $handles = [];
    $locations = [];
    foreach ([8789, 8790] as $port) {
        $handle = qaCheckoutHandle($cookies);
        curl_setopt_array($handle, [
            CURLOPT_URL => 'http://127.0.0.1:'.$port.'/booking/payment/'.$showtime->id,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                '_token' => $csrf, 'payment_method' => 'vnpay',
                'quoted_amount' => 80000,
            ]),
            CURLOPT_HEADERFUNCTION => function (CurlHandle $ch, string $line) use (&$locations, $port): int {
                if (stripos($line, 'Location:') === 0) {
                    $locations[$port] = trim(substr($line, 9));
                }

                return strlen($line);
            },
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$port] = $handle;
    }

    try {
        DB::beginTransaction();
        try {
            User::whereKey($buyer->id)->lockForUpdate()->firstOrFail();
            $deadline = microtime(true) + 8;
            $waiters = 0;
            do {
                curl_multi_exec($multi, $running);
                if ($running < 2) {
                    throw new RuntimeException('A checkout finished before the user lock was released.');
                }
                $waiters = qaLockWaiters(DB::connection()->getDatabaseName(), 'users', $buyer->id);
                if ($waiters >= 2) {
                    break;
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 2) {
                throw new RuntimeException('Both checkout requests did not wait on the customer row.');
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
            throw new RuntimeException('Checkout requests timed out.');
        }

        $references = [];
        foreach ($handles as $port => $handle) {
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $location = $locations[$port] ?? '';
            if ($status !== 302
                || ! str_starts_with($location, 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?')) {
                throw new RuntimeException('Checkout did not redirect to QA provider: HTTP '
                    .$status.' port '.$port.' location '.$location);
            }
            parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
            if (($query['vnp_Amount'] ?? null) !== '8000000'
                || ($query['vnp_TmnCode'] ?? null) !== 'TESTCODE'
                || ($query['vnp_ReturnUrl'] ?? null)
                    !== 'https://cinema.qa.test/booking/payment/vnpay/return') {
                throw new RuntimeException('Checkout provider URL has the wrong amount or merchant.');
            }
            $references[] = (string) ($query['vnp_TxnRef'] ?? '');
        }
        if ($references[0] === '' || count(array_unique($references)) !== 1) {
            throw new RuntimeException('Duplicate checkout used different payment references.');
        }

        return ['reference' => $references[0], 'lock_waiters' => $waiters,
            'http_statuses' => [302, 302]];
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
    }
}

function qaCheckoutIpnCollision(Showtime $showtime, PaymentAttempt $attempt,
    array $cookies, string $csrf, string $secret): array
{
    $fields = [
        'vnp_TmnCode' => 'TESTCODE',
        'vnp_Amount' => (string) ($attempt->amount_vnd * 100),
        'vnp_CurrCode' => 'VND', 'vnp_TxnRef' => $attempt->reference,
        'vnp_TransactionNo' => (string) random_int(100000000, 999999999),
        'vnp_ResponseCode' => '00', 'vnp_TransactionStatus' => '00',
        'vnp_OrderInfo' => 'QA checkout collision',
    ];
    ksort($fields, SORT_STRING);
    $fields['vnp_SecureHash'] = hash_hmac('sha512',
        http_build_query($fields, '', '&', PHP_QUERY_RFC1738), $secret);
    $ipnUrl = 'http://127.0.0.1:8790/booking/payment/vnpay/ipn?'
        .http_build_query($fields, '', '&', PHP_QUERY_RFC1738);

    $multi = curl_multi_init();
    $ipn = qaCheckoutHandle();
    curl_setopt($ipn, CURLOPT_URL, $ipnUrl);
    $checkout = qaCheckoutHandle($cookies);
    $checkoutLocation = '';
    curl_setopt_array($checkout, [
        CURLOPT_URL => 'http://127.0.0.1:8789/booking/payment/'.$showtime->id,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            '_token' => $csrf, 'payment_method' => 'vnpay',
            'quoted_amount' => 80000,
        ]),
        CURLOPT_HEADERFUNCTION => function (CurlHandle $ch, string $line) use (&$checkoutLocation): int {
            if (stripos($line, 'Location:') === 0) {
                $checkoutLocation = trim(substr($line, 9));
            }

            return strlen($line);
        },
    ]);

    try {
        DB::beginTransaction();
        try {
            Showtime::whereKey($showtime->id)->lockForUpdate()->firstOrFail();
            curl_multi_add_handle($multi, $ipn);
            $deadline = microtime(true) + 8;
            do {
                curl_multi_exec($multi, $running);
                $ipnWaiters = qaLockWaiters(DB::connection()->getDatabaseName(),
                    'showtimes', $showtime->id);
                if ($ipnWaiters >= 1) {
                    break;
                }
                if ($running < 1) {
                    throw new RuntimeException('IPN finished before showtime lock.');
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($ipnWaiters < 1) {
                throw new RuntimeException('IPN did not wait on showtime.');
            }

            curl_multi_add_handle($multi, $checkout);
            $deadline = microtime(true) + 8;
            $attemptWaiters = 0;
            do {
                curl_multi_exec($multi, $running);
                $attemptWaiters = (int) DB::selectOne(
                    'SELECT COUNT(DISTINCT waits.REQUESTING_ENGINE_TRANSACTION_ID) AS total
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.data_locks AS requested
                       ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                     WHERE requested.OBJECT_SCHEMA = ? AND requested.OBJECT_NAME = ?',
                    [DB::connection()->getDatabaseName(), 'payment_attempts']
                )->total;
                if ($attemptWaiters >= 1) {
                    break;
                }
                if ($running < 2) {
                    throw new RuntimeException('Checkout or IPN finished before lock collision.');
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($attemptWaiters < 1) {
                throw new RuntimeException('Checkout did not wait on the in-progress IPN attempt.');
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
            throw new RuntimeException('Checkout/IPN collision timed out.');
        }

        $ipnStatus = (int) curl_getinfo($ipn, CURLINFO_RESPONSE_CODE);
        $ipnReply = json_decode((string) curl_multi_getcontent($ipn), true);
        $checkoutStatus = (int) curl_getinfo($checkout, CURLINFO_RESPONSE_CODE);
        if ($ipnStatus !== 200 || ($ipnReply['RspCode'] ?? null) !== '00'
            || $checkoutStatus !== 302
            || ! qaCheckoutReturnedLocally($checkoutLocation, $showtime->id)) {
            throw new RuntimeException('Checkout/IPN collision returned IPN '
                .$ipnStatus.'/'.($ipnReply['RspCode'] ?? '?')
                .' and checkout '.$checkoutStatus.' '.$checkoutLocation
                .' body='.substr((string) curl_multi_getcontent($checkout), 0, 160));
        }

        return ['ipn' => $ipnReply['RspCode'], 'checkout_http' => $checkoutStatus,
            'showtime_waiters' => $ipnWaiters,
            'attempt_waiters' => $attemptWaiters];
    } finally {
        curl_multi_remove_handle($multi, $ipn);
        curl_multi_remove_handle($multi, $checkout);
        curl_close($ipn);
        curl_close($checkout);
        curl_multi_close($multi);
    }
}

$servers = [];
$client = null;
$exitCode = 0;
$secret = bin2hex(random_bytes(32));
try {
    $token = strtoupper(bin2hex(random_bytes(8)));
    PaymentMethod::updateOrCreate(['code' => 'vnpay'], [
        'name' => 'VNPay QA', 'description' => 'QA only',
        'is_online' => true, 'is_enabled' => true,
    ]);
    $cinema = Cinema::create(['name' => 'QA checkout '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id,
        'name' => 'QA checkout '.$token, 'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA checkout '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id,
        'room_id' => $room->id, 'start_time' => now()->addDays(2),
        'end_time' => now()->addDays(2)->addHours(2),
        'base_price' => '80000.00', 'status' => 'active']);
    $seat = Seat::create(['room_id' => $room->id,
        'seat_row' => 'A', 'seat_number' => 1,
        'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
    $password = bin2hex(random_bytes(16));
    $buyer = User::factory()->create(['role' => 'customer',
        'email_verified_at' => now(), 'password' => Hash::make($password)]);
    $beforePayments = Payment::count();

    $servers = qaStartServers([8789, 8790], $database, [
        'APP_URL' => 'https://cinema.qa.test',
        'VNPAY_CHECKOUT_ENABLED' => 'true',
        'PAYMENT_DEMO_ENABLED' => 'false',
        'VNPAY_TMN_CODE' => 'TESTCODE', 'VNPAY_HASH_SECRET' => $secret,
        'SESSION_SECURE_COOKIE' => 'false',
    ]);
    qaWaitForServers($servers);
    $client = qaCheckoutHandle();
    $base = 'http://127.0.0.1:8789';
    [$status, $loginPage] = qaHttp($client, $base.'/login');
    if ($status !== 200) {
        throw new RuntimeException('Login page HTTP '.$status);
    }
    [$status] = qaHttp($client, $base.'/login', 'POST', [
        '_token' => qaCsrf($loginPage),
        'email' => $buyer->email, 'password' => $password,
    ]);
    if ($status !== 302) {
        throw new RuntimeException('Customer login HTTP '.$status);
    }
    [$status, $home] = qaHttp($client, $base.'/');
    if ($status !== 200) {
        throw new RuntimeException('Authenticated home HTTP '.$status);
    }
    $csrf = qaCsrf($home);
    [$status, $held] = qaHttp($client, $base.'/booking/hold/'.$showtime->id,
        'POST', ['_token' => $csrf, 'seats' => ['A1']],
        ['Accept: application/json']);
    if ($status !== 200 || ! isset(json_decode($held, true)['expires_at'])) {
        throw new RuntimeException('QA seat hold failed: HTTP '.$status.' '.substr($held, 0, 180));
    }
    [$status, $paymentPage] = qaHttp($client, $base.'/booking/payment/'.$showtime->id);
    if ($status !== 200 || ! str_contains($paymentPage, 'value="vnpay"')) {
        throw new RuntimeException('Real QA VNPay checkout was not offered: HTTP '.$status);
    }
    $csrf = qaCsrf($paymentPage);
    $cookies = curl_getinfo($client, CURLINFO_COOKIELIST);
    if (! is_array($cookies) || $cookies === []) {
        throw new RuntimeException('Authenticated QA session cookies missing.');
    }

    $race = qaCheckoutRace($buyer, $showtime, $cookies, $csrf);
    $attempts = PaymentAttempt::where('user_id', $buyer->id)
        ->where('showtime_id', $showtime->id)->get();
    if ($attempts->count() !== 1
        || $attempts->first()->reference !== $race['reference']
        || $attempts->first()->status !== 'pending'
        || $attempts->first()->amount_vnd !== 80000
        || Order::where('user_id', $buyer->id)->exists()
        || Ticket::where('user_id', $buyer->id)->exists()
        || Payment::count() !== $beforePayments) {
        throw new RuntimeException('Duplicate checkout created inconsistent unpaid state.');
    }

    [$wrongStatus, $wrongLocation] = qaCheckoutRedirect($client,
        $base.'/booking/payment/'.$showtime->id,
        ['_token' => $csrf, 'payment_method' => 'vnpay', 'quoted_amount' => 80001]);
    if ($wrongStatus !== 302
        || ! qaCheckoutReturnedLocally($wrongLocation, $showtime->id)
        || PaymentAttempt::where('user_id', $buyer->id)->count() !== 1) {
        throw new RuntimeException('Wrong quote opened a new provider charge.');
    }
    [$wrongPageStatus, $wrongPage] = qaHttp($client,
        $base.'/booking/payment/'.$showtime->id);
    $wrongNotices = qaNotifications($wrongPage);
    if ($wrongPageStatus !== 200 || ! collect($wrongNotices)->contains(
        fn ($notice) => str_contains((string) ($notice['message'] ?? ''),
            'Giá vé hoặc ưu đãi đã thay đổi')
    )) {
        throw new RuntimeException('Wrong quote was not rejected for the quoted price.');
    }

    $deadlocksBefore = (int) DB::selectOne(
        "SELECT COUNT AS total FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'"
    )->total;
    $collision = qaCheckoutIpnCollision($showtime, $attempts->first(),
        $cookies, $csrf, $secret);
    $deadlocksAfter = (int) DB::selectOne(
        "SELECT COUNT AS total FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'"
    )->total;
    if ($deadlocksAfter <= $deadlocksBefore) {
        throw new RuntimeException('Checkout/IPN test did not exercise an InnoDB deadlock.');
    }
    $collision['deadlocks_observed'] = $deadlocksAfter - $deadlocksBefore;
    $paidOrder = Order::where('user_id', $buyer->id)->sole();
    if ($attempts->first()->fresh()->status !== 'finalized'
        || $paidOrder->status !== 'paid'
        || Ticket::where('order_id', $paidOrder->id)->count() !== 1
        || Payment::where('order_id', $paidOrder->id)->count() !== 1
        || Payment::where('order_id', $paidOrder->id)
            ->where('status', 'paid')->where('method', 'vnpay')->count() !== 1
        || (int) Payment::where('order_id', $paidOrder->id)->sum('amount') !== 80000) {
        throw new RuntimeException('Checkout/IPN collision left inconsistent paid state.');
    }
    [$soldStatus, $soldLocation] = qaCheckoutRedirect($client,
        $base.'/booking/payment/'.$showtime->id,
        ['_token' => $csrf, 'payment_method' => 'vnpay', 'quoted_amount' => 80000]);
    if ($soldStatus !== 302
        || ! qaCheckoutReturnedLocally($soldLocation, $showtime->id)
        || PaymentAttempt::where('user_id', $buyer->id)->count() !== 1) {
        throw new RuntimeException('Sold seat opened another provider charge.');
    }
    [$soldPageStatus, $soldPage] = qaHttp($client,
        $base.'/booking/payment/'.$showtime->id);
    $soldNotices = qaNotifications($soldPage);
    if ($soldPageStatus !== 200 || ! collect($soldNotices)->contains(
        fn ($notice) => str_contains((string) ($notice['message'] ?? ''),
            'Ghế đã được bán hoặc không còn khả dụng')
    )) {
        throw new RuntimeException('Sold seat was not rejected by the seat claim check.');
    }

    echo json_encode(['database' => $database, 'server_ports' => [8789, 8790],
        'concurrent' => $race, 'pending_attempts' => 1,
        'before_ipn_orders' => 0, 'before_ipn_tickets' => 0,
        'before_ipn_captures' => 0, 'checkout_ipn_collision' => $collision,
        'after_ipn_orders' => 1, 'after_ipn_tickets' => 1,
        'after_ipn_captures' => 1,
        'wrong_quote_redirect' => $wrongStatus,
        'sold_seat_redirect' => $soldStatus],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA checkout HTTP race failed: '.$error->getMessage().PHP_EOL);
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
