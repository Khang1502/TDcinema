<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('food_recipe_ingredients', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('food_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity_milli');
            $table->timestamps();
            $table->unique(['food_item_id', 'inventory_item_id']);
        });
        Schema::table('food_order_items', function (Blueprint $table) {
            $table->json('recipe_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('food_recipe_ingredients')->exists()
            || DB::table('food_order_items')->whereNotNull('recipe_snapshot')->exists()) {
            throw new RuntimeException('Recipe or sold order snapshot exists; rollback would lose evidence.');
        }
        Schema::table('food_order_items', fn (Blueprint $table) => $table->dropColumn('recipe_snapshot'));
        Schema::dropIfExists('food_recipe_ingredients');
    }
};