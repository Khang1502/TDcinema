<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shift_assignments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('cinema_id')->constrained('cinemas')->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('shift_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();

            $table->unique(['staff_id', 'shift_date', 'start_time'], 'shift_assignment_staff_start_unique');
            $table->index(['cinema_id', 'shift_date']);
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->foreignId('shift_assignment_id')->nullable()->unique()
                ->constrained('cashier_shift_assignments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', fn (Blueprint $table) => $table->dropConstrainedForeignId('shift_assignment_id'));
        Schema::dropIfExists('cashier_shift_assignments');
    }
};
