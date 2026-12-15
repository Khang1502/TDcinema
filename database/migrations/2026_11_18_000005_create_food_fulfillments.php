<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('food_fulfillments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->foreignId('food_order_id')->constrained('food_orders')->restrictOnDelete();
            $table->foreignId('food_order_item_id')->constrained('food_order_items')->restrictOnDelete();
            $table->foreignId('fulfilled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cinema_id')->nullable()->constrained('cinemas')->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('mode', 16);
            $table->timestamp('fulfilled_at');
            $table->timestamps();
            $table->index(['food_order_id', 'fulfilled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('food_fulfillments');
    }
};
