<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cinema_id')->constrained('cinemas')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('opening_cash', 12, 2);
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('closing_cash', 12, 2)->nullable();
            $table->decimal('variance', 12, 2)->nullable();
            $table->string('explanation', 500)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedTinyInteger('active_claim')->nullable();
            $table->timestamps();
            $table->unique(['cashier_id', 'active_claim']);
            $table->index(['cinema_id', 'opened_at']);
        });
        Schema::table('orders', fn (Blueprint $table) => $table->foreignId('cashier_shift_id')->nullable()->constrained('cashier_shifts')->restrictOnDelete());
        Schema::table('refund_requests', fn (Blueprint $table) => $table->foreignId('cashier_shift_id')->nullable()->constrained('cashier_shifts')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('cashier_shift_id'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('cashier_shift_id'));
        Schema::dropIfExists('cashier_shifts');
    }
};
