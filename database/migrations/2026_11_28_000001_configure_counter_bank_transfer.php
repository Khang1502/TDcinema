<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->string('bank_bin', 6)->nullable();
            $table->string('bank_account', 19)->nullable();
            $table->string('bank_account_name', 50)->nullable();
        });

        if (! DB::table('payment_methods')->where('code', 'bank_transfer')->exists()) {
            DB::table('payment_methods')->insert([
                'code' => 'bank_transfer', 'name' => 'Chuyển khoản',
                'description' => 'Quét VietQR tại quầy và chuyển đúng số tiền cần thanh toán.',
                'is_online' => false, 'is_enabled' => false, 'sort_order' => 90,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('payment_methods')->where('code', 'bank_transfer')->update(['is_enabled' => false]);
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(['bank_bin', 'bank_account', 'bank_account_name']);
        });
    }
};
