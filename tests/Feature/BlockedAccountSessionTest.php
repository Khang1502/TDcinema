<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlockedAccountSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocked_customer_with_an_existing_session_cannot_use_account_routes(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active', 'is_active' => true]);

        $this->actingAs($customer);
        $customer->update(['status' => 'blocked', 'is_active' => false]);

        $this->get(route('customer.tickets'))->assertForbidden();
        $this->assertGuest();
    }

    public function test_blocked_staff_with_an_existing_session_cannot_use_admin_routes(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'is_active' => true]);

        $this->actingAs($staff);
        $staff->update(['status' => 'blocked', 'is_active' => false]);

        $this->get(route('admin.tickets.index'))->assertForbidden();
        $this->assertGuest();
    }

    public function test_blocked_account_cannot_keep_a_session_on_public_routes(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active', 'is_active' => true]);

        $this->actingAs($customer);
        $customer->update(['status' => 'blocked', 'is_active' => false]);

        $this->get(route('home'))->assertForbidden();
        $this->assertGuest();
    }

    public function test_customer_cannot_gain_admin_access_from_a_stale_permissions_field(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'is_active' => true,
            'admin_permissions' => ['dashboard.view', 'tickets.manage'],
        ]);

        $this->actingAs($customer)->get(route('admin.tickets.index'))->assertForbidden();
    }
}
