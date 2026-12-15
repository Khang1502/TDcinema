<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') return;

        // Older Wamp installations created these business tables as MyISAM.
        // Locks, transactions, and foreign keys used by checkout require InnoDB.
        $tables = [
            'cinemas', 'rooms', 'seats', 'movies', 'showtimes', 'food_items',
            'food_order_items', 'membership_levels', 'membership_settings',
            'membership_transactions',
        ];
        $legacy = DB::table('information_schema.tables')
            ->selectRaw('TABLE_NAME as name')
            ->where('table_schema', DB::getDatabaseName())
            ->whereIn('table_name', $tables)
            ->where('engine', 'MyISAM')
            ->pluck('name');

        foreach ($legacy as $name) {
            DB::statement('ALTER TABLE `'.$name.'` ENGINE=InnoDB');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Không chuyển bảng giao dịch về MyISAM vì sẽ mất bảo đảm transaction và khóa ngoại.');
    }
};
