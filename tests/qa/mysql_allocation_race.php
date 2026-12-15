<?php

/**
 * Disposable MySQL QA clone only. Never point this at the source database.
 * TD_QA_ALLOCATION_RACE=1 DB_CONNECTION=mysql DB_DATABASE=tdcinema_qa_...
 * DB_PORT=3318 php tests/qa/mysql_allocation_race.php
 */

use App\Http\Controllers\Admin\RefundController;
use App\Models\{Cinema, Movie, Order, Payment, PaymentAllocation, RefundRequest, Room, Seat, Showtime, Ticket, User};
use App\Services\{MembershipService, PaymentAllocationService, RevenueReportService};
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
if (PHP_SAPI !== 'cli' || getenv('TD_QA_ALLOCATION_RACE') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
    || getenv('DB_PORT') !== '3318') {
    fwrite(STDERR, "Refusing allocation race test outside the disposable MySQL QA clone.\n");
    exit(2);
}

function raceAction(string $kind, int $paymentId, int $targetId, int $actorId): void
{
    $actor = User::findOrFail($actorId);
    if ($kind === 'allocation') {
        $ticketIds = Ticket::where('order_id', Payment::findOrFail($paymentId)->order_id)
            ->orderBy('id')->pluck('id');
        if ($ticketIds->count() !== 2) throw new RuntimeException('QA allocation fixture changed.');
        app(PaymentAllocationService::class)->allocate($paymentId,
            $ticketIds->map(fn ($id) => ['kind' => 'ticket', 'target_id' => $id,
                'amount' => '60000.00'])->all(), $actor,
            'QA-RACE-ALLOCATION', 'Đối chiếu hai ghế trên bản sao QA');
        return;
    }

    $request = Request::create('/admin/refunds/'.$targetId.'/'.($kind === 'approve' ? 'approve' : 'settle'),
        'POST', $kind === 'settle' ? ['settlement_reference' => 'QA-RACE-SETTLED'] : []);
    $request->setUserResolver(fn () => $actor);
    $controller = app(RefundController::class);
    $refund = RefundRequest::findOrFail($targetId);
    if ($kind === 'approve') {
        $controller->approve($request, $refund, app(MembershipService::class));
    } elseif ($kind === 'settle') {
        $controller->settle($request, $refund);
    } else {
        throw new RuntimeException('Unknown QA race case.');
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$kind, $mode, $paymentId, $targetId, $actorId, $barrier] = array_slice($argv, 2) + array_fill(0, 6, '');
    $started = microtime(true);
    try {
        if ($mode === 'hold') {
            DB::transaction(function () use ($kind, $paymentId, $targetId, $actorId, $barrier) {
                Payment::whereKey((int) $paymentId)->lockForUpdate()->firstOrFail();
                file_put_contents($barrier, 'locked');
                usleep(2000000);
                raceAction($kind, (int) $paymentId, (int) $targetId, (int) $actorId);
            }, 1);
        } elseif ($mode === 'contend') {
            raceAction($kind, (int) $paymentId, (int) $targetId, (int) $actorId);
        } else {
            throw new RuntimeException('Unknown QA worker mode.');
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

function runAllocationRace(string $kind, int $paymentId, int $targetId, int $actorId, string $token): array
{
    $barrier = base_path('storage/app/qa/allocation-race-'.$token.'-'.$kind);
    if (file_exists($barrier)) throw new RuntimeException('QA race barrier already exists.');
    $env = ['TD_QA_ALLOCATION_RACE' => '1', 'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => DB::connection()->getDatabaseName(), 'DB_PORT' => '3318'];
    $make = fn ($mode) => new Process([PHP_BINARY, __FILE__, 'worker', $kind, $mode,
        (string) $paymentId, (string) $targetId, (string) $actorId, $barrier], base_path(), $env);
    $holder = $make('hold');
    $contender = $make('contend');
    $holder->setTimeout(20);
    $contender->setTimeout(20);

    try {
        $holder->start();
        $deadline = microtime(true) + 7;
        while (! file_exists($barrier) && microtime(true) < $deadline && $holder->isRunning()) usleep(20000);
        if (! file_exists($barrier)) {
            throw new RuntimeException('Holding worker did not acquire payment lock: '.$holder->getErrorOutput());
        }
        $contender->start();
        $holder->wait();
        $contender->wait();
        $first = json_decode(trim($holder->getOutput()), true);
        $second = json_decode(trim($contender->getOutput()), true);
        if (($first['status'] ?? null) !== 'success' || ($second['status'] ?? null) !== 'rejected'
            || ($second['elapsed_ms'] ?? 0) < 400) {
            throw new RuntimeException('Unexpected QA race outcome: '.json_encode([$first, $second,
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
    $cinema = Cinema::create(['name' => 'QA allocation '.$token,
        'address' => 'QA only', 'city' => 'QA']);
    $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'QA room '.$token,
        'type' => '2D', 'status' => 'active']);
    $movie = Movie::create(['title' => 'QA allocation '.$token,
        'duration' => 90, 'status' => 'now_showing']);
    $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
        'start_time' => now()->addDays(3), 'end_time' => now()->addDays(3)->addHours(2),
        'base_price' => '60000.00', 'status' => 'active']);
    $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
        'status' => 'paid', 'total_amount' => '120000.00']);
    $actor = User::factory()->create(['role' => 'admin']);
    $customer = User::factory()->create();
    $tickets = collect([1, 2])->map(function ($number) use ($room, $showtime, $order, $customer) {
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'Z',
            'seat_number' => $number, 'seat_type' => 'normal', 'status' => 1]);
        return Ticket::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => '60000.00', 'status' => 'confirmed', 'booked_at' => now()]);
    });
    $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $tickets[0]->id,
        'amount' => '120000.00', 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);

    $allocationRace = runAllocationRace('allocation', $payment->id, 0, $actor->id, $token);
    if (PaymentAllocation::where('payment_id', $payment->id)->count() !== 2
        || (float) PaymentAllocation::where('payment_id', $payment->id)->sum('amount') !== 120000.0
        || (float) $payment->fresh()->amount !== 120000.0) {
        throw new RuntimeException('Allocation ledger or original capture changed unexpectedly.');
    }

    $refunds = collect([1, 2])->map(fn () => RefundRequest::create([
        'order_id' => $order->id, 'ticket_id' => $tickets[0]->id,
        'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
        'amount' => '60000.00', 'status' => 'pending', 'reason' => 'QA race duplicate request',
    ]));
    $approvalRace = runAllocationRace('approve', $payment->id, $refunds[0]->id, $actor->id, $token);
    if ($refunds[0]->fresh()->status !== 'approved'
        || $refunds[1]->fresh()->status !== 'pending'
        || $tickets[0]->fresh()->status !== 'cancelled') {
        throw new RuntimeException('QA refund approval state is incorrect.');
    }
    $settlementRace = runAllocationRace('settle', $payment->id, $refunds[0]->id, $actor->id, $token);
    if ($refunds[0]->fresh()->status !== 'succeeded'
        || RefundRequest::where('payment_id', $payment->id)->where('status', 'succeeded')->count() !== 1
        || (float) RefundRequest::where('payment_id', $payment->id)->where('status', 'succeeded')->sum('amount') !== 60000.0) {
        throw new RuntimeException('QA refund settlement or amount is incorrect.');
    }

    $report = app(RevenueReportService::class)->build([
        'from' => now()->toDateString(), 'to' => now()->toDateString(),
        'movie_id' => null, 'cinema_id' => $cinema->id,
    ]);
    if ((float) $report['summary']['received'] !== 120000.0
        || (float) $report['summary']['refunded'] !== 60000.0
        || (float) $report['summary']['revenue'] !== 60000.0
        || (int) $report['summary']['paid_transactions'] !== 1
        || (int) $report['summary']['refunded_transactions'] !== 1) {
        throw new RuntimeException('QA MySQL report does not reconcile the allocated capture and refund.');
    }

    echo json_encode(['database' => $database, 'cinema_id' => $cinema->id,
        'payment_id' => $payment->id,
        'ticket_ids' => $tickets->pluck('id')->all(), 'allocation' => $allocationRace,
        'approval' => $approvalRace, 'settlement' => $settlementRace,
        'allocated_amount' => '120000.00', 'settled_refund' => '60000.00',
        'report' => ['received' => $report['summary']['received'],
            'refunded' => $report['summary']['refunded'],
            'revenue' => $report['summary']['revenue'],
            'paid_transactions' => $report['summary']['paid_transactions']]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'QA allocation race failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}
