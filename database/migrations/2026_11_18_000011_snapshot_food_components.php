<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('food_items', function (Blueprint $table) {
            $table->json('components')->nullable();
        });
        Schema::table('food_order_items', function (Blueprint $table) {
            $table->string('product_name', 150)->nullable();
            $table->json('components_snapshot')->nullable();
        });
        Schema::table('food_fulfillments', function (Blueprint $table) {
            $table->unsignedTinyInteger('component_index')->nullable();
            $table->string('component_name', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('food_fulfillments', fn (Blueprint $table) => $table->dropColumn(['component_index', 'component_name']));
        Schema::table('food_order_items', fn (Blueprint $table) => $table->dropColumn(['product_name', 'components_snapshot']));
        Schema::table('food_items', fn (Blueprint $table) => $table->dropColumn('components'));
    }
};
