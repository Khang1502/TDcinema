<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('food_items', function (Blueprint $table) {
            $table->decimal('cost_price', 12, 2)->nullable();
        });
        Schema::table('food_order_items', function (Blueprint $table) {
            $table->decimal('unit_cost_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('food_items')->whereNotNull('cost_price')->exists()
            || DB::table('food_order_items')->whereNotNull('unit_cost_price')->exists()) {
            throw new RuntimeException('Standard food cost has been saved; rollback would erase financial evidence.');
        }
        Schema::table('food_order_items', fn (Blueprint $table) => $table->dropColumn('unit_cost_price'));
        Schema::table('food_items', fn (Blueprint $table) => $table->dropColumn('cost_price'));
    }
};
