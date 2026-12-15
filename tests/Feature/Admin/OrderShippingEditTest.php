<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderShippingEditTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role = 'admin'): User
    {
        $this->seed(RoleSeeder::class);

        return User::factory()->create()->assignRole($role);
    }

    private function order(string $vendorStatus = 'failed', ?string $externalId = null): Order
    {
        $order = Order::create([
            'order_number' => 'SHB-'.random_int(10000, 99999),
            'email' => 'customer@example.com',
            'shipping_name' => 'John',
            'shipping_address_line1' => '500 Market Street',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 14.98,
            'shipping_total' => 10.28,
            'tax_total' => 1.09,
            'total' => 26.35,
            'currency' => 'USD',
            'status' => 'paid',
        ]);

        $order->items()->create([
            'product_title' => 'Handbag', 'sku' => 'ALI-1', 'source_vendor' => 'aliexpress',
            'unit_price' => 14.98, 'unit_cost' => 13.62, 'quantity' => 1, 'line_total' => 14.98,
        ]);

        $order->vendorOrders()->create([
            'vendor' => 'aliexpress',
            'internal_reference' => "{$order->order_number}-aliexpress",
            'status' => $vendorStatus,
            'vendor_external_order_id' => $externalId,
        ]);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return [
            'shipping_name' => 'John Carter',
            'phone' => '(555) 010-2030',
            'shipping_address_line1' => '501 Market Street',
            'shipping_address_line2' => 'Apt 4',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            ...$overrides,
        ];
    }

    public function test_an_admin_can_correct_a_rejected_orders_details(): void
    {
        $admin = $this->staff();
        $order = $this->order();

        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk()->assertSee('Edit Shipping Details');

        $this->actingAs($admin)
            ->put(route('admin.orders.shipping.update', $order), $this->details(['total' => 1]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('orders', ['id' => $order->id, ...$this->details()]);
        $this->assertSame('26.35', (string) $order->refresh()->total);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Order Shipping Details Updated', 'user_id' => $admin->id]);
    }

    public function test_a_one_word_name_or_missing_phone_is_rejected(): void
    {
        $order = $this->order();

        $this->actingAs($this->staff())
            ->put(route('admin.orders.shipping.update', $order), $this->details(['shipping_name' => 'John', 'phone' => '']))
            ->assertSessionHasErrorsIn('shipping', ['shipping_name', 'phone']);

        $this->assertSame('500 Market Street', $order->refresh()->shipping_address_line1);
    }

    public function test_an_order_the_vendor_already_has_cannot_be_edited(): void
    {
        $admin = $this->staff();
        $order = $this->order('submitted', '42');

        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('Edit Shipping Details');

        $this->actingAs($admin)
            ->put(route('admin.orders.shipping.update', $order), $this->details())
            ->assertSessionHas('error');

        $this->assertSame('John', $order->refresh()->shipping_name);
    }

    public function test_an_employee_cannot_edit_shipping_details(): void
    {
        $order = $this->order();

        $this->actingAs($this->staff('employee'))
            ->put(route('admin.orders.shipping.update', $order), $this->details())
            ->assertForbidden();
    }
}
