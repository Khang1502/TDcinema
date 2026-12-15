<?php

use App\Support\OrderPublicCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('public_code', 20)->nullable()->unique();
        });

        DB::table('orders')->select('id')->orderBy('id')->chunkById(500, function ($orders): void {
            foreach ($orders as $order) {
                do {
                    $code = OrderPublicCode::generate();
                } while (DB::table('orders')->where('public_code', $code)->exists());

                DB::table('orders')->where('id', $order->id)->update(['public_code' => $code]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['public_code']);
            $table->dropColumn('public_code');
        });
    }
};
