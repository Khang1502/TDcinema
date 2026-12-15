<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPublicCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_orders_have_unique_readable_codes_without_changing_their_existing_qr_tokens(): void
    {
        $orders = collect(range(1, 30))->map(fn () => Order::create([
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 10000,
        ]));

        $this->assertSame(30, $orders->pluck('public_code')->unique()->count());
        foreach ($orders as $order) {
            $this->assertMatchesRegularExpression('/^TD-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $order->public_code);
            $this->assertStringNotContainsString('0', $order->public_code);
            $this->assertStringNotContainsString('1', $order->public_code);
            $this->assertNotSame($order->qr_token, $order->public_code);
        }
    }
}
