<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['tickets', 'seat_id', 'seats'],
            ['tickets', 'showtime_id', 'showtimes'],
            ['showtimes', 'room_id', 'rooms'],
            ['showtimes', 'movie_id', 'movies'],
            ['seats', 'room_id', 'rooms'],
        ] as [$child, $column, $parent]) {
            $this->restrictExistingRelation($child, $column, $parent);
        }
    }

    private function restrictExistingRelation(string $child, string $column, string $parent): void
    {
        $foreign = collect(Schema::getForeignKeys($child))
            ->first(fn (array $key) => $key['columns'] === [$column]);
        if ($foreign && in_array(strtolower($foreign['on_delete']), ['restrict', 'no action'], true)) {
            return;
        }

        // Legacy MyISAM tables had no enforced FK. Keep orphaned historical IDs
        // untouched; adding a constraint here would fail and stop other upgrades.
        $hasOrphan = DB::table($child)
            ->leftJoin($parent, $parent.'.id', '=', $child.'.'.$column)
            ->whereNotNull($child.'.'.$column)
            ->whereNull($parent.'.id')
            ->exists();
        if ($hasOrphan) {
            logger()->warning('Skipped historical foreign key with orphaned records',
                ['table' => $child, 'column' => $column, 'parent' => $parent]);
            return;
        }

        Schema::table($child, function (Blueprint $table) use ($foreign, $column, $parent) {
            if ($foreign) $table->dropForeign(DB::getDriverName() === 'sqlite' ? [$column] : $foreign['name']);
            $table->foreign($column)->references('id')->on($parent)->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('tickets')->exists() || DB::table('showtimes')->exists()) {
            throw new RuntimeException('Không đổi FK lịch sử về CASCADE khi đã có vé hoặc suất chiếu.');
        }
        Schema::table('seats', function (Blueprint $table) {
            $table->dropForeign(['room_id']);
            $table->foreign('room_id')->references('id')->on('rooms')->cascadeOnDelete();
        });
        Schema::table('showtimes', function (Blueprint $table) {
            $table->dropForeign(['room_id']);
            $table->dropForeign(['movie_id']);
            $table->foreign('room_id')->references('id')->on('rooms')->cascadeOnDelete();
            $table->foreign('movie_id')->references('id')->on('movies')->cascadeOnDelete();
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['seat_id']);
            $table->dropForeign(['showtime_id']);
            $table->foreign('seat_id')->references('id')->on('seats')->cascadeOnDelete();
            $table->foreign('showtime_id')->references('id')->on('showtimes')->cascadeOnDelete();
        });
    }
};
