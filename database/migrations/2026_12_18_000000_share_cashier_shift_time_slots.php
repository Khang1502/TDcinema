<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashier_shift_assignments', function (Blueprint $table) {
            $table->foreignId('staff_id')->nullable()->change();
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->index('shift_assignment_id', 'cashier_shifts_shift_assignment_index');
            $table->dropUnique('cashier_shifts_shift_assignment_id_unique');
            $table->unique(['cashier_id', 'shift_assignment_id'], 'cashier_shift_staff_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropUnique('cashier_shift_staff_slot_unique');
            $table->unique('shift_assignment_id');
            $table->dropIndex('cashier_shifts_shift_assignment_index');
        });

        Schema::table('cashier_shift_assignments', function (Blueprint $table) {
            $table->foreignId('staff_id')->nullable(false)->change();
        });
    }
};
