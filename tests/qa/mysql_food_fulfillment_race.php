<?php

/**
 * Disposable MySQL QA clone only. Two processes try to deliver the same unit.
 * TD_QA_FOOD_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_PORT=3318 php tests/qa/mysql_food_fulfillment_race.php
 */

use App\Http\Controllers\Admin\CounterFoodOrderController;
use App\Models\{Cinema, FoodFulfillment, FoodItem, FoodOrder, FoodOrderItem, Order, Payment, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (PHP_SAPI !== 'cli' || getenv('TD_QA_FOOD_RACE') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
    || getenv('DB_PORT') !== '3318') {
    fwrite(STDERR, "Refusing food race test outside the disposable MySQL QA clone.\n");
    exit(2);
}

function deliverQaFood(string $kind, int $orderId, int $itemId, int $actorId): string
{
    $actor = User::findOrFail($actorId);
    $request = Request::create('/admin/food-orders/'.$orderId.'/fulfill', 'POST', ['quantity' => 1]);
    $request->setUserResolver(fn () => $actor);
    $controller = app(CounterFoodOrderController::class);
    $order = FoodOrder::findOrFail($orderId);
    $item = FoodOrderItem::findOrFail($itemId);
    $response = match ($kind) {
        'all' => $controller->fulfill($request, $order),
        'item' => $controller->fulfillItem($request, $order, $item),
        'component' => $controller->fulfillComponent($request, $order, $item, 0),
        default => throw new RuntimeException('Unknown QA food race kind.'),
    };
    $session = $response->getSession();

    return $session?->get('success') ? 'success' : ($session?->get('error') ? 'rejected' : 'unknown');
}

if (($argv[1] ?? '') === 'worker') {
    [$kind, $mode, $orderId, $itemId, $actorId, $barrier] = array_slice($argv, 2) + array_fill(0, 6, '');
    $started = microtime(true);
    try {
        if ($mode === 'hold') {
            $status = DB::transaction(function () use ($kind, $orderId, $itemId, $actorId, $barrier) {
                FoodOrder::whereKey((int) $orderId)->lockForUpdate()->firstOrFail();
                file_put_contents($barrier, 'locked');
                usleep(2000000);

                return deliverQaFood($kind, (int) $orderId, (int) $itemId, (int) $actorId);
            }, 1);
        } elseif ($mode === 'contend') {
            $status = deliverQaFood($kind, (int) $orderId, (int) $itemId, (int) $actorId);
        } else {
            throw new RuntimeException('Unknown QA food worker mode.');
        }
        $exit = $status === 'success' ? 0 : ($status === 'rejected' ? 3 : 1);
    } catch (Throwable $error) {
        $status = 'error:'.get_class($error).':'.$error->getMessage();
        $exit = 1;
    }
    echo json_encode(['status' => $status,
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000)]).PHP_EOL;
    exit($exit);
}

function runQaFoodRace(string $kind, int $orderId, int $itemId, int $actorId, string $token): array
{
    $barrier = base_path('storage/app/qa/food-race-'.$token.'-'.$kind);
    if (file_exists($barrier)) throw new RuntimeException('QA food race barrier already exists.');
    $env = ['TD_QA_FOOD_RACE' => '1', 'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => DB::connection()->getDatabaseName(), 'DB_PORT' => '3318'];
    $make = fn ($mode) => new Process([PHP_BINARY, __FILE__, 'worker', $kind, $mode,
        (string) $orderId, (string) $itemId, (string) $actorId, $barrier], base_path(), $env);
    $holder = $make('hold');
    $contender = $make('contend');
    $holder->setTimeout(20);
    $contender->setTimeout(20);

    try {
        $holder->start();
        $deadline = microtime(true) + 7;
        while (! file_exists($barrier) && microtime(true) < $deadline && $holder->isRunning()) usleep(20000);
        if (! file_exists($barrier)) {
            throw new RuntimeException('Holder did not lock food order: '.$holder->getErrorOutput());
        }
        $contender->start();
        $holder->wait();
        $contender->wait();
        $first = json_decode(trim($holder->getOutput()), true);
        $second = json_decode(trim($contender->getOutput()), true);
        if (($first['status'] ?? null) !== 'success' || ($second['status'] ?? null) !== 'rejected'
            || ($second['elapsed_ms'] ?? 0) < 400) {
            throw new RuntimeException('Unexpected food race outcome: '.json_encode([$first, $second,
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
    $cinema = Cinema::create(['name' => 'QA food race '.$token, 'address' => 'QA only', 'city' => 'QA']);
    $actor = User::factory()->create(['role' => 'admin']);
    $result = [];
    foreach (['all', 'item', 'component'] as $kind) {
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => '40000.00']);
        $foodOrder = FoodOrder::create(['order_id' => $order->id,
            'total_price' => '40000.00', 'status' => 'completed',
            'pickup_code' => 'QA-FOOD-'.$token.'-'.$kind]);
        $food = FoodItem::create(['name' => 'QA food '.$token.' '.$kind,
            'price' => '40000.00', 'status' => 'available']);
        $item = $foodOrder->items()->create(['food_item_id' => $food->id,
            'quantity' => 1, 'price' => '40000.00', 'fulfilled_quantity' => 0,
            'components_snapshot' => $kind === 'component'
                ? [['name' => 'Bắp QA', 'quantity' => 1, 'fulfilled' => 0]] : null]);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $foodOrder->id,
            'amount' => '40000.00', 'method' => 'bank_transfer',
            'status' => 'paid', 'paid_at' => now()]);

        $race = runQaFoodRace($kind, $foodOrder->id, $item->id, $actor->id, $token);
        $freshItem = $item->fresh();
        $ledger = FoodFulfillment::where('food_order_id', $foodOrder->id)->get();
        if ($ledger->count() !== 1 || (int) $ledger->sum('quantity') !== 1
            || (int) $freshItem->fulfilled_quantity !== 1
            || $foodOrder->fresh()->fulfilled_at === null
            || ($kind === 'component' && (int) $freshItem->components_snapshot[0]['fulfilled'] !== 1)) {
            throw new RuntimeException('Food fulfillment ledger or quantity is inconsistent for '.$kind.'.');
        }
        $result[$kind] = ['food_order_id' => $foodOrder->id,
            'item_id' => $item->id, 'workers' => $race,
            'ledger_rows' => $ledger->count(), 'fulfilled_quantity' => $freshItem->fulfilled_quantity];
    }

    echo json_encode(['database' => $database, 'cinema_id' => $cinema->id,
        'cases' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'QA food race failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}
