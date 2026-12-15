<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('food_order_id')->nullable()->constrained('food_orders')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->foreignId('allocated_by')->constrained('users')->restrictOnDelete();
            $table->string('evidence_reference', 120);
            $table->string('evidence_note', 500);
            $table->timestamp('allocated_at');
            $table->timestamps();
            $table->unique(['payment_id', 'ticket_id']);
            $table->unique(['payment_id', 'food_order_id']);
            $table->index('ticket_id');
            $table->index('food_order_id');
        });
    }

    public function down(): void
    {
        if (DB::table('payment_allocations')->exists()) {
            throw new RuntimeException('Không thể rollback khi đã có chứng từ phân bổ thanh toán.');
        }
        Schema::dropIfExists('payment_allocations');
    }
};
