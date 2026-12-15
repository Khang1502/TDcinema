<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([['food_order_id', 'food_orders'], ['food_item_id', 'food_items']] as [$column, $parent]) {
            $foreign = collect(Schema::getForeignKeys('food_order_items'))
                ->first(fn (array $key) => $key['columns'] === [$column]);
            if ($foreign && in_array(strtolower($foreign['on_delete']), ['restrict', 'no action'], true)) {
                continue;
            }
            $hasOrphan = DB::table('food_order_items')
                ->leftJoin($parent, $parent.'.id', '=', 'food_order_items.'.$column)
                ->whereNull($parent.'.id')->exists();
            if ($hasOrphan) {
                logger()->warning('Skipped food history foreign key with orphaned records',
                    ['column' => $column, 'parent' => $parent]);
                continue;
            }
            Schema::table('food_order_items', function (Blueprint $table) use ($foreign, $column, $parent) {
                if ($foreign) $table->dropForeign(DB::getDriverName() === 'sqlite' ? [$column] : $foreign['name']);
                $table->foreign($column)->references('id')->on($parent)->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('food_order_items')->exists()) {
            throw new RuntimeException('Không đổi FK bắp nước lịch sử về CASCADE khi đã có dòng hàng.');
        }

        Schema::table('food_order_items', function (Blueprint $table) {
            $table->dropForeign(['food_order_id']);
            $table->dropForeign(['food_item_id']);
            $table->foreign('food_order_id')->references('id')->on('food_orders')->cascadeOnDelete();
            $table->foreign('food_item_id')->references('id')->on('food_items')->cascadeOnDelete();
        });
    }
};
