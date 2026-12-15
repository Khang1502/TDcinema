<?php

namespace Tests\Feature;

use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MembershipPointSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_lifecycle_schema_starts_disabled_without_changing_existing_balances(): void
    {
        $member = User::factory()->create(['role' => 'customer', 'points' => 125,
            'tier_points' => 300]);

        $this->assertTrue(Schema::hasTable('membership_point_lots'));
        $this->assertTrue(Schema::hasTable('membership_point_events'));
        $this->assertTrue(Schema::hasColumn('membership_settings', 'point_lifecycle_enabled'));
        $this->assertTrue(Schema::hasColumn('membership_settings', 'pending_days'));
        $this->assertTrue(Schema::hasColumn('membership_settings', 'validity_days'));
        $this->assertFalse(MembershipSetting::current()->point_lifecycle_enabled);
        $this->assertSame(0, MembershipSetting::current()->pending_days);
        $this->assertNull(MembershipSetting::current()->validity_days);
        $this->assertSame(125, $member->fresh()->points);
        $this->assertSame(300, $member->fresh()->tier_points);
        $this->assertDatabaseCount('membership_point_lots', 0);
        $this->assertDatabaseCount('membership_point_events', 0);
    }

    public function test_each_lot_source_must_be_unique(): void
    {
        $member = User::factory()->create(['role' => 'customer', 'points' => 12]);
        $lot = ['user_id' => $member->id, 'source_type' => 'opening',
            'source_id' => $member->id, 'credited_points' => 12,
            'pending_points' => 0, 'available_points' => 12];
        DB::table('membership_point_lots')->insert($lot);

        $this->expectException(QueryException::class);
        DB::table('membership_point_lots')->insert($lot);
    }

    public function test_each_point_event_reference_must_be_unique_per_lot(): void
    {
        $member = User::factory()->create(['role' => 'customer', 'points' => 12]);
        $lotId = DB::table('membership_point_lots')->insertGetId([
            'user_id' => $member->id,
            'source_type' => 'opening',
            'source_id' => $member->id,
            'credited_points' => 12,
            'available_points' => 12,
        ]);
        $event = [
            'user_id' => $member->id,
            'lot_id' => $lotId,
            'event_type' => 'earn',
            'points' => 12,
            'reference_type' => 'opening',
            'reference_id' => $member->id,
            'occurred_at' => now(),
        ];
        DB::table('membership_point_events')->insert($event);

        $this->expectException(QueryException::class);
        DB::table('membership_point_events')->insert($event);
    }

    public function test_rollback_refuses_to_drop_lots_or_custom_policy(): void
    {
        $migration = require database_path('migrations/2026_12_11_000000_create_membership_point_lifecycle.php');
        $member = User::factory()->create(['role' => 'customer', 'points' => 12]);
        DB::table('membership_point_lots')->insert(['user_id' => $member->id,
            'source_type' => 'opening', 'source_id' => $member->id,
            'credited_points' => 12, 'pending_points' => 0, 'available_points' => 12]);

        try {
            $migration->down();
            $this->fail('Rollback must preserve a recorded point lot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('lô Stars', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('membership_point_lots'));
        DB::table('membership_point_lots')->delete();
        DB::table('membership_settings')->where('id', 1)->update(['pending_days' => 7]);

        try {
            $migration->down();
            $this->fail('Rollback must preserve a configured point policy.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('chính sách', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('membership_point_events'));
    }
}
