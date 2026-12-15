<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'invoices', 'membership_settings'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Thiếu bảng {$table}; không thể tạo vòng đời Stars.");
            }
        }
        foreach (['point_lifecycle_enabled', 'pending_days', 'validity_days',
            'point_lifecycle_activated_at'] as $column) {
            if (Schema::hasColumn('membership_settings', $column)) {
                throw new RuntimeException('Schema vòng đời Stars đã có một phần; cần đối chiếu trước khi chạy migration.');
            }
        }
        if (Schema::hasTable('membership_point_lots') || Schema::hasTable('membership_point_events')) {
            throw new RuntimeException('Bảng vòng đời Stars đã có một phần; cần đối chiếu trước khi chạy migration.');
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $engines = DB::table('information_schema.tables')
                ->where('table_schema', DB::getDatabaseName())
                ->whereIn('table_name', ['users', 'invoices', 'membership_settings'])
                ->selectRaw('TABLE_NAME AS audit_table, ENGINE AS audit_engine')->get()
                ->mapWithKeys(fn ($row) => [$row->audit_table => $row->audit_engine]);
            foreach (['users', 'invoices', 'membership_settings'] as $table) {
                if (strtolower((string) ($engines[$table] ?? '')) !== 'innodb') {
                    throw new RuntimeException("Bảng {$table} không dùng InnoDB; dừng migration Stars trước khi thay schema.");
                }
            }
            $idTypes = DB::table('information_schema.columns')
                ->where('table_schema', DB::getDatabaseName())
                ->whereIn('table_name', ['users', 'invoices'])
                ->where('column_name', 'id')
                ->selectRaw('TABLE_NAME AS audit_table, COLUMN_TYPE AS audit_type')->get()
                ->mapWithKeys(fn ($row) => [$row->audit_table => strtolower((string) $row->audit_type)]);
            foreach (['users', 'invoices'] as $table) {
                if (($idTypes[$table] ?? '') !== 'bigint unsigned') {
                    throw new RuntimeException("Khóa {$table}.id không phải BIGINT UNSIGNED; dừng migration Stars trước khi thay schema.");
                }
            }
        }

        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('point_lifecycle_enabled')->default(false);
            $table->unsignedSmallInteger('pending_days')->default(0);
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->dateTime('point_lifecycle_activated_at')->nullable();
        });

        Schema::create('membership_point_lots', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->unique()->constrained('invoices')->restrictOnDelete();
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->unsignedInteger('credited_points');
            $table->unsignedInteger('pending_points')->default(0);
            $table->unsignedInteger('available_points')->default(0);
            $table->unsignedInteger('debt_offset_points')->default(0);
            $table->dateTime('pending_until')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->json('policy_snapshot')->nullable();
            $table->timestamps();
            $table->unique(['source_type', 'source_id']);
            $table->index(['user_id', 'pending_until', 'expires_at']);
        });

        Schema::create('membership_point_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('lot_id')->constrained('membership_point_lots')->restrictOnDelete();
            $table->string('event_type', 24);
            $table->unsignedInteger('points');
            $table->string('reference_type', 24);
            $table->unsignedBigInteger('reference_id');
            $table->dateTime('occurred_at');
            $table->timestamps();
            $table->unique(['lot_id', 'event_type', 'reference_type', 'reference_id'], 'point_event_source_unique');
            $table->index(['user_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        if ((Schema::hasTable('membership_point_events') && DB::table('membership_point_events')->exists())
            || (Schema::hasTable('membership_point_lots') && DB::table('membership_point_lots')->exists())) {
            throw new RuntimeException('Không thể rollback khi đã có lô Stars hoặc sự kiện điểm.');
        }
        if (Schema::hasColumn('membership_settings', 'point_lifecycle_enabled')
            && DB::table('membership_settings')->where('point_lifecycle_enabled', true)
                ->orWhere('pending_days', '>', 0)
                ->orWhereNotNull('validity_days')
                ->orWhereNotNull('point_lifecycle_activated_at')->exists()) {
            throw new RuntimeException('Không thể rollback khi chính sách vòng đời Stars đã được cấu hình.');
        }

        Schema::dropIfExists('membership_point_events');
        Schema::dropIfExists('membership_point_lots');
        Schema::table('membership_settings', fn (Blueprint $table) => $table->dropColumn([
            'point_lifecycle_enabled', 'pending_days', 'validity_days', 'point_lifecycle_activated_at',
        ]));
    }
};
