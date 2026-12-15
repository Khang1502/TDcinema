<?php

/** Transactional inventory receipt probe for the isolated MySQL QA clone only. */

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Services\InventoryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

if (PHP_SAPI !== 'cli' || getenv('TD_QA_INVENTORY_RECEIPT') !== '1') {
    fwrite(STDERR, "Refusing inventory receipt probe without explicit QA opt-in.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/http_race_support.php';

$database = qaMysqlDatabaseOrRefuse();
$before = [
    DB::table('inventory_items')->count(),
    DB::table('cinema_stocks')->count(),
    DB::table('inventory_movements')->count(),
];
$cinemaId = DB::table('cinemas')->min('id');
if (! $cinemaId) {
    throw new RuntimeException('MySQL QA has no cinema fixture.');
}

DB::beginTransaction();
try {
    $token = (string) Str::uuid();
    $item = InventoryItem::create(['name' => 'QA receipt '.$token,
        'unit' => 'gram', 'active' => true]);
    $arguments = [(int) $cinemaId, $item->id, 2500, 'receipt',
        'qa-receipt-'.$token, null, 'QA nhập theo chứng từ',
        '125000.25', 'QA-NK-'.$token];
    $service = app(InventoryService::class);
    $first = $service->move(...$arguments);
    $again = $service->move(...$arguments);
    $stock = DB::table('cinema_stocks')->where('cinema_id', $cinemaId)
        ->where('inventory_item_id', $item->id)->value('quantity_milli');
    if ($first->id !== $again->id || (int) $stock !== 2500
        || $first->purchase_total_amount !== '125000.25'
        || $first->document_reference !== 'QA-NK-'.$token
        || InventoryMovement::where('event_key', $arguments[4])->count() !== 1) {
        throw new RuntimeException('MySQL QA receipt evidence or replay is inconsistent.');
    }
    $arguments[7] = '125000.26';
    try {
        $service->move(...$arguments);
        throw new RuntimeException('Changed receipt evidence was accepted on replay.');
    } catch (ValidationException $exception) {
        if (! isset($exception->errors()['event_key'])) {
            throw $exception;
        }
    }
} finally {
    DB::rollBack();
}

$after = [
    DB::table('inventory_items')->count(),
    DB::table('cinema_stocks')->count(),
    DB::table('inventory_movements')->count(),
];
if ($before !== $after) {
    throw new RuntimeException('MySQL QA probe left stock fixture rows behind.');
}

echo json_encode(['database' => $database, 'receipt_total' => '125000.25',
    'quantity_milli' => 2500, 'same_event_replayed_once' => true,
    'changed_evidence_rejected' => true, 'fixture_rolled_back' => true],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
