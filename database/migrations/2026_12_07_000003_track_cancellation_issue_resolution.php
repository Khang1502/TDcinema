<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('showtime_cancellation_issues', function (Blueprint $table) {
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_reference', 120)->nullable();
            $table->string('resolution_note', 500)->nullable();
        });
        Schema::create('showtime_cancellation_issue_food_orders', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->foreignId('issue_id')->constrained('showtime_cancellation_issues')->cascadeOnDelete();
            $table->foreignId('food_order_id')->constrained('food_orders')->restrictOnDelete();
            $table->unique(['issue_id', 'food_order_id'], 'cancellation_issue_food_unique');
            $table->index('food_order_id');
        });
    }

    public function down(): void
    {
        if (DB::table('showtime_cancellation_issues')->where('status', 'resolved')->exists()
            || DB::table('showtime_cancellation_issue_food_orders')->exists()) {
            throw new RuntimeException('Không thể rollback khi đã có chứng cứ xử lý ngoại lệ hủy suất.');
        }
        Schema::dropIfExists('showtime_cancellation_issue_food_orders');
        Schema::table('showtime_cancellation_issues', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['resolved_at', 'resolution_reference', 'resolution_note']);
        });
    }
};
