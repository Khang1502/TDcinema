<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_checkins', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('ticket_id')->unique()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('selection_type', 16);
            $table->timestamp('checked_in_at');
            $table->timestamps();
            $table->index(['order_id', 'checked_in_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_checkins');
    }
};
