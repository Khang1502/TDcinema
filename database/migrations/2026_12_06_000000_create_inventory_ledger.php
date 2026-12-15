<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('unit', 24);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('cinema_stocks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('cinema_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity_milli')->default(0);
            $table->timestamps();
            $table->unique(['cinema_id', 'inventory_item_id']);
        });
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('cinema_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event_key', 120)->unique();
            $table->string('type', 30);
            $table->bigInteger('delta_milli');
            $table->unsignedBigInteger('balance_after_milli');
            $table->string('reason', 255);
            $table->timestamp('created_at');
            $table->index(['cinema_id', 'inventory_item_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_items')
            && (\Illuminate\Support\Facades\DB::table('inventory_items')->exists()
                || \Illuminate\Support\Facades\DB::table('cinema_stocks')->exists()
                || \Illuminate\Support\Facades\DB::table('inventory_movements')->exists())) {
            throw new RuntimeException('Inventory history or catalog exists; rollback would destroy stock evidence.');
        }
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('cinema_stocks');
        Schema::dropIfExists('inventory_items');
    }
};