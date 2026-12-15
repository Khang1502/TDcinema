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
            $table->unsignedBigInteger('budget_limit_amount')->nullable();
            $table->unsignedBigInteger('budget_spent_amount')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('promotions')->whereNotNull('budget_limit_amount')->exists()
            || DB::table('promotions')->where('budget_spent_amount', '>', 0)->exists()) {
            throw new RuntimeException('Không thể hoàn tác vì ngân sách khuyến mãi đã được cấu hình hoặc sử dụng.');
        }

        Schema::table('promotions', fn (Blueprint $table) =>
            $table->dropColumn(['budget_limit_amount', 'budget_spent_amount']));
    }
};
