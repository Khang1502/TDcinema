<?php

namespace App\Console\Commands;

use App\Models\Cinema;
use App\Models\CinemaStock;
use App\Models\InventoryItem;
use App\Services\InventoryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefillCinemaInventory extends Command
{
    protected $signature = 'inventory:refill-all-cinemas
        {--target=150 : Mức tồn mục tiêu cho mỗi mặt hàng ở mỗi rạp}
        {--dry-run : Chỉ xem số lượng cần bổ sung}';

    protected $description = 'Bổ sung tồn cho tất cả rạp hoạt động bằng bút toán nhập kho';

    public function handle(InventoryService $inventory): int
    {
        $input = (string) $this->option('target');
        if (! ctype_digit($input) || (int) $input < 1 || (int) $input > 1_000_000_000) {
            $this->error('Mức tồn phải là số nguyên từ 1 đến 1.000.000.000.');
            return self::FAILURE;
        }

        $targetMilli = (int) $input * 1000;
        $cinemas = Cinema::where('status', 'active')->orderBy('id')->get(['id', 'name']);
        $items = InventoryItem::where('active', true)->orderBy('id')->get(['id', 'name']);
        if ($cinemas->isEmpty() || $items->isEmpty()) {
            $this->error('Chưa có rạp hoặc mặt hàng kho đang hoạt động.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $runId = (string) Str::uuid();
        $updated = 0;
        $unchanged = 0;
        $addedMilli = 0;
        foreach ($cinemas as $cinema) {
            foreach ($items as $item) {
                $delta = DB::transaction(function () use ($cinema, $item, $targetMilli, $inventory, $dryRun, $runId) {
                    if (! $dryRun) {
                        DB::table('cinema_stocks')->insertOrIgnore([
                            'cinema_id' => $cinema->id, 'inventory_item_id' => $item->id,
                            'quantity_milli' => 0, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                    $stock = CinemaStock::where('cinema_id', $cinema->id)
                        ->where('inventory_item_id', $item->id)
                        ->when(! $dryRun, fn ($query) => $query->lockForUpdate())->first();
                    $delta = max(0, $targetMilli - (int) ($stock?->quantity_milli ?? 0));
                    if ($delta > 0 && ! $dryRun) {
                        $inventory->move((int) $cinema->id, (int) $item->id, $delta,
                            'receipt', "refill-{$runId}-{$cinema->id}-{$item->id}", null,
                            'Bổ sung tồn kho toàn hệ thống đến mức '.$this->option('target').' đơn vị');
                    }
                    return $delta;
                }, 3);
                if ($delta > 0) {
                    $updated++;
                    $addedMilli += $delta;
                } else {
                    $unchanged++;
                }
            }
        }

        $this->info(($dryRun ? 'Cần bổ sung' : 'Đã bổ sung')." {$updated} dòng tồn ở {$cinemas->count()} rạp; "
            ."{$unchanged} dòng đã đủ mức {$input}.");
        $quantity = number_format(intdiv($addedMilli, 1000), 0, ',', '.');
        if ($addedMilli % 1000 !== 0) {
            $quantity .= ','.rtrim(str_pad((string) ($addedMilli % 1000), 3, '0', STR_PAD_LEFT), '0');
        }
        $this->line('Tổng lượng nhập: '.$quantity.' đơn vị.');
        return self::SUCCESS;
    }
}
