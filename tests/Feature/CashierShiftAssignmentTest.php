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

    public function test_admin_and_manager_assign_staff_only_within_their_cinema(): void
    {
        $first = $this->cinema('Rạp A');
        $second = $this->cinema('Rạp B');
        $staffA = User::factory()->create(['role' => 'staff', 'cinema_id' => $first->id]);
        $staffB = User::factory()->create(['role' => 'staff', 'cinema_id' => $second->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $first->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = ['cinema_id' => $first->id, 'staff_id' => $staffA->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '12:00'];

        $this->actingAs($manager)->post(route('admin.cashier-shifts.assignments.store'), $payload)
            ->assertSessionHas('success');
        $this->assertDatabaseHas('cashier_shift_assignments', ['staff_id' => $staffA->id, 'cinema_id' => $first->id]);
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, ['cinema_id' => $second->id, 'staff_id' => $staffB->id]))
            ->assertForbidden();
        $this->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, ['staff_id' => $staffB->id, 'start_time' => '13:00', 'end_time' => '17:00']))
            ->assertSessionHasErrors('staff_id');

        $this->actingAs($admin)->post(route('admin.cashier-shifts.assignments.store'), array_replace($payload, [
            'cinema_id' => $second->id, 'staff_id' => $staffB->id,
        ]))->assertSessionHas('success');
        $this->actingAs($staffA)->post(route('admin.cashier-shifts.assignments.store'), $payload)->assertForbidden();
    }

    public function test_overlap_is_rejected_but_adjacent_shifts_are_allowed(): void
    {
        $cinema = $this->cinema('Rạp lịch');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $payload = ['cinema_id' => $cinema->id, 'staff_id' => $staff->id,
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

    public function test_staff_can_open_only_an_unused_shift_assigned_to_them_today(): void
    {
        $cinema = $this->cinema('Rạp phân ca');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $other = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $assignment = $this->assignment($cinema, $staff);
        $otherAssignment = $this->assignment($cinema, $other);
        $tomorrow = $this->assignment($cinema, $staff, now()->addDay()->toDateString(), '13:00', '17:00');

        $this->actingAs($staff)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Chọn ca đã phân')->assertSee('value="'.$assignment->id.'"', false)
            ->assertDontSee('value="'.$tomorrow->id.'"', false);
        $this->post(route('admin.cashier-shifts.open'), ['opening_cash' => 0])->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.open'), ['opening_cash' => 0, 'assignment_id' => $otherAssignment->id])
            ->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.open'), ['opening_cash' => 0, 'assignment_id' => $tomorrow->id])
            ->assertSessionHasErrors('assignment_id');
        $this->post(route('admin.cashier-shifts.open'), ['opening_cash' => 0, 'assignment_id' => $assignment->id])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('cashier_shifts', ['cashier_id' => $staff->id, 'shift_assignment_id' => $assignment->id]);
        $this->post(route('admin.cashier-shifts.open'), ['opening_cash' => 0, 'assignment_id' => $assignment->id])
            ->assertSessionHasErrors('shift');
    }

    public function test_manager_can_review_closed_shift_activity_but_not_another_cinemas_shift(): void
    {
        $cinema = $this->cinema('Rạp báo cáo');
        $remote = $this->cinema('Rạp khác');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $remoteManager = User::factory()->create(['role' => 'manager', 'cinema_id' => $remote->id]);
        $assignment = $this->assignment($cinema, $staff);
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

    private function cinema(string $name): Cinema
    {
        return Cinema::create(['name' => $name, 'address' => '1 Test', 'city' => 'HCM', 'status' => 'active']);
    }

    private function assignment(Cinema $cinema, User $staff, ?string $date = null, string $start = '08:00', string $end = '12:00'): CashierShiftAssignment
    {
        return CashierShiftAssignment::create(['cinema_id' => $cinema->id, 'staff_id' => $staff->id,
            'shift_date' => $date ?: now()->toDateString(), 'start_time' => $start, 'end_time' => $end]);
    }
}
