<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class InventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_sale_without_recipe_table_does_not_query_uninstalled_inventory(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['food_recipe_ingredients', 'inventory_movements', 'cinema_stocks', 'inventory_items'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->assertSame([], app(InventoryService::class)->consumeForOrder(1, 1, [1 => 1], null));
    }

    public function test_partially_installed_inventory_cannot_silently_skip_stock_deduction(): void
    {
        Schema::dropIfExists('food_recipe_ingredients');

        $this->expectException(ValidationException::class);
        app(InventoryService::class)->consumeForOrder(1, 1, [1 => 1], null);
    }

    private function setupStock(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp tồn kho', 'address' => 'A', 'city' => 'HCM']);
        $item = InventoryItem::create(['name' => 'Hạt bắp', 'unit' => 'gram', 'active' => true]);
        $actor = User::factory()->create(['role' => 'admin']);

        return [$cinema, $item, $actor];
    }

    public function test_receipt_and_issue_keep_a_traceable_balance(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $first = $service->move($cinema->id, $item->id, 3000, 'receipt', 'qa-receipt-1', $actor->id, 'Nhập kho thử');
        $second = $service->move($cinema->id, $item->id, -1000, 'issue', 'qa-issue-1', $actor->id, 'Xuất kho thử');

        $this->assertSame(3000, $first->balance_after_milli);
        $this->assertSame(2000, $second->balance_after_milli);
        $this->assertSame(2000, CinemaStock::sole()->quantity_milli);
        $this->assertSame(2, InventoryMovement::count());
    }

    public function test_issue_cannot_make_inventory_negative(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        try {
            app(InventoryService::class)->move($cinema->id, $item->id, -1, 'issue', 'qa-issue-2', $actor->id, 'Thiếu tồn');
            $this->fail('Expected insufficient stock to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(0, CinemaStock::where('cinema_id', $cinema->id)->value('quantity_milli') ?? 0);
    }

    public function test_unverified_return_cannot_add_stock_to_a_prepared_sale(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $service->move($cinema->id, $item->id, 1000, 'receipt',
            'qa-return-open', $actor->id, 'Nhập kho ban đầu');

        try {
            $service->move($cinema->id, $item->id, 1000, 'return',
                'qa-return-unverified', $actor->id, 'Hoàn tồn chưa xác minh');
            $this->fail('Unverified return must not increase stock.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertSame(1000, CinemaStock::sole()->quantity_milli);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_repeated_event_key_does_not_change_stock_twice(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $first = $service->move($cinema->id, $item->id, 2000, 'receipt', 'qa-receipt-3', $actor->id, 'Nhập kho');
        $again = $service->move($cinema->id, $item->id, 2000, 'receipt', 'qa-receipt-3', $actor->id, 'Nhập kho');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(2000, CinemaStock::sole()->quantity_milli);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->expectException(ValidationException::class);
        $service->move($cinema->id, $item->id, 3000, 'receipt', 'qa-receipt-3', $actor->id, 'Nhập kho');
    }

    public function test_receipt_evidence_is_idempotent_and_cannot_be_rewritten_on_replay(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $args = [$cinema->id, $item->id, 2500, 'receipt',
            'qa-receipt-evidence', $actor->id, 'Nhập theo phiếu',
            '125000.25', 'NK-2026-001'];
        $first = $service->move(...$args);
        $again = $service->move(...$args);
        $this->assertSame($first->id, $again->id);
        $this->assertSame('125000.25', $first->purchase_total_amount);
        $this->assertSame(2500, CinemaStock::sole()->quantity_milli);

        $args[7] = '125000.26';
        try {
            $service->move(...$args);
            $this->fail('Replaying a receipt with a different documented cost must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('event_key', $exception->errors());
        }
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_physical_count_records_difference_and_replay_does_not_change_stock(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $service->move($cinema->id, $item->id, 5000, 'receipt', 'qa-count-open', $actor->id, 'Tồn đầu kỳ');

        $count = $service->setCount($cinema->id, $item->id, 4200, 'qa-count-1', $actor->id, 'Kiểm kê cuối ca');
        $again = $service->setCount($cinema->id, $item->id, 4200, 'qa-count-1', $actor->id, 'Kiểm kê cuối ca');

        $this->assertSame($count->id, $again->id);
        $this->assertSame(-800, $count->delta_milli);
        $this->assertSame(4200, $count->balance_after_milli);
        $this->assertSame(4200, CinemaStock::sole()->quantity_milli);
        $this->assertDatabaseCount('inventory_movements', 2);

        $sameBalance = $service->setCount($cinema->id, $item->id, 4200, 'qa-count-2', $actor->id, 'Kiểm kê xác nhận');
        $this->assertSame(0, $sameBalance->delta_milli);
        $this->assertSame(4200, CinemaStock::sole()->quantity_milli);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_count_replay_cannot_change_actual_quantity(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $service = app(InventoryService::class);
        $service->setCount($cinema->id, $item->id, 1000, 'qa-count-replay', $actor->id, 'Tồn thực đếm');

        $this->expectException(ValidationException::class);
        $service->setCount($cinema->id, $item->id, 2000, 'qa-count-replay', $actor->id, 'Tồn thực đếm');
    }

    public function test_transfer_moves_between_cinemas_atomically_and_is_idempotent(): void
    {
        [$from, $item, $actor] = $this->setupStock();
        $to = Cinema::create(['name' => 'Rạp nhận kho', 'address' => 'B', 'city' => 'HCM']);
        $service = app(InventoryService::class);
        $service->move($from->id, $item->id, 5000, 'receipt', 'qa-transfer-open', $actor->id, 'Nhập đầu kỳ');

        $pair = $service->transfer($from->id, $to->id, $item->id, 2000,
            'qa-transfer-1', $actor->id, 'Chuyển giữa hai rạp');
        $again = $service->transfer($from->id, $to->id, $item->id, 2000,
            'qa-transfer-1', $actor->id, 'Chuyển giữa hai rạp');

        $this->assertSame($pair[0]->id, $again[0]->id);
        $this->assertSame($pair[1]->id, $again[1]->id);
        $this->assertSame(-2000, $pair[0]->delta_milli);
        $this->assertSame(2000, $pair[1]->delta_milli);
        $this->assertSame(3000, CinemaStock::where('cinema_id', $from->id)->value('quantity_milli'));
        $this->assertSame(2000, CinemaStock::where('cinema_id', $to->id)->value('quantity_milli'));
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_transfer_without_sufficient_source_stock_rolls_back_both_sides(): void
    {
        [$from, $item, $actor] = $this->setupStock();
        $to = Cinema::create(['name' => 'Rạp không nhận', 'address' => 'B', 'city' => 'HCM']);
        $service = app(InventoryService::class);
        $service->move($from->id, $item->id, 1000, 'receipt', 'qa-transfer-open-2', $actor->id, 'Nhập đầu kỳ');

        try {
            $service->transfer($from->id, $to->id, $item->id, 2000,
                'qa-transfer-fail', $actor->id, 'Chuyển quá số dư');
            $this->fail('Insufficient source stock must reject both movements.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertSame(1000, CinemaStock::where('cinema_id', $from->id)->value('quantity_milli'));
        $this->assertNull(CinemaStock::where('cinema_id', $to->id)->value('quantity_milli'));
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_recorded_stock_movement_cannot_be_edited_or_deleted(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        $movement = app(InventoryService::class)->move(
            $cinema->id, $item->id, 1000, 'receipt', 'qa-immutable-1', $actor->id, 'Nhập kho');
        try {
            $movement->update(['delta_milli' => 2000]);
            $this->fail('A posted movement must be immutable.');
        } catch (\LogicException) {
        }
        $this->assertSame(1000, $movement->fresh()->delta_milli);
        try {
            $movement->delete();
            $this->fail('A posted movement cannot be deleted.');
        } catch (\LogicException) {
        }
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_unverified_recipe_cannot_consume_stock_or_complete_a_sale(): void
    {
        [$cinema, $sku, $actor] = $this->setupStock();
        $food = FoodItem::create(['name' => 'Combo chưa duyệt', 'price' => 20000, 'status' => 'available']);
        FoodRecipeIngredient::create(['food_item_id' => $food->id,
            'inventory_item_id' => $sku->id, 'quantity_milli' => 1000]);
        $service = app(InventoryService::class);
        $service->move($cinema->id, $sku->id, 1000, 'receipt', 'qa-unverified-1', $actor->id, 'Nhập bắp');

        try {
            $service->consumeForOrder($cinema->id, 999, [$food->id => 1], $actor->id);
            $this->fail('An unverified recipe cannot be sold.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('recipe', $exception->errors());
        }
        $this->assertSame(1000, CinemaStock::sole()->quantity_milli);
        $this->assertDatabaseMissing('inventory_movements', ['type' => 'sale']);
    }

    public function test_recipe_consumption_aggregates_ingredients_and_rolls_back_if_one_is_short(): void
    {
        [$cinema, $corn, $actor] = $this->setupStock();
        $drink = InventoryItem::create(['name' => 'Nước', 'unit' => 'milliliter', 'active' => true]);
        $combo = FoodItem::create(['name' => 'Combo tồn kho', 'price' => 50000, 'status' => 'available']);
        FoodRecipeIngredient::create(['food_item_id' => $combo->id,
            'inventory_item_id' => $corn->id, 'quantity_milli' => 1000]);
        FoodRecipeIngredient::create(['food_item_id' => $combo->id,
            'inventory_item_id' => $drink->id, 'quantity_milli' => 2000]);
        $combo->forceFill(['inventory_recipe_verified_at' => now()])->save();
        $service = app(InventoryService::class);
        $service->move($cinema->id, $corn->id, 2000, 'receipt', 'qa-corn-1', $actor->id, 'Nhập bắp');
        $service->move($cinema->id, $drink->id, 3000, 'receipt', 'qa-drink-1', $actor->id, 'Nhập nước');

        try {
            $service->consumeForOrder($cinema->id, 999, [$combo->id => 2], $actor->id);
            $this->fail('Insufficient drink stock must reject the entire sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertSame(2000, CinemaStock::where('inventory_item_id', $corn->id)->value('quantity_milli'));
        $this->assertDatabaseMissing('inventory_movements', ['type' => 'sale']);

        $service->move($cinema->id, $drink->id, 1000, 'receipt', 'qa-drink-2', $actor->id, 'Bổ sung nước');
        $snapshot = $service->consumeForOrder($cinema->id, 999, [$combo->id => 2], $actor->id);
        $this->assertCount(2, $snapshot[$combo->id]);
        $this->assertSame(1000, $snapshot[$combo->id][0]['quantity_milli']);
        $this->assertSame(0, CinemaStock::where('inventory_item_id', $corn->id)->value('quantity_milli'));
        $this->assertSame(0, CinemaStock::where('inventory_item_id', $drink->id)->value('quantity_milli'));
        $service->consumeForOrder($cinema->id, 999, [$combo->id => 2], $actor->id);
        $this->assertSame(2, InventoryMovement::where('type', 'sale')->count());
    }

    public function test_catalog_cannot_have_two_identical_inventory_item_names(): void
    {
        InventoryItem::create(['name' => 'Trùng mã nguyên liệu', 'unit' => 'piece', 'active' => true]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        InventoryItem::create(['name' => 'Trùng mã nguyên liệu', 'unit' => 'piece', 'active' => true]);
    }

    public function test_failed_outer_transaction_rolls_back_balance_and_movement(): void
    {
        [$cinema, $item, $actor] = $this->setupStock();
        try {
            DB::transaction(function () use ($cinema, $item, $actor) {
                app(InventoryService::class)->move($cinema->id, $item->id, 1000, 'receipt', 'qa-receipt-4', $actor->id, 'Nhập kho');
                throw new RuntimeException('Abort sale');
            });
        } catch (RuntimeException) {
        }

        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('cinema_stocks', 0);
    }
}
