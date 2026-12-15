<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodOrder, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use App\Services\PaymentAllocationService;
use App\Support\MoneyAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function mixedCapture(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp phân bổ', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim phân bổ', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHours(3), 'end_time' => now()->addHours(5),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 120000]);
        $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 120000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);

        return compact('cinema', 'order', 'ticket', 'food', 'payment', 'manager');
    }

    private function lines(Ticket $ticket, FoodOrder $food): array
    {
        return [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '40000.00'],
        ];
    }

    public function test_full_paid_capture_can_be_allocated_once_with_evidence_without_changing_original_rows(): void
    {
        extract($this->mixedCapture());

        $allocations = app(PaymentAllocationService::class)->allocate(
            $payment->id, $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc'
        );

        $this->assertCount(2, $allocations);
        $this->assertDatabaseHas('payment_allocations', ['payment_id' => $payment->id,
            'ticket_id' => $ticket->id, 'food_order_id' => null, 'amount' => '80000.00',
            'allocated_by' => $manager->id, 'evidence_reference' => 'BANK-ARCHIVE-123']);
        $this->assertDatabaseHas('payment_allocations', ['payment_id' => $payment->id,
            'ticket_id' => null, 'food_order_id' => $food->id, 'amount' => '40000.00']);
        $this->assertSame(12000000, MoneyAmount::toCents((string) $payment->fresh()->amount));
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(2, $payment->allocations()->count());

        try {
            app(PaymentAllocationService::class)->allocate($payment->id,
                $this->lines($ticket, $food), $manager, 'BANK-ARCHIVE-124', 'Ghi lại lần hai');
            $this->fail('The allocation must be immutable.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_allocations', 2);
        }
    }

    public function test_unbalanced_or_duplicate_allocation_never_writes_a_partial_ledger(): void
    {
        extract($this->mixedCapture());
        foreach ([
            [['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00']],
            [['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
                ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '40000.00']],
            [['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
                ['kind' => 'food', 'target_id' => $food->id, 'amount' => '0.00']],
            [['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
                ['kind' => 'food', 'target_id' => $food->id, 'amount' => '-40000.00']],
        ] as $lines) {
            try {
                app(PaymentAllocationService::class)->allocate($payment->id, $lines,
                    $manager, 'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
                $this->fail('Invalid partition must fail.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_allocations', 0);
            }
        }
    }

    public function test_competing_capture_or_refund_prevents_allocation(): void
    {
        extract($this->mixedCapture());
        Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 40000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_foreign_cinema_manager_cannot_allocate_capture(): void
    {
        extract($this->mixedCapture());
        $foreign = Cinema::create(['name' => 'Rạp khác', 'address' => '2 Test', 'city' => 'HCM']);
        $manager->update(['cinema_id' => $foreign->id]);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_existing_refund_or_missing_evidence_prevents_allocation(): void
    {
        extract($this->mixedCapture());
        foreach ([['', 'Đối chiếu sao kê'], ['BANK-ARCHIVE-123', '']] as [$reference, $note]) {
            try {
                app(PaymentAllocationService::class)->allocate($payment->id,
                    $this->lines($ticket, $food), $manager, $reference, $note);
                $this->fail('Evidence is required.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_allocations', 0);
            }
        }
        RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
            'amount' => 120000, 'status' => 'pending', 'reason' => 'Hoàn cũ chưa xử lý']);
        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_staff_and_foreign_target_are_rejected(): void
    {
        extract($this->mixedCapture());
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        try {
            app(PaymentAllocationService::class)->allocate($payment->id,
                $this->lines($ticket, $food), $staff,
                'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
            $this->fail('Staff cannot allocate a payment.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            $this->assertDatabaseCount('payment_allocations', 0);
        }

        $foreign = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 40000]);
        $food->update(['order_id' => $foreign->id]);
        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_allocation_rejects_share_above_target_price_even_when_total_matches(): void
    {
        extract($this->mixedCapture());
        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '90000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '30000.00'],
        ], $manager, 'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_payment_anchor_must_be_among_allocated_targets(): void
    {
        extract($this->mixedCapture());
        $other = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 80000]);
        $seat = Seat::create(['room_id' => $ticket->showtime->room_id,
            'seat_row' => 'A', 'seat_number' => 2]);
        $otherTicket = Ticket::create(['order_id' => $other->id,
            'showtime_id' => $ticket->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment->update(['ticket_id' => $otherTicket->id]);

        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_ticket_in_another_cinema_cannot_share_the_capture(): void
    {
        extract($this->mixedCapture());
        $otherCinema = Cinema::create(['name' => 'Rạp ngoài', 'address' => '2 Test', 'city' => 'HCM']);
        $otherRoom = Room::create(['cinema_id' => $otherCinema->id, 'name' => 'Phòng ngoài', 'type' => '2D']);
        $otherShowtime = Showtime::create(['movie_id' => $ticket->showtime->movie_id,
            'room_id' => $otherRoom->id, 'start_time' => now()->addHours(3),
            'end_time' => now()->addHours(5), 'base_price' => 80000, 'status' => 'active']);
        $otherSeat = Seat::create(['room_id' => $otherRoom->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $foreignTicket = Ticket::create(['order_id' => $order->id,
            'showtime_id' => $otherShowtime->id, 'seat_id' => $otherSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment->update(['ticket_id' => $foreignTicket->id]);

        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($foreignTicket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_food_linked_to_ticket_in_another_order_is_rejected(): void
    {
        extract($this->mixedCapture());
        $other = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 80000]);
        $seat = Seat::create(['room_id' => $ticket->showtime->room_id,
            'seat_row' => 'A', 'seat_number' => 2]);
        $otherTicket = Ticket::create(['order_id' => $other->id,
            'showtime_id' => $ticket->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $food->update(['ticket_id' => $otherTicket->id]);

        $this->expectException(ValidationException::class);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
    }

    public function test_only_a_paid_positive_capture_can_be_allocated(): void
    {
        extract($this->mixedCapture());
        foreach ([['failed', 120000], ['paid', 0]] as [$status, $amount]) {
            $payment->update(['status' => $status, 'amount' => $amount]);
            try {
                app(PaymentAllocationService::class)->allocate($payment->id,
                    $this->lines($ticket, $food), $manager,
                    'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');
                $this->fail('Only paid positive captures can be allocated.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_allocations', 0);
            }
        }
    }

    public function test_migration_refuses_to_drop_an_existing_allocation(): void
    {
        extract($this->mixedCapture());
        app(PaymentAllocationService::class)->allocate($payment->id,
            $this->lines($ticket, $food), $manager,
            'BANK-ARCHIVE-123', 'Đối chiếu sao kê và hóa đơn gốc');

        $migration = require database_path('migrations/2026_12_07_000004_create_payment_allocations.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
