<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->json('pricing_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('tickets')->whereNotNull('pricing_snapshot')->exists()) {
            throw new RuntimeException('Không thể xóa snapshot giá của vé đã bán.');
        }
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('pricing_snapshot');
        });
    }
};
