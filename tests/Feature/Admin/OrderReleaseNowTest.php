<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\User;
use App\Services\Fulfillment\FulfillmentEngine;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class OrderReleaseNowTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function heldOrder(array $overrides = []): Order
    {
        return Order::create([
            'order_number' => 'SHB-'.random_int(10000, 99999),
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 50,
            'shipping_total' => 8.5,
            'tax_total' => 4,
            'total' => 62.5,
            'currency' => 'USD',
            'status' => 'paid',
            'release_at' => now()->addHours(2),
            ...$overrides,
        ]);
    }

    public function test_a_super_admin_can_end_the_hold_and_submit_the_order_now(): void
    {
        $superAdmin = $this->userWithRole('super-admin');
        $order = $this->heldOrder();

        $this->mock(FulfillmentEngine::class, function (MockInterface $mock) use ($order) {
            $mock->shouldReceive('routeAndSubmit')
                ->once()
                ->withArgs(fn (Order $passed) => $passed->is($order) && ! $passed->release_at->isFuture())
                ->andReturn(true);
        });

        $this->actingAs($superAdmin)
            ->post(route('admin.orders.release-now', $order))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertFalse($order->refresh()->release_at->isFuture());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Order Hold Released Early']);
    }

    public function test_a_regular_admin_cannot_release_the_hold(): void
    {
        $admin = $this->userWithRole('admin');
        $order = $this->heldOrder();

        $this->actingAs($admin)
            ->post(route('admin.orders.release-now', $order))
            ->assertForbidden();

        $this->assertTrue($order->refresh()->release_at->isFuture());
    }

    public function test_an_order_no_longer_on_hold_is_not_resubmitted(): void
    {
        $superAdmin = $this->userWithRole('super-admin');
        $order = $this->heldOrder(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->mock(FulfillmentEngine::class, fn (MockInterface $mock) => $mock->shouldNotReceive('routeAndSubmit'));

        $this->actingAs($superAdmin)
            ->post(route('admin.orders.release-now', $order))
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_only_super_admins_see_the_release_now_button(): void
    {
        $order = $this->heldOrder();

        $this->actingAs($this->userWithRole('super-admin'))
            ->get(route('admin.orders.show', $order))
            ->assertSee('Release now');

        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.orders.show', $order))
            ->assertDontSee('Release now');
    }
}
