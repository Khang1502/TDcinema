<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_item_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('old_name', 150);
            $table->string('new_name', 150);
            $table->string('old_unit', 24);
            $table->string('new_unit', 24);
            $table->string('reason', 255);
            $table->timestamp('created_at');
            $table->index(['inventory_item_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_item_edits') && DB::table('inventory_item_edits')->exists()) {
            throw new RuntimeException('Không thể xóa lịch sử sửa nguyên liệu đã ghi nhận.');
        }
        Schema::dropIfExists('inventory_item_edits');
    }
};
