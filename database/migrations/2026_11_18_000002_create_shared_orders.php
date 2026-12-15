<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('qr_token', 64)->unique();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cinema_id')->nullable()->constrained('cinemas')->restrictOnDelete();
            $table->string('source', 16);
            $table->string('status', 24)->default('paid');
            $table->decimal('total_amount', 12, 2);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['cinema_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        foreach (['tickets', 'food_orders', 'payments', 'invoices'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            });
        }

        Schema::table('food_orders', function (Blueprint $table) {
            $table->string('pickup_code', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('orders')->exists()) {
            throw new RuntimeException('Không thể rollback khi đã có đơn hàng; phải giữ lịch sử giao dịch.');
        }

        foreach (['invoices', 'payments', 'food_orders', 'tickets'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('order_id');
            });
        }
        Schema::table('food_orders', function (Blueprint $table) {
            $table->string('pickup_code', 10)->nullable()->change();
        });
        Schema::dropIfExists('orders');
    }
};
