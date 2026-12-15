<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->string('cause', 32)->nullable()->after('reason');
        });

        Schema::create('showtime_cancellation_issues', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('showtime_id')->constrained('showtimes')->restrictOnDelete();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('status', 16)->default('open');
            $table->string('detail', 500);
            $table->timestamps();
            $table->unique(['showtime_id', 'ticket_id', 'kind'], 'showtime_cancellation_issue_unique');
            $table->index(['status', 'showtime_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('showtime_cancellation_issues')->exists()
            || DB::table('refund_requests')->where('cause', 'showtime_cancelled')->exists()) {
            throw new RuntimeException('Không thể rollback khi còn nghĩa vụ hoàn do hủy suất.');
        }
        Schema::dropIfExists('showtime_cancellation_issues');
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropColumn('cause'));
    }
};
