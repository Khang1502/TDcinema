<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) =>
            $table->bigInteger('tier_points')->nullable()->after('points'));
        Schema::table('invoices', fn (Blueprint $table) =>
            $table->unsignedInteger('tier_points_earned')->nullable()->after('points_earned'));
        Schema::table('invoices', fn (Blueprint $table) =>
            $table->unsignedInteger('membership_earn_unit')->nullable()->after('tier_points_earned'));
        Schema::table('refund_requests', fn (Blueprint $table) =>
            $table->unsignedInteger('tier_points_reversed')->default(0)->after('points_reversed'));

        // Preserve the current tier for existing members. Historical earning rules cannot be
        // reconstructed safely from an incomplete payment and adjustment ledger.
        DB::table('users')->where('role', 'customer')->update(['tier_points' => DB::raw('points')]);
        DB::table('refund_requests')->update(['tier_points_reversed' => DB::raw('points_reversed')]);
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('tier_points')->whereColumn('tier_points', '<>', 'points')->exists()
            || DB::table('invoices')->whereNotNull('membership_earn_unit')->exists()
            || DB::table('invoices')->whereNotNull('tier_points_earned')
                ->whereColumn('tier_points_earned', '<>', 'points_earned')->exists()
            || DB::table('refund_requests')->whereColumn('tier_points_reversed', '<>', 'points_reversed')->exists()) {
            throw new RuntimeException('Không thể hoàn tác vì điểm xét hạng hoặc chính sách giao dịch đã được ghi riêng.');
        }

        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropColumn('tier_points_reversed'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['tier_points_earned', 'membership_earn_unit']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('tier_points'));
    }
};
