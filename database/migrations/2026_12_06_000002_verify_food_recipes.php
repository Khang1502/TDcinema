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
            $table->timestamp('inventory_recipe_verified_at')->nullable();
            $table->foreignId('inventory_recipe_verified_by')->nullable()
                ->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('food_items')->whereNotNull('inventory_recipe_verified_at')->exists()) {
            throw new RuntimeException('Verified recipes exist; rollback would erase approval evidence.');
        }
        Schema::table('food_items', function (Blueprint $table) {
            $table->dropForeign(['inventory_recipe_verified_by']);
            $table->dropColumn(['inventory_recipe_verified_at', 'inventory_recipe_verified_by']);
        });
    }
};