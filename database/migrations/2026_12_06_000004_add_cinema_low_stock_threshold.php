<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cinema_stocks', function (Blueprint $table) {
            $table->unsignedBigInteger('low_stock_threshold_milli')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('cinema_stocks')->whereNotNull('low_stock_threshold_milli')->exists()) {
            throw new RuntimeException('Configured low-stock thresholds exist; rollback would discard them.');
        }

        Schema::table('cinema_stocks', function (Blueprint $table) {
            $table->dropColumn('low_stock_threshold_milli');
        });
    }
};
