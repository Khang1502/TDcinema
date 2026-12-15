<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->unsignedInteger('minimum_order_amount')->default(0);
            $table->unsignedInteger('maximum_discount_amount')->nullable();
            $table->foreignId('cinema_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('promotions')->where('minimum_order_amount', '>', 0)->exists()
            || DB::table('promotions')->whereNotNull('maximum_discount_amount')->exists()
            || DB::table('promotions')->whereNotNull('cinema_id')->exists()) {
            throw new RuntimeException('Không thể hoàn tác vì điều kiện khuyến mãi đã được cấu hình.');
        }

        Schema::table('promotions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cinema_id');
            $table->dropColumn(['minimum_order_amount', 'maximum_discount_amount']);
        });
    }
};
