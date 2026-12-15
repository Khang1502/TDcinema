<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('ticket_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('invoices')->whereNull('ticket_id')->exists()) {
            throw new RuntimeException('Không thể hoàn tác vì đã có hóa đơn bắp nước độc lập.');
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('ticket_id')->nullable(false)->change();
        });
    }
};
