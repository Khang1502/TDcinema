<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('food_items', function (Blueprint $table) {
            $table->string('status', 20)->default('available')->change();
        });
    }

    public function down(): void
    {
        // Keep historical statuses intact; narrowing this column could discard data.
    }
};
