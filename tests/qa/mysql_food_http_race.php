<?php

/**
 * Authenticated HTTP food fulfillment race on isolated MySQL QA only.
 * TD_QA_FOOD_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_PORT=3318 php tests/qa/mysql_food_http_race.php
 */

if (PHP_SAPI !== 'cli' || getenv('TD_QA_FOOD_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing food HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\{Cinema, FoodFulfillment, FoodItem, FoodOrder, FoodOrderItem, Order, Payment, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = qaMysqlDatabaseOrRefuse();

function qaFoodRaceHttp(FoodOrder $foodOrder, FoodOrderItem $item,
    string $kind, array $sessions): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($sessions as $port => [$handle, $csrf]) {
        $path = match ($kind) {
            'all' => '/admin/food-orders/'.$foodOrder->id.'/fulfill',
            'item' => '/admin/food-orders/'.$foodOrder->id.'/items/'.$item->id.'/fulfill',
            'component' => '/admin/food-orders/'.$foodOrder->id.'/items/'.$item->id.'/components/0/fulfill',
        };
        $form = ['_token' => $csrf];
        if ($kind !== 'all') $form['quantity'] = 1;
        curl_setopt_array($handle, [
            CURLOPT_URL => 'http://127.0.0.1:'.$port.$path,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_HTTPHEADER => ['Referer: http://127.0.0.1:'.$port.'/admin/food-orders/'.$foodOrder->id],
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$port] = $handle;
    }

    DB::beginTransaction();
    try {
        FoodOrder::whereKey($foodOrder->id)->lockForUpdate()->firstOrFail();
        $deadline = microtime(true) + 5;
        $waiters = 0;
        do {
            curl_multi_exec($multi, $running);
            if ($running < 2) throw new RuntimeException('Food HTTP requests finished before lock release.');
            $waiters = qaLockWaiters(DB::connection()->getDatabaseName(), 'food_orders', $foodOrder->id);
            if ($waiters >= 2) break;
            curl_multi_select($multi, 0.1);
        } while (microtime(true) < $deadline);
        if ($waiters < 2) throw new RuntimeException('Both HTTP requests did not wait on the food order row.');
    } finally {
        DB::commit();
    }

    try {
        $deadline = microtime(true) + 20;
        do {
            curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 0.2);
        } while ($running && microtime(true) < $deadline);
        if ($running) throw new RuntimeException('Food HTTP race timed out.');
        foreach ($handles as $port => $handle) {
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if (curl_errno($handle) || $status !== 302) {
                throw new RuntimeException('Food POST failed on '.$port.': HTTP '.$status.' '.curl_error($handle));
            }
        }
    } finally {
        foreach ($handles as $handle) curl_multi_remove_handle($multi, $handle);
        curl_multi_close($multi);
    }

    $outcomes = [];
    foreach ($sessions as $port => [$handle]) {
        [$status, $detail] = qaHttp($handle,
            'http://127.0.0.1:'.$port.'/admin/food-orders/'.$foodOrder->id);
        if ($status !== 200) throw new RuntimeException('Food detail after POST HTTP '.$status);
        $notices = qaNotifications($detail);
        $types = array_values(array_filter(array_column($notices, 'type'),
            fn ($type) => in_array($type, ['success', 'error'], true)));
        if (count($types) !== 1) {
            throw new RuntimeException('Food fulfillment result notification is ambiguous: '.json_encode($types));
        }
        $outcomes[] = $types[0];
    }
    sort($outcomes);
    if ($outcomes !== ['error', 'success']) {
        throw new RuntimeException('Expected one delivered and one rejected HTTP request: '.json_encode($outcomes));
    }

    return ['outcomes' => $outcomes, 'lock_waiters' => $waiters];
}

$servers = [];
$sessions = [];
$exitCode = 0;
try {
    $token = substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 16);
    $cinema = Cinema::create(['name' => 'QA HTTP food '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $remoteCinema = Cinema::create(['name' => 'QA HTTP food remote '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $password = bin2hex(random_bytes(16));
    $staff = [];
    foreach ([8785, 8786] as $port) {
        $staff[$port] = User::factory()->create(['role' => 'staff',
            'cinema_id' => $cinema->id, 'password' => Hash::make($password)]);
    }
    $servers = qaStartServers([8785, 8786], $database);
    qaWaitForServers($servers);

    $results = [];
    foreach (['all', 'item', 'component'] as $kind) {
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => '40000.00']);
        $foodOrder = FoodOrder::create(['order_id' => $order->id,
            'total_price' => '40000.00', 'status' => 'completed',
            'pickup_code' => 'QA-HTTP-'.$token.'-'.$kind]);
        $food = FoodItem::create(['name' => 'QA HTTP food '.$token.' '.$kind,
            'price' => '40000.00', 'status' => 'available']);
        $item = $foodOrder->items()->create(['food_item_id' => $food->id,
            'quantity' => 1, 'price' => '40000.00', 'fulfilled_quantity' => 0,
            'components_snapshot' => $kind === 'component'
                ? [['name' => 'Bắp QA', 'quantity' => 1, 'fulfilled' => 0]] : null]);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $foodOrder->id,
            'amount' => '40000.00', 'method' => 'bank_transfer',
            'status' => 'paid', 'paid_at' => now()]);

        foreach ($staff as $port => $user) {
            $sessions[$port] = qaSession('http://127.0.0.1:'.$port,
                $user->email, $password,
                '/admin/food-orders/'.$foodOrder->id, 'food-detail');
        }
        if ($kind === 'all') {
            $remoteOrder = Order::create(['cinema_id' => $remoteCinema->id,
                'source' => 'online', 'status' => 'paid', 'total_amount' => '40000.00']);
            $remoteFood = FoodOrder::create(['order_id' => $remoteOrder->id,
                'total_price' => '40000.00', 'status' => 'completed',
                'pickup_code' => 'QA-HTTP-REMOTE-'.$token]);
            [$remoteStatus] = qaHttp($sessions[8785][0],
                'http://127.0.0.1:8785/admin/food-orders/'.$remoteFood->id);
            if ($remoteStatus !== 403) {
                throw new RuntimeException('Food from another cinema was not denied: HTTP '.$remoteStatus);
            }
        }

        $race = qaFoodRaceHttp($foodOrder, $item, $kind, $sessions);
        $ledger = FoodFulfillment::where('food_order_id', $foodOrder->id)->get();
        $freshItem = $item->fresh();
        if ($ledger->count() !== 1 || (int) $ledger->sum('quantity') !== 1
            || (int) $freshItem->fulfilled_quantity !== 1
            || $foodOrder->fresh()->fulfilled_at === null
            || ($kind === 'component' && (int) $freshItem->components_snapshot[0]['fulfilled'] !== 1)) {
            throw new RuntimeException('Food HTTP race ledger or quantity inconsistent for '.$kind.'.');
        }
        if ($kind === 'all') {
            [$withoutCsrf] = qaHttp($sessions[8785][0],
                'http://127.0.0.1:8785/admin/food-orders/'.$foodOrder->id.'/fulfill',
                'POST', [], ['Accept: application/json']);
            if ($withoutCsrf !== 419) {
                throw new RuntimeException('Food POST without CSRF was not rejected: HTTP '.$withoutCsrf);
            }
        }
        $results[$kind] = ['food_order_id' => $foodOrder->id,
            'http_results' => $race['outcomes'], 'lock_waiters' => $race['lock_waiters'],
            'ledger_rows' => $ledger->count(),
            'fulfilled_quantity' => $freshItem->fulfilled_quantity];
        foreach ($sessions as [$handle]) curl_close($handle);
        $sessions = [];
    }

    echo json_encode(['database' => $database, 'server_ports' => [8785, 8786],
        'remote_cinema_http' => 403, 'post_without_csrf_http' => 419,
        'cases' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA HTTP food race failed: '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    foreach ($sessions as [$handle]) curl_close($handle);
    foreach ($servers as $server) if ($server->isRunning()) $server->stop(1);
}
exit($exitCode);
