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
            $table->enum('status', ['pending', 'confirmed', 'cancelled', 'used', 'no_show'])
                ->default('pending')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('tickets')->where('status', 'no_show')->exists()) {
            throw new RuntimeException('Không thể rollback: có vé không đến cần được bảo toàn.');
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->enum('status', ['pending', 'confirmed', 'cancelled', 'used'])
                ->default('pending')->change();
        });
    }
};
