<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\CashierShiftAssignment;
use App\Models\Cinema;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashierShiftAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
    }

    public function test_admin_and_manager_create_time_slots_for_their_cinema_without_assigning_staff(): void
    {
        $first = $this->cinema('Rạp A');
        $second = $this->cinema('Rạp B');
        $staffA = User::factory()->create(['role' => 'staff', 'cinema_id' => $first->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $first->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = ['cinema_id' => $first->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '12:00'];

        $this->actingAs($manager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Mở khung ca')->assertDontSee('name="staff_id"', false);
        $this->actingAs($manager)->post(route('admin.cashier-shifts.assignments.store'), $payload)
            ->assertSessionHas('success');
        $this->assertDatabaseHas('cashier_shift_assignments', ['staff_id' => null, 'cinema_id' => $first->id]);
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, ['cinema_id' => $second->id]))
            ->assertForbidden();

        $this->actingAs($admin)->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'cinema_id' => $second->id,
        ]))->assertSessionHas('success');
        $this->actingAs($staffA)->post(route('admin.cashier-shifts.assignments.store'), $payload)->assertForbidden();
    }

    public function test_overlapping_time_slots_at_one_cinema_are_rejected_but_adjacent_slots_are_allowed(): void
    {
        $cinema = $this->cinema('Rạp lịch');
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $payload = ['cinema_id' => $cinema->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '12:00'];

        $this->actingAs($manager)->post(route('admin.cashier-shifts.assignments.store'), $payload)->assertSessionHas('success');
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'start_time' => '11:00', 'end_time' => '14:00',
        ]))->assertSessionHasErrors('start_time');
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'start_time' => '12:00', 'end_time' => '16:00',
        ]))->assertSessionHas('success');
        $this->assertDatabaseCount('cashier_shift_assignments', 2);
    }

    public function test_manager_can_edit_and_remove_an_unused_time_slot(): void
    {
        $cinema = $this->cinema('Rạp sửa ca');
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $date = now()->addDay()->toDateString();
        $slot = $this->assignment($cinema, $date);

        $this->actingAs($manager)->get(route('admin.cashier-shifts.index', ['date' => $date, 'edit' => $slot->id]))
            ->assertOk()->assertSee('Chỉnh sửa khung ca');
        $this->put(route('admin.cashier-shifts.assignments.update', $slot), [
            'shift_date' => $date, 'start_time' => '09:00', 'end_time' => '13:00',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('cashier_shift_assignments', ['id' => $slot->id,
            'start_time' => '09:00', 'end_time' => '13:00']);
        $this->delete(route('admin.cashier-shifts.assignments.destroy', $slot))->assertSessionHas('success');
        $this->assertDatabaseMissing('cashier_shift_assignments', ['id' => $slot->id]);
    }

    public function test_staff_join_a_shared_time_slot_with_their_own_opening_cash(): void
    {
        $cinema = $this->cinema('Rạp phân ca');
        $remote = $this->cinema('Rạp khác');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $other = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $slot = $this->assignment($cinema);
        $remoteSlot = $this->assignment($remote);
        $tomorrow = $this->assignment($cinema, now()->addDay()->toDateString(), '13:00', '17:00');

        $this->actingAs($staff)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Tham gia ca làm việc')->assertSee('value="'.$slot->id.'"', false)
            ->assertViewHas('joinAssignments', fn ($assignments) => ! $assignments->contains('id', $tomorrow->id));
        $this->actingAs($manager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Mở khung ca')->assertDontSee('Người nhận ca');
        $this->post(route('admin.cashier-shifts.join'), ['opening_cash' => 0,
            'assignment_id' => $slot->id])->assertForbidden();
        $this->actingAs($staff)->post(route('admin.cashier-shifts.join'), ['opening_cash' => 0])
            ->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.join'), ['opening_cash' => 0, 'assignment_id' => $remoteSlot->id])
            ->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.join'), ['opening_cash' => 0, 'assignment_id' => $tomorrow->id])
            ->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.join'), ['opening_cash' => 100000, 'assignment_id' => $slot->id])
            ->assertSessionHas('success');
        $shift = CashierShift::where('cashier_id', $staff->id)->firstOrFail();
        $this->assertSame($slot->id, $shift->shift_assignment_id);
        $this->assertEquals(100000, $shift->opening_cash);
        $this->actingAs($staff)->get(route('admin.cashier-shifts.index'))->assertOk()->assertSee('Ca #'.$shift->id.' của bạn');
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 100000])->assertSessionHas('success');
        $this->post(route('admin.cashier-shifts.join'), ['opening_cash' => 0, 'assignment_id' => $slot->id])
            ->assertSessionHasErrors('assignment_id');
        $this->actingAs($other)->post(route('admin.cashier-shifts.join'), ['opening_cash' => 25000, 'assignment_id' => $slot->id])
            ->assertSessionHas('success');
        $this->assertSame(2, CashierShift::where('shift_assignment_id', $slot->id)->count());
        $this->assertEquals(25000, CashierShift::where('cashier_id', $other->id)->firstOrFail()->opening_cash);
        $this->actingAs($manager)->put(route('admin.cashier-shifts.assignments.update', $slot), [
            'shift_date' => now()->toDateString(), 'start_time' => '09:00', 'end_time' => '12:00',
        ])->assertSessionHasErrors('assignment');
    }

    public function test_only_admin_and_authorized_manager_can_open_a_time_slot(): void
    {
        $first = $this->cinema('Rạp phân quyền');
        $second = $this->cinema('Rạp khác');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $first->id]);
        $remoteStaff = User::factory()->create(['role' => 'staff', 'cinema_id' => $second->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $first->id]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.permissions.index'))->assertOk()
            ->assertSee('Mở khung ca thu ngân');
        $this->get(route('admin.permissions.edit', $staff))->assertOk()
            ->assertSee('Chỉ Admin và Manager');
        $this->patch(route('admin.permissions.update', $staff), [
            'role' => 'staff', 'permissions' => ['dashboard.view', 'tickets.manage', 'cashier-shifts.open'],
        ])->assertRedirect();
        $this->assertNotContains('cashier-shifts.open', $staff->fresh()->admin_permissions);

        $manager->update(['admin_permissions' => ['dashboard.view', 'tickets.manage']]);
        $this->actingAs($manager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertDontSee('Mở khung ca');
        $payload = ['cinema_id' => $first->id, 'shift_date' => now()->toDateString(),
            'start_time' => '12:00', 'end_time' => '16:00'];
        $this->post(route('admin.cashier-shifts.assignments.store'), $payload)
            ->assertForbidden();

        $manager->update(['admin_permissions' => ['dashboard.view', 'tickets.manage', 'cashier-shifts.open']]);
        $this->actingAs($manager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Mở khung ca');
        $this->post(route('admin.cashier-shifts.assignments.store'), $payload)
            ->assertSessionHas('success');
        $this->assertTrue(CashierShiftAssignment::where('cinema_id', $first->id)
            ->whereDate('shift_date', now()->toDateString())
            ->where('start_time', '12:00')->where('end_time', '16:00')->exists());

        $manager->update(['admin_permissions' => null]);
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'cinema_id' => $second->id,
        ]))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'cinema_id' => $second->id,
        ]))->assertSessionHas('success');
        $opened = CashierShiftAssignment::where('cinema_id', $second->id)
            ->orderByDesc('id')->firstOrFail();
        $this->travelTo(now()->startOfDay()->addHours(12)->addMinutes(30));
        $this->actingAs($remoteStaff)->post(route('admin.cashier-shifts.join'), [
            'assignment_id' => $opened->id, 'opening_cash' => 25000,
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('cashier_shifts', ['cashier_id' => $remoteStaff->id,
            'cinema_id' => $second->id, 'shift_assignment_id' => $opened->id, 'opening_cash' => 25000]);
    }

    public function test_manager_can_review_closed_shift_activity_but_not_another_cinemas_shift(): void
    {
        $cinema = $this->cinema('Rạp báo cáo');
        $remote = $this->cinema('Rạp khác');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $remoteManager = User::factory()->create(['role' => 'manager', 'cinema_id' => $remote->id]);
        $assignment = $this->assignment($cinema);
        $shift = CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinema->id,
            'shift_assignment_id' => $assignment->id, 'opening_cash' => 100000,
            'expected_cash' => 150000, 'closing_cash' => 150000, 'variance' => 0,
            'opened_at' => now()->subHour(), 'closed_at' => now(), 'closed_by' => $manager->id]);
        $order = Order::create(['cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 50000, 'paid_at' => now()]);
        Payment::create(['order_id' => $order->id, 'method' => 'cash', 'status' => 'paid',
            'amount' => 50000, 'paid_at' => now()]);

        $this->actingAs($manager)->get(route('admin.cashier-shifts.show', $shift))
            ->assertOk()->assertSee('Hoạt động ca #'.$shift->id)
            ->assertSee($order->receiptCode())->assertSee('Tiền mặt đã thu')->assertSee('50.000');
        $this->actingAs($remoteManager)->get(route('admin.cashier-shifts.show', $shift))->assertForbidden();
        $this->actingAs($staff)->get(route('admin.cashier-shifts.show', $shift))->assertForbidden();
    }

    public function test_history_filters_by_cinema_cashier_status_and_opening_dates_with_role_scope(): void
    {
        $first = $this->cinema('Rạp lọc A');
        $second = $this->cinema('Rạp lọc B');
        $staffA = User::factory()->create(['role' => 'staff', 'cinema_id' => $first->id]);
        $staffB = User::factory()->create(['role' => 'staff', 'cinema_id' => $first->id]);
        $staffC = User::factory()->create(['role' => 'staff', 'cinema_id' => $second->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $first->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $yesterday = now()->subDay();
        $closedAtFirst = CashierShift::create(['cashier_id' => $staffA->id, 'cinema_id' => $first->id,
            'opening_cash' => 0, 'opened_at' => $yesterday, 'closed_at' => $yesterday->copy()->addHour()]);
        $openAtFirst = CashierShift::create(['cashier_id' => $staffB->id, 'cinema_id' => $first->id,
            'opening_cash' => 0, 'opened_at' => now()]);
        $closedAtSecond = CashierShift::create(['cashier_id' => $staffC->id, 'cinema_id' => $second->id,
            'opening_cash' => 0, 'opened_at' => now(), 'closed_at' => now()]);

        $this->actingAs($admin)->get(route('admin.cashier-shifts.index', [
            'history_cinema_id' => $first->id, 'history_status' => 'closed',
            'history_from' => $yesterday->toDateString(), 'history_to' => $yesterday->toDateString(),
        ]))->assertOk()->assertSee('#'.$closedAtFirst->id.' ·')
            ->assertViewHas('history', fn ($history) => $history->getCollection()->pluck('id')->all() === [$closedAtFirst->id]);
        $this->actingAs($manager)->get(route('admin.cashier-shifts.index', [
            'history_cinema_id' => $second->id, 'history_cashier_id' => $staffB->id, 'history_status' => 'open',
        ]))->assertOk()->assertSee('#'.$openAtFirst->id.' ·')
            ->assertViewHas('history', fn ($history) => $history->getCollection()->pluck('id')->all() === [$openAtFirst->id]);
        $this->actingAs($staffA)->get(route('admin.cashier-shifts.index', [
            'history_cashier_id' => $staffB->id,
        ]))->assertOk()->assertSee('#'.$closedAtFirst->id.' ·')
            ->assertDontSee('#'.$openAtFirst->id.' ·');
    }

    private function cinema(string $name): Cinema
    {
        return Cinema::create(['name' => $name, 'address' => '1 Test', 'city' => 'HCM', 'status' => 'active']);
    }

    private function assignment(Cinema $cinema, ?string $date = null, string $start = '08:00', string $end = '12:00'): CashierShiftAssignment
    {
        return CashierShiftAssignment::create(['cinema_id' => $cinema->id,
            'shift_date' => $date ?: now()->toDateString(), 'start_time' => $start, 'end_time' => $end]);
    }
}
