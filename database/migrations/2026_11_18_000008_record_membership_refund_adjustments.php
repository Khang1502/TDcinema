<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->unsignedInteger('points_debt')->default(0));
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->unsignedInteger('points_reversed')->default(0);
            $table->decimal('spent_reversed', 12, 2)->default(0);
        });
        Schema::table('membership_transactions', function (Blueprint $table) {
            $table->foreignId('refund_request_id')->nullable()->unique()->constrained('refund_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('membership_transactions', fn (Blueprint $table) => $table->dropConstrainedForeignId('refund_request_id'));
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropColumn(['points_reversed', 'spent_reversed']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('points_debt'));
    }
};
