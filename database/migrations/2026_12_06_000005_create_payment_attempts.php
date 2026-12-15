<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('reference', 32)->unique();
            $table->string('idempotency_key', 64)->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('showtime_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('method', 24);
            $table->string('hold_token', 100);
            $table->json('seat_codes');
            $table->json('combo_items');
            $table->string('promotion_code', 50)->nullable();
            $table->unsignedBigInteger('amount_vnd');
            $table->char('currency', 3)->default('VND');
            $table->string('status', 24)->default('pending');
            $table->string('provider_transaction_id', 64)->nullable()->unique();
            $table->string('resolution_reason', 500)->nullable();
            $table->unsignedTinyInteger('query_attempts')->default(0);
            $table->timestamp('last_query_at')->nullable();
            $table->char('last_query_response_code', 2)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'showtime_id', 'hold_token', 'status'], 'payment_attempt_hold_status');
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_attempts') && DB::table('payment_attempts')->exists()) {
            throw new RuntimeException('Payment attempt history exists; rollback would remove payment evidence.');
        }
        Schema::dropIfExists('payment_attempts');
    }
};
