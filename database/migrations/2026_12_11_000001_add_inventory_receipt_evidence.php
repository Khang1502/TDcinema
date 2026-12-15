<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->decimal('purchase_total_amount', 15, 2)->nullable();
            $table->string('document_reference', 120)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_movements')->whereNotNull('purchase_total_amount')
            ->orWhereNotNull('document_reference')->exists()) {
            throw new RuntimeException('Không thể xóa chứng từ hoặc giá trị nhập kho đã ghi.');
        }

        Schema::table('inventory_movements', fn (Blueprint $table) => $table->dropColumn([
            'purchase_total_amount', 'document_reference',
        ]));
    }
};
