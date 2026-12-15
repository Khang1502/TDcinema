<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\CinemaStock;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefillCinemaInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_refill_reaches_target_at_every_active_cinema_and_preserves_ledger_history(): void
    {
        $first = Cinema::create(['name' => 'Rạp 1', 'address' => 'A', 'city' => 'Hà Nội', 'status' => 'active']);
        $second = Cinema::create(['name' => 'Rạp 2', 'address' => 'B', 'city' => 'Hà Nội', 'status' => 'active']);
        $closed = Cinema::create(['name' => 'Rạp nghỉ', 'address' => 'C', 'city' => 'Hà Nội', 'status' => 'inactive']);
        $popcorn = InventoryItem::create(['name' => 'Bắp thử', 'unit' => 'piece', 'active' => true]);
        $cup = InventoryItem::create(['name' => 'Ly thử', 'unit' => 'piece', 'active' => true]);
        CinemaStock::create(['cinema_id' => $first->id, 'inventory_item_id' => $popcorn->id, 'quantity_milli' => 120000]);
        InventoryMovement::create([
            'cinema_id' => $first->id, 'inventory_item_id' => $popcorn->id,
            'event_key' => 'initial-test-stock', 'type' => 'receipt', 'delta_milli' => 120000,
            'balance_after_milli' => 120000, 'reason' => 'Tồn đầu thử nghiệm', 'created_at' => now(),
        ]);

        $this->artisan('inventory:refill-all-cinemas', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('cinema_stocks', 1);

        $this->artisan('inventory:refill-all-cinemas')->assertSuccessful();
        $this->assertDatabaseCount('cinema_stocks', 4);
        $this->assertSame(4, CinemaStock::where('quantity_milli', 150000)->count());
        $this->assertFalse(CinemaStock::where('cinema_id', $closed->id)->exists());
        $this->assertSame(4, InventoryMovement::where('type', 'receipt')->where('event_key', 'like', 'refill-%')->count());
        $this->assertSame(30000, (int) InventoryMovement::where('cinema_id', $first->id)
            ->where('inventory_item_id', $popcorn->id)->where('event_key', 'like', 'refill-%')->value('delta_milli'));

        $this->artisan('inventory:refill-all-cinemas')->assertSuccessful();
        $this->assertDatabaseCount('inventory_movements', 5);
    }
}
