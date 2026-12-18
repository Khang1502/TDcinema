<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_methods')) {
            DB::table('payment_methods')->where('code', 'bank_transfer')->where('name', 'Chuyển khoản')
                ->update(['name' => 'Ngân hàng']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_methods')) {
            DB::table('payment_methods')->where('code', 'bank_transfer')->where('name', 'Ngân hàng')
                ->update(['name' => 'Chuyển khoản']);
        }
    }
};
