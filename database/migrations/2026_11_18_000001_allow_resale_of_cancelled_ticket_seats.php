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
            $table->unsignedTinyInteger('active_claim')->nullable()->default(1);
        });

        DB::table('tickets')->where('status', 'cancelled')->update(['active_claim' => null]);

        Schema::table('tickets', function (Blueprint $table) {
            $table->unique(['showtime_id', 'seat_id', 'active_claim'], 'tickets_active_showtime_seat_unique');
            $table->dropUnique('tickets_showtime_seat_unique');
        });
    }

    public function down(): void
    {
        $duplicates = DB::table('tickets')->select('showtime_id', 'seat_id')
            ->groupBy('showtime_id', 'seat_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Không thể rollback: đã bán lại ghế có vé hủy lịch sử.');
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->unique(['showtime_id', 'seat_id'], 'tickets_showtime_seat_unique');
            $table->dropUnique('tickets_active_showtime_seat_unique');
            $table->dropColumn('active_claim');
        });
    }
};
