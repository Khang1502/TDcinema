<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('redemption_enabled')->default(true);
            $table->unsignedInteger('redeem_value_vnd')->default(100);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('points_redeemed')->default(0);
            $table->decimal('redemption_discount_amount', 12, 2)->default(0);
        });
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->unsignedInteger('points_restored')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropColumn('points_restored'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['points_redeemed', 'redemption_discount_amount']));
        Schema::table('membership_settings', fn (Blueprint $table) => $table->dropColumn(['redemption_enabled', 'redeem_value_vnd']));
    }
};
