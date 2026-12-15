<?php

/**
 * Authenticated food delivery versus refund approval on isolated MySQL QA.
 * TD_QA_FOOD_REFUND_HTTP_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_HOST=127.0.0.1 DB_PORT=3318 php tests/qa/mysql_food_refund_http_race.php
 */
if (PHP_SAPI !== 'cli' || getenv('TD_QA_FOOD_REFUND_HTTP_RACE') !== '1') {
    fwrite(STDERR, "Refusing food/refund HTTP race without CLI QA opt-in.\n");
    exit(2);
}

use App\Models\Cinema;
use App\Models\FoodFulfillment;
use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RefundRequest;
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

function qaFoodRefundFixture(Cinema $cinema, User $manager, string $token,
    int $itemQuantity = 1): array
{
    $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
        'status' => 'paid', 'total_amount' => '40000.00']);
    $food = FoodOrder::create(['order_id' => $order->id,
        'total_price' => '40000.00', 'status' => 'completed',
        'pickup_code' => 'QA-FOOD-REFUND-'.$token]);
    $product = FoodItem::create(['name' => 'QA food refund '.$token,
        'price' => $itemQuantity === 2 ? '20000.00' : '40000.00', 'status' => 'available']);
    $item = $food->items()->create(['food_item_id' => $product->id,
        'quantity' => $itemQuantity, 'price' => $product->price, 'fulfilled_quantity' => 0,
        'product_name' => $product->name]);
    $payment = Payment::create(['order_id' => $order->id,
        'food_order_id' => $food->id, 'amount' => '40000.00',
        'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
    $refund = RefundRequest::create(['order_id' => $order->id,
        'ticket_id' => null, 'food_order_id' => $food->id,
        'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
        'requested_by' => $manager->id, 'amount' => '40000.00',
        'status' => 'pending', 'reason' => 'QA HTTP delivery versus refund',
        'cause' => 'food_order_refund']);

    return [$food, $item, $payment, $refund];
}

function qaFoodRefundRace(FoodOrder $food, FoodOrderItem $item,
    Payment $payment, RefundRequest $refund, array $sessions, string $first): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach (['delivery' => 8793, 'refund' => 8794] as $kind => $port) {
        [$handle, $csrf] = $sessions[$kind];
        $path = $kind === 'delivery'
            ? '/admin/food-orders/'.$food->id.'/items/'.$item->id.'/fulfill'
            : '/admin/food-refunds/'.$refund->id.'/approve';
        $form = $kind === 'delivery'
            ? ['_token' => $csrf, 'quantity' => 1]
            : ['_token' => $csrf];
        curl_setopt_array($handle, [CURLOPT_URL => 'http://127.0.0.1:'.$port.$path,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_HTTPHEADER => ['Accept: application/json',
                'Referer: http://127.0.0.1:'.$port.'/admin/food-orders/'.$food->id]]);
        $handles[$kind] = $handle;
    }

    try {
        DB::beginTransaction();
        try {
            FoodOrder::whereKey($food->id)->lockForUpdate()->firstOrFail();
            curl_multi_add_handle($multi, $handles[$first]);
            $waiters = 0;
            $deadline = microtime(true) + 8;
            do {
                curl_multi_exec($multi, $running);
                $waiters = qaLockWaiters(DB::connection()->getDatabaseName(),
                    'food_orders', $food->id);
                if ($waiters >= 1) {
                    break;
                }
                if ($running < 1) {
                    throw new RuntimeException('First '.$first.' request finished before food row lock: HTTP '
                        .curl_getinfo($handles[$first], CURLINFO_RESPONSE_CODE).' '
                        .substr((string) curl_multi_getcontent($handles[$first]), 0, 200));
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 1) {
                throw new RuntimeException('First request did not wait on food row.');
            }

            $second = $first === 'refund' ? 'delivery' : 'refund';
            curl_multi_add_handle($multi, $handles[$second]);
            $deadline = microtime(true) + 8;
            do {
                curl_multi_exec($multi, $running);
                $waiters = qaLockWaiters(DB::connection()->getDatabaseName(),
                    'food_orders', $food->id);
                if ($waiters >= 2) {
                    break;
                }
                if ($running < 2) {
                    throw new RuntimeException('Second request finished before food row lock.');
                }
                curl_multi_select($multi, 0.1);
            } while (microtime(true) < $deadline);
            if ($waiters < 2) {
                throw new RuntimeException('Only '.$waiters.' requests waited on food order '.$food->id.'.');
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
            throw new RuntimeException('Food/refund HTTP race timed out.');
        }

        $statuses = [];
        $responses = [];
        foreach ($handles as $kind => $handle) {
            $statuses[$kind] = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $responses[$kind] = (string) curl_multi_getcontent($handle);
        }
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
    }

    $food->refresh();
    $item->refresh();
    $refund->refresh();
    $capture = $payment->fresh();
    $order = Order::find($food->order_id);
    $ledger = FoodFulfillment::where('food_order_id', $food->id)->get();
    if (! $capture || $capture->status !== 'paid'
        || MoneyAmount::toCents((string) $capture->amount) !== 4000000
        || $capture->paid_at === null || (int) $capture->food_order_id !== $food->id
        || (int) $capture->order_id !== $food->order_id
        || Payment::where('order_id', $food->order_id)->count() !== 1
        || ! $order || $order->status !== 'paid'
        || $refund->settled_at !== null || $refund->settled_by !== null
        || $refund->settlement_reference !== null) {
        throw new RuntimeException('Original capture or refund settlement state changed.');
    }

    $refundWon = $food->status === 'cancelled' && $food->fulfilled_at === null
        && (int) $item->fulfilled_quantity === 0 && $ledger->isEmpty()
        && $refund->status === 'approved' && $refund->approved_at !== null;
    $partial = (int) $item->quantity === 2;
    $deliveryWon = $food->status === 'completed'
        && ($partial ? $food->fulfilled_at === null : $food->fulfilled_at !== null)
        && (int) $item->fulfilled_quantity === 1 && $ledger->count() === 1
        && (int) $ledger->first()->quantity === 1
        && $refund->status === 'pending' && $refund->approved_at === null;
    if (($first === 'refund' && ! $refundWon)
        || ($first === 'delivery' && ! $deliveryWon)) {
        throw new RuntimeException('Inconsistent food/refund outcome for '.$first.': '
            .json_encode(['food' => $food->status, 'fulfilled' => $food->fulfilled_at,
                'item' => $item->fulfilled_quantity, 'ledger' => $ledger->count(),
                'refund' => $refund->status, 'http' => $statuses], JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
    if ($statuses['delivery'] !== 302
        || $statuses['refund'] !== ($refundWon ? 302 : 422)) {
        throw new RuntimeException('Unexpected HTTP outcome: '.json_encode($statuses));
    }
    if ($deliveryWon) {
        $rejection = json_decode($responses['refund'], true);
        if (! is_array($rejection)
            || ($rejection['errors']['refund'][0] ?? null)
                !== 'Đơn đã giao hoặc thiếu chi tiết; cần đối soát thủ công.') {
            throw new RuntimeException('Losing refund request lacked validation error.');
        }
    }
    [$detailStatus, $detail] = qaHttp($sessions['delivery'][0],
        'http://127.0.0.1:8793/admin/food-orders/'.$food->id);
    if ($detailStatus !== 200) {
        throw new RuntimeException('Food detail after race HTTP '.$detailStatus);
    }
    $notices = qaNotifications($detail);
    $deliveryNotices = array_values(array_filter($notices,
        fn ($notice) => in_array($notice['type'] ?? null, ['success', 'error'], true)));
    $expectedNotice = $refundWon
        ? ['type' => 'error', 'message' => 'Combo đã giao đủ hoặc đơn chưa sẵn sàng nhận đồ.']
        : ['type' => 'success', 'message' => 'Đã xác nhận giao 1 phần bắp nước.'];
    if (count($deliveryNotices) !== 1
        || ($deliveryNotices[0]['type'] ?? null) !== $expectedNotice['type']
        || ($deliveryNotices[0]['message'] ?? null) !== $expectedNotice['message']) {
        throw new RuntimeException('Delivery flash contradicts database outcome: '.json_encode($deliveryNotices));
    }

    return ['first' => $first, 'winner' => $refundWon ? 'refund' : 'delivery',
        'delivery_http' => $statuses['delivery'], 'refund_http' => $statuses['refund'],
        'delivery_notice' => $deliveryNotices[0]['type'], 'lock_waiters' => $waiters,
        'food_status' => $food->status, 'refund_status' => $refund->status,
        'item_quantity' => (int) $item->quantity,
        'food_fully_delivered' => $food->fulfilled_at !== null,
        'fulfilled_quantity' => (int) $item->fulfilled_quantity,
        'fulfillment_rows' => $ledger->count()];
}

function qaFoodRefundRemoteSession(int $port, User $user, string $password): array
{
    $base = 'http://127.0.0.1:'.$port;
    $handle = curl_init();
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 3]);
    [$status, $login] = qaHttp($handle, $base.'/login');
    if ($status !== 200) {
        throw new RuntimeException('Remote login page HTTP '.$status);
    }
    [$status] = qaHttp($handle, $base.'/login', 'POST', [
        '_token' => qaCsrf($login), 'email' => $user->email, 'password' => $password,
    ]);
    if ($status !== 302) {
        throw new RuntimeException('Remote user login HTTP '.$status);
    }
    [$status, $home] = qaHttp($handle, $base.'/');
    if ($status !== 200) {
        throw new RuntimeException('Remote user home HTTP '.$status);
    }

    return [$handle, qaCsrf($home)];
}

$servers = [];
$sessions = [];
$remoteSessions = [];
$exitCode = 0;
try {
    $token = strtoupper(bin2hex(random_bytes(8)));
    $cinema = Cinema::create(['name' => 'QA food refund '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $password = bin2hex(random_bytes(16));
    $staff = User::factory()->create(['role' => 'staff',
        'cinema_id' => $cinema->id, 'password' => Hash::make($password)]);
    $manager = User::factory()->create(['role' => 'manager',
        'cinema_id' => $cinema->id, 'password' => Hash::make($password)]);
    $servers = qaStartServers([8793, 8794], $database);
    qaWaitForServers($servers);

    $results = [];
    foreach (['refund', 'delivery', 'partial'] as $scenario) {
        $first = $scenario === 'refund' ? 'refund' : 'delivery';
        [$food, $item, $payment, $refund] = qaFoodRefundFixture($cinema, $manager,
            $token.'-'.$scenario, $scenario === 'partial' ? 2 : 1);
        $sessions['delivery'] = qaSession('http://127.0.0.1:8793',
            $staff->email, $password, '/admin/food-orders/'.$food->id, 'food-detail');
        $sessions['refund'] = qaSession('http://127.0.0.1:8794',
            $manager->email, $password, '/admin/food-orders/'.$food->id, 'food-detail');
        if ($first === 'refund') {
            [$withoutCsrf] = qaHttp($sessions['refund'][0],
                'http://127.0.0.1:8794/admin/food-refunds/'.$refund->id.'/approve',
                'POST', [], ['Accept: application/json']);
            if ($withoutCsrf !== 419 || $refund->fresh()->status !== 'pending') {
                throw new RuntimeException('Refund approval without CSRF was not rejected.');
            }
            [$refreshStatus, $detail] = qaHttp($sessions['refund'][0],
                'http://127.0.0.1:8794/admin/food-orders/'.$food->id);
            if ($refreshStatus !== 200) {
                throw new RuntimeException('Could not refresh CSRF after 419.');
            }
            $sessions['refund'][1] = qaCsrf($detail);
        }
        $results[$scenario] = qaFoodRefundRace($food, $item, $payment,
            $refund, $sessions, $first);
        foreach ($sessions as [$handle]) {
            curl_close($handle);
        }
        $sessions = [];
    }

    $remoteCinema = Cinema::create(['name' => 'QA food refund remote '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $remoteStaff = User::factory()->create(['role' => 'staff',
        'cinema_id' => $remoteCinema->id, 'password' => Hash::make($password)]);
    $remoteManager = User::factory()->create(['role' => 'manager',
        'cinema_id' => $remoteCinema->id, 'password' => Hash::make($password)]);
    $remoteSessions['staff'] = qaFoodRefundRemoteSession(8793, $remoteStaff, $password);
    $remoteSessions['manager'] = qaFoodRefundRemoteSession(8794, $remoteManager, $password);
    [$ownFood, $ownItem] = qaFoodRefundFixture($remoteCinema, $remoteManager,
        $token.'-own-delivery');
    [$ownDelivery] = qaHttp($remoteSessions['staff'][0],
        'http://127.0.0.1:8793/admin/food-orders/'.$ownFood->id.'/items/'.$ownItem->id.'/fulfill',
        'POST', ['_token' => $remoteSessions['staff'][1], 'quantity' => 1],
        ['Accept: application/json']);
    if ($ownDelivery !== 302 || (int) $ownItem->fresh()->fulfilled_quantity !== 1) {
        throw new RuntimeException('Remote staff positive control did not deliver own cinema order.');
    }
    [$ownRefundFood, , , $ownRefund] = qaFoodRefundFixture($remoteCinema, $remoteManager,
        $token.'-own-refund');
    [$ownApproval] = qaHttp($remoteSessions['manager'][0],
        'http://127.0.0.1:8794/admin/food-refunds/'.$ownRefund->id.'/approve',
        'POST', ['_token' => $remoteSessions['manager'][1]],
        ['Accept: application/json']);
    if ($ownApproval !== 302 || $ownRefund->fresh()->status !== 'approved'
        || $ownRefundFood->fresh()->status !== 'cancelled') {
        throw new RuntimeException('Remote manager positive control did not approve own cinema refund.');
    }
    [$remoteDelivery] = qaHttp($remoteSessions['staff'][0],
        'http://127.0.0.1:8793/admin/food-orders/'.$food->id.'/items/'.$item->id.'/fulfill',
        'POST', ['_token' => $remoteSessions['staff'][1], 'quantity' => 1],
        ['Accept: application/json']);
    [$remoteApproval] = qaHttp($remoteSessions['manager'][0],
        'http://127.0.0.1:8794/admin/food-refunds/'.$refund->id.'/approve',
        'POST', ['_token' => $remoteSessions['manager'][1]],
        ['Accept: application/json']);
    if ($remoteDelivery !== 403 || $remoteApproval !== 403) {
        throw new RuntimeException('Cross-cinema food/refund POST was not forbidden: '
            .$remoteDelivery.'/'.$remoteApproval);
    }

    echo json_encode(['database' => $database, 'server_ports' => [8793, 8794],
        'without_csrf_http' => 419, 'cross_cinema_http' => [403, 403],
        'cases' => $results],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'QA food/refund HTTP race failed: '.$error->getMessage().PHP_EOL);
    foreach ($servers as $port => $server) {
        fwrite(STDERR, 'HTTP server '.$port.' recent error output: '
            .substr($server->getErrorOutput(), -900).PHP_EOL);
    }
    $exitCode = 1;
} finally {
    foreach ($sessions as [$handle]) {
        curl_close($handle);
    }
    foreach ($remoteSessions as [$handle]) {
        curl_close($handle);
    }
    foreach ($servers as $server) {
        if ($server->isRunning()) {
            $server->stop(1);
        }
    }
}
exit($exitCode);
