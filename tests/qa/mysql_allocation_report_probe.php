<?php

/** Read-only check of a known disposable QA fixture after report changes. */

use App\Services\RevenueReportService;
use App\Http\Controllers\Admin\DashboardController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = DB::connection()->getDatabaseName();
if (PHP_SAPI !== 'cli' || getenv('TD_QA_ALLOCATION_REPORT_PROBE') !== '1'
    || DB::getDriverName() !== 'mysql'
    || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
    || getenv('DB_PORT') !== '3318') {
    fwrite(STDERR, "Refusing report probe outside the disposable MySQL QA clone.\n");
    exit(2);
}

$cinemaId = filter_var(getenv('TD_QA_BUCKET_CINEMA_ID'), FILTER_VALIDATE_INT);
if (! $cinemaId) {
    fwrite(STDERR, "Missing QA cinema fixture ID.\n");
    exit(2);
}

$filters = ['from' => '2026-12-07', 'to' => '2026-12-07',
    'movie_id' => null, 'cinema_id' => $cinemaId];
$report = app(RevenueReportService::class)->build($filters);
$summary = $report['summary'];
$actual = [
    'database' => $database,
    'cinema_id' => $cinemaId,
    'unallocated_captures' => $summary['unallocated_captures'],
    'unallocated_received' => $summary['unallocated_received'],
    'ticket_received' => $summary['received'],
    'food_received' => $summary['food_received'],
    'movie_revenue' => $report['movies']->sum('revenue'),
];
$managerEmail = getenv('TD_QA_BUCKET_MANAGER_EMAIL');
if ($managerEmail) {
    $manager = User::where('email', $managerEmail)->firstOrFail();
    $request = Request::create('/admin/dashboard', 'GET');
    $request->setUserResolver(fn () => $manager);
    $view = app(DashboardController::class)->index($request, app(RevenueReportService::class));
    $stats = $view->getData()['stats'];
    $actual['dashboard_unallocated_revenue'] = $stats['unallocated_revenue'];
    $actual['dashboard_paid_transactions'] = $stats['paid_transactions'];
    $actual['dashboard_transactions'] = $stats['transactions'];
}
echo json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;

if ($actual['unallocated_captures'] !== 1
    || (float) $actual['unallocated_received'] !== 120000.0
    || (float) $actual['ticket_received'] !== 0.0
    || (float) $actual['food_received'] !== 0.0
    || (float) $actual['movie_revenue'] !== 0.0
    || ($managerEmail && ((float) $actual['dashboard_unallocated_revenue'] !== 120000.0
        || (float) $actual['dashboard_paid_transactions'] !== 1.0
        || (float) $actual['dashboard_transactions'] !== 1.0))) {
    exit(1);
}
