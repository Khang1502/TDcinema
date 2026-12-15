<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Safe to run repeatedly on a database that already contains customers and sales.
        $this->call(MembershipRewardsSeeder::class);
        $this->call(TicketPricingDefaultsSeeder::class);

        if (! filter_var(env('TD_CINEMA_SEED_DEMO', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Demo data may only be seeded in a local or testing environment.');
        }

        foreach (['users', 'cinemas', 'movies', 'showtimes', 'tickets', 'payments', 'food_orders'] as $table) {
            if (DB::table($table)->exists()) {
                throw new \RuntimeException("Demo data requires an empty database; {$table} already contains records.");
            }
        }

        $this->call([
            MembershipLevelsSeeder::class,
            CinemasRoomsSeatsSeeder::class,
            MoviesShowtimesSeeder::class,
            UsersSeeder::class,
            TicketsPaymentsSeeder::class,
            FoodAndPromotionsSeeder::class,
            ReviewsSeeder::class,
        ]);
    }
}
