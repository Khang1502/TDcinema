<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreignId('ticket_id')->nullable()->change();
            $table->foreignId('food_order_id')->nullable()->after('ticket_id')
                ->constrained('food_orders')->restrictOnDelete();
            $table->index(['food_order_id', 'status']);
        });
    }

    public function down(): void
    {
        if (DB::table('refund_requests')->whereNotNull('food_order_id')->exists()) {
            throw new RuntimeException('Không thể rollback khi đã có chứng từ hoàn bắp nước.');
        }
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropIndex(['food_order_id', 'status']);
            $table->dropConstrainedForeignId('food_order_id');
            $table->foreignId('ticket_id')->nullable(false)->change();
        });
    }
};
