<?php

/** Read-only membership audit probe for the isolated MySQL QA server. */

use App\Services\MembershipPointReconciliationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/http_race_support.php';

if (PHP_SAPI !== 'cli' || getenv('TD_QA_MEMBER_AUDIT') !== '1') {
    fwrite(STDERR, "Refusing membership audit probe without explicit QA opt-in.\n");
    exit(2);
}

$database = qaMysqlDatabaseOrRefuse();
$before = [
    'users' => DB::table('users')->count(),
    'user_points' => DB::table('users')->sum('points'),
    'ledger' => DB::table('membership_transactions')->count(),
    'ledger_points' => DB::table('membership_transactions')->sum('points'),
    'invoices' => DB::table('invoices')->count(),
    'invoice_points' => DB::table('invoices')->sum('points_earned'),
];

$report = app(MembershipPointReconciliationService::class)->report();
$after = [
    'users' => DB::table('users')->count(),
    'user_points' => DB::table('users')->sum('points'),
    'ledger' => DB::table('membership_transactions')->count(),
    'ledger_points' => DB::table('membership_transactions')->sum('points'),
    'invoices' => DB::table('invoices')->count(),
    'invoice_points' => DB::table('invoices')->sum('points_earned'),
];
if ($before !== $after || $report['database'] !== $database) {
    throw new RuntimeException('Membership QA audit changed data or used the wrong database.');
}

$rejectedReadCommitted = false;
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
try {
    app(MembershipPointReconciliationService::class)->report();
} catch (RuntimeException $exception) {
    $rejectedReadCommitted = str_contains($exception->getMessage(), 'REPEATABLE READ');
} finally {
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
}
if (! $rejectedReadCommitted) {
    throw new RuntimeException('Membership audit accepted READ COMMITTED on MySQL QA.');
}

echo json_encode([
    'database' => $database,
    'totals' => $report['totals'],
    'issue_counts' => array_map(fn ($issue) => $issue['count'], $report['issues']),
    'unchanged' => true,
    'read_committed_rejected' => true,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
