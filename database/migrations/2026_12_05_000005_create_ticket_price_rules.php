<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_price_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('conditions');
            $table->string('effect', 20);
            $table->decimal('amount', 12, 2);
            $table->integer('priority')->default(0);
            $table->boolean('stackable')->default(false);
            $table->boolean('active')->default(false);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->index(['active', 'priority']);
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('ticket_price_rules')->exists()) {
            throw new RuntimeException('Không thể xóa bảng giá đã có quy tắc.');
        }
        Schema::dropIfExists('ticket_price_rules');
    }
};
