<?php

/**
 * Run only against a disposable, migrated MySQL QA clone:
 * TD_QA_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_... php tests/qa/mysql_race.php
 */

use App\Models\Cinema;
use App\Models\CinemaStock;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Movie;
use App\Models\Promotion;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PromotionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (PHP_SAPI !== 'cli' || getenv('TD_QA_RACE') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)) {
    fwrite(STDERR, "Refusing race test outside an explicitly enabled MySQL QA database.\n");
    exit(2);
}

if (($argv[1] ?? '') === 'worker') {
    $kind = $argv[2] ?? '';
    $mode = $argv[3] ?? '';
    $first = (int) ($argv[4] ?? 0);
    $second = (int) ($argv[5] ?? 0);
    $eventKey = $argv[6] ?? '';
    $barrier = $argv[7] ?? '';
    $started = microtime(true);
    try {
        $act = function () use ($kind, $first, $second, $eventKey): void {
            if ($kind === 'inventory') {
                app(InventoryService::class)->move($first, $second, -1000,
                    'sale', $eventKey, null, 'QA race stock');
            } elseif ($kind === 'promotion') {
                app(PromotionService::class)->consume(Promotion::findOrFail($first), 10000);
            } elseif ($kind === 'ticket') {
                Ticket::create([
                    'user_id' => User::query()->value('id'),
                    'showtime_id' => $first, 'seat_id' => $second,
                    'price' => '80000.00', 'qr_code' => $eventKey,
                    'status' => 'confirmed', 'booked_at' => now(),
                ]);
            } else {
                throw new RuntimeException('Unknown race case.');
            }
        };

        if ($mode === 'hold') {
            DB::transaction(function () use ($kind, $first, $second, $barrier, $act): void {
                if ($kind === 'ticket') {
                    // Keep the unique index entry uncommitted while the other process inserts.
                    $act();
                    file_put_contents($barrier, 'inserted');
                    usleep(2000000);

                    return;
                }
                $row = $kind === 'inventory'
                    ? DB::table('cinema_stocks')->where('cinema_id', $first)
                        ->where('inventory_item_id', $second)->lockForUpdate()->first()
                    : DB::table('promotions')->where('id', $first)->lockForUpdate()->first();
                if (! $row) {
                    throw new RuntimeException('QA fixture disappeared.');
                }
                file_put_contents($barrier, 'locked');
                usleep(2000000);
                $act();
            }, 1);
        } elseif ($mode === 'contend') {
            $act();
        } else {
            throw new RuntimeException('Unknown worker mode.');
        }
        $status = 'success';
        $exit = 0;
    } catch (ValidationException) {
        $status = 'rejected';
        $exit = 3;
    } catch (QueryException $error) {
        $status = $kind === 'ticket' && (int) ($error->errorInfo[1] ?? 0) === 1062
            ? 'rejected' : 'error:query';
        $exit = $status === 'rejected' ? 3 : 1;
    } catch (Throwable $error) {
        $status = 'error:'.get_class($error);
        $exit = 1;
    }

    echo json_encode(['status' => $status,
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000)]).PHP_EOL;
    exit($exit);
}

function runRace(string $kind, int $first, int $second, string $token): array
{
    $barrier = base_path('storage/app/qa/race-barrier-'.$token.'-'.$kind);
    if (file_exists($barrier)) {
        throw new RuntimeException('QA race barrier already exists.');
    }
    $env = ['TD_QA_RACE' => '1', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::connection()->getDatabaseName()];
    $worker = fn (string $mode) => new Process([
        PHP_BINARY, __FILE__, 'worker', $kind, $mode, (string) $first, (string) $second,
        'qa-race-'.$token.'-'.$kind.'-'.$mode, $barrier,
    ], base_path(), $env);
    $holder = $worker('hold');
    $contender = $worker('contend');
    $holder->setTimeout(15);
    $contender->setTimeout(15);

    try {
        $holder->start();
        $deadline = microtime(true) + 6;
        while (! file_exists($barrier) && microtime(true) < $deadline && $holder->isRunning()) {
            usleep(20000);
        }
        if (! file_exists($barrier)) {
            throw new RuntimeException('Holding worker did not acquire the QA row lock.');
        }
        $contender->start();
        $holder->wait();
        $contender->wait();
        $firstResult = json_decode(trim($holder->getOutput()), true);
        $secondResult = json_decode(trim($contender->getOutput()), true);
        if (($firstResult['status'] ?? null) !== 'success'
            || ($secondResult['status'] ?? null) !== 'rejected'
            || ($secondResult['elapsed_ms'] ?? 0) < 400) {
            throw new RuntimeException('Concurrent QA outcome did not prove one committed sale and one lock-waited rejection: '
                .json_encode([$firstResult, $secondResult]));
        }

        return [$firstResult, $secondResult];
    } finally {
        if ($holder->isRunning()) $holder->stop(1);
        if ($contender->isRunning()) $contender->stop(1);
        if (file_exists($barrier)) unlink($barrier);
    }
}

try {
    $token = substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 16);
    $cinema = Cinema::create(['name' => 'QA race '.$token, 'address' => 'QA only', 'city' => 'QA']);
    $item = InventoryItem::create(['name' => 'QA race SKU '.$token, 'unit' => 'piece', 'active' => true]);
    app(InventoryService::class)->move($cinema->id, $item->id, 1000,
        'receipt', 'qa-race-'.$token.'-opening', null, 'QA opening stock');
    $inventoryRace = runRace('inventory', $cinema->id, $item->id, $token);
    if ((int) CinemaStock::where('cinema_id', $cinema->id)->where('inventory_item_id', $item->id)->value('quantity_milli') !== 0
        || InventoryMovement::where('cinema_id', $cinema->id)->where('inventory_item_id', $item->id)->count() !== 2) {
        throw new RuntimeException('QA inventory final balance or ledger is incorrect.');
    }

    $promotion = Promotion::create([
        'name' => 'QA race '.$token, 'code' => 'QARACE'.strtoupper($token),
        'type' => 'fixed', 'value' => 10000, 'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->addDay()->toDateString(), 'usage_limit' => 1,
        'status' => 'active', 'budget_limit_amount' => 10000, 'budget_spent_amount' => 0,
    ]);
    $promotionRace = runRace('promotion', $promotion->id, 0, $token);
    $promotion->refresh();
    if ($promotion->usage_limit !== 0 || $promotion->budget_spent_amount !== 10000) {
        throw new RuntimeException('QA promotion final use or budget is incorrect.');
    }

    $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'QA race room '.$token,
        'type' => '2D', 'total_seats' => 1, 'status' => 'active']);
    $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'Z', 'seat_number' => 1,
        'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
    $showtime = Showtime::create(['movie_id' => Movie::query()->value('id'), 'room_id' => $room->id,
        'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHours(3),
        'base_price' => '80000.00', 'status' => 'active']);
    $ticketRace = runRace('ticket', $showtime->id, $seat->id, $token);
    if (Ticket::where('showtime_id', $showtime->id)->where('seat_id', $seat->id)
        ->where('active_claim', 1)->count() !== 1) {
        throw new RuntimeException('QA seat race created more than one active ticket.');
    }

    echo json_encode([
        'database' => $database, 'cinema_id' => $cinema->id,
        'inventory_item_id' => $item->id, 'promotion_id' => $promotion->id,
        'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
        'inventory' => $inventoryRace, 'promotion' => $promotionRace, 'ticket' => $ticketRace,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'QA race failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}
