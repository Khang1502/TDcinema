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
            $table->boolean('stack_with_membership')->default(false);
            $table->unsignedSmallInteger('priority')->default(0);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('promotion_discount_amount')->nullable();
            $table->boolean('promotion_stacked')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('promotions')->where('stack_with_membership', true)->orWhere('priority', '>', 0)->exists()
            || DB::table('invoices')->whereNotNull('promotion_discount_amount')->exists()
            || DB::table('invoices')->whereNotNull('promotion_stacked')->exists()) {
            throw new RuntimeException('Không thể hoàn tác vì quy tắc khuyến mãi hoặc snapshot giảm giá đã được sử dụng.');
        }

        Schema::table('invoices', fn (Blueprint $table) =>
            $table->dropColumn(['promotion_discount_amount', 'promotion_stacked']));
        Schema::table('promotions', fn (Blueprint $table) =>
            $table->dropColumn(['stack_with_membership', 'priority']));
    }
};
