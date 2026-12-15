<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable()->index();
            $table->string('settlement_reference', 120)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('refund_requests')->where('status', 'succeeded')->exists()) {
            throw new RuntimeException('Không thể rollback chứng cứ hoàn tiền đã chi; cần đối soát và phương án chuyển đổi riêng.');
        }
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropIndex(['settled_at']);
            $table->dropConstrainedForeignId('settled_by');
            $table->dropColumn(['settled_at', 'settlement_reference']);
        });
    }
};
