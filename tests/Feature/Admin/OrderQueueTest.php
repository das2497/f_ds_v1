<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\VendorOrder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderQueueTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = [], ?string $vendor = null): Order
    {
        $order = Order::create([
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
            ...$overrides,
        ]);

        if ($vendor) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_title' => 'Lamp',
                'sku' => 'LAMP-1',
                'source_vendor' => $vendor,
                'unit_price' => 50,
                'unit_cost' => 20,
                'quantity' => 1,
                'line_total' => 50,
            ]);
        }

        return $order;
    }

    public function test_orders_can_be_filtered_by_vendor_date_and_total(): void
    {
        $admin = $this->userWithRole('admin');
        $cj = $this->order(['order_number' => 'SHB-11111', 'total' => 20], 'cj');
        $ali = $this->order(['order_number' => 'SHB-22222', 'total' => 80], 'aliexpress');
        $old = $this->order(['order_number' => 'SHB-33333', 'total' => 80], 'aliexpress');
        $old->forceFill(['created_at' => now()->subMonth()])->save();

        $this->actingAs($admin)->get(route('admin.orders', ['vendor' => 'aliexpress', 'total_min' => 50, 'date_from' => now()->subDay()->toDateString()]))
            ->assertOk()
            ->assertSee('SHB-22222')
            ->assertDontSee('SHB-11111')
            ->assertDontSee('SHB-33333');
    }

    public function test_the_status_filter_matches_the_queue_badges(): void
    {
        $admin = $this->userWithRole('admin');
        $failed = $this->order(['order_number' => 'SHB-40001']);
        VendorOrder::create(['order_id' => $failed->id, 'vendor' => 'cj', 'internal_reference' => 'r1', 'status' => 'failed']);
        $submitted = $this->order(['order_number' => 'SHB-40002']);
        VendorOrder::create(['order_id' => $submitted->id, 'vendor' => 'cj', 'internal_reference' => 'r2', 'status' => 'submitted']);
        $this->order(['order_number' => 'SHB-40003', 'release_at' => now()->addHour()]);

        $this->actingAs($admin)->get(route('admin.orders', ['status' => 'failed']))
            ->assertSee('SHB-40001')->assertDontSee('SHB-40002')->assertDontSee('SHB-40003');

        $this->actingAs($admin)->get(route('admin.orders', ['status' => 'submitted']))
            ->assertSee('SHB-40002')->assertDontSee('SHB-40001')->assertDontSee('SHB-40003');

        $this->actingAs($admin)->get(route('admin.orders', ['status' => 'hold']))
            ->assertSee('SHB-40003')->assertDontSee('SHB-40001')->assertDontSee('SHB-40002');
    }

    public function test_orders_can_be_sorted_by_a_column(): void
    {
        $admin = $this->userWithRole('admin');
        $this->order(['order_number' => 'SHB-50001', 'total' => 90]);
        $this->order(['order_number' => 'SHB-50002', 'total' => 10]);
        $this->order(['order_number' => 'SHB-50003', 'total' => 50]);

        $this->actingAs($admin)->get(route('admin.orders', ['sort' => 'total', 'direction' => 'asc']))
            ->assertSeeInOrder(['SHB-50002', 'SHB-50003', 'SHB-50001']);
    }

    public function test_page_size_limits_the_rows(): void
    {
        $admin = $this->userWithRole('admin');
        foreach (range(1, 25) as $i) {
            $this->order(['order_number' => 'SHB-6'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)]);
        }

        $this->actingAs($admin)->get(route('admin.orders'))->assertSee('showing 1–20');
        $this->actingAs($admin)->get(route('admin.orders', ['per_page' => 50]))->assertSee('showing 1–25');
    }

    public function test_an_admin_can_save_their_own_columns_order_and_page_size(): void
    {
        $admin = $this->userWithRole('admin');
        $other = User::factory()->create();
        $other->assignRole('admin');
        $this->order(['order_number' => 'SHB-70001', 'email' => 'buyer@example.com']);

        $this->actingAs($admin)->put(route('admin.orders.queue-preferences'), [
            'columns' => ['email', 'total'],
            'per_page' => 50,
        ])->assertRedirect()->assertSessionHas('status');

        $this->actingAs($admin)->get(route('admin.orders'))
            ->assertSee('buyer@example.com')
            ->assertSeeInOrder(['Order Ref', 'Email', 'Total'])
            ->assertDontSee('>Customer<', false)
            ->assertSee('<option value="50" selected>', false);

        $this->actingAs($other)->get(route('admin.orders'))
            ->assertDontSee('buyer@example.com');

        $this->actingAs($admin)->put(route('admin.orders.queue-preferences'), ['reset' => 1]);
        $this->actingAs($admin)->get(route('admin.orders'))->assertDontSee('buyer@example.com');
    }

    public function test_unknown_columns_are_rejected(): void
    {
        $this->actingAs($this->userWithRole('admin'))->put(route('admin.orders.queue-preferences'), [
            'columns' => ['password'],
            'per_page' => 20,
        ])->assertSessionHasErrors('columns.0');
    }

    public function test_a_super_admin_can_delete_an_order_after_typing_its_number(): void
    {
        config(['store.order_deletion' => true]);
        $superAdmin = $this->userWithRole('super-admin');
        $order = $this->order(['order_number' => 'SHB-80001'], 'cj');

        $this->actingAs($superAdmin)->delete(route('admin.orders.destroy', $order), ['confirm_order_number' => 'SHB-8000'])
            ->assertSessionHasErrors('confirm_order_number');
        $this->assertModelExists($order);

        $this->actingAs($superAdmin)->delete(route('admin.orders.destroy', $order), ['confirm_order_number' => 'SHB-80001'])
            ->assertRedirect(route('admin.orders'));

        $this->assertModelMissing($order);
        $this->assertDatabaseMissing('order_items', ['order_id' => $order->id]);
        $this->assertTrue(AuditLog::where('action', 'Order Deleted')->where('details', 'like', '%SHB-80001%')->exists());
    }

    public function test_other_admins_cannot_delete_orders(): void
    {
        config(['store.order_deletion' => true]);
        $admin = $this->userWithRole('admin');
        $order = $this->order(['order_number' => 'SHB-80002']);

        $this->actingAs($admin)->get(route('admin.orders'))->assertOk()->assertDontSee('data-delete-order', false);
        $this->actingAs($admin)->delete(route('admin.orders.destroy', $order), ['confirm_order_number' => 'SHB-80002'])
            ->assertForbidden();
        $this->assertModelExists($order);
    }

    public function test_a_super_admin_can_delete_several_orders_at_once_after_typing_delete(): void
    {
        config(['store.order_deletion' => true]);
        $superAdmin = $this->userWithRole('super-admin');
        $first = $this->order(['order_number' => 'SHB-90001'], 'cj');
        $second = $this->order(['order_number' => 'SHB-90002']);
        $kept = $this->order(['order_number' => 'SHB-90003']);

        $this->actingAs($superAdmin)->get(route('admin.orders'))
            ->assertSee('name="ids[]"', false)
            ->assertSee('id="orderBulkModal"', false);

        $this->actingAs($superAdmin)->delete(route('admin.orders.bulk-destroy'), [
            'ids' => [$first->id, $second->id],
            'confirm_text' => 'delete',
        ])->assertSessionHasErrors('confirm_text');
        $this->assertModelExists($first);

        $this->actingAs($superAdmin)->delete(route('admin.orders.bulk-destroy'), [
            'ids' => [$first->id, $second->id],
            'confirm_text' => 'DELETE',
            'status' => 'paid',
        ])->assertRedirect(route('admin.orders', ['status' => 'paid']))
            ->assertSessionHas('status', '2 orders deleted.');

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
        $this->assertModelExists($kept);
        $this->assertDatabaseMissing('order_items', ['order_id' => $first->id]);

        $log = AuditLog::where('action', 'Order Deleted')->latest('id')->first();
        $this->assertStringContainsString('2 deleted in bulk', $log->details);
        $this->assertStringContainsString('SHB-90001', $log->details);
        $this->assertStringContainsString('SHB-90002', $log->details);
    }

    public function test_bulk_delete_needs_a_selection(): void
    {
        config(['store.order_deletion' => true]);
        $this->actingAs($this->userWithRole('super-admin'))
            ->delete(route('admin.orders.bulk-destroy'), ['confirm_text' => 'DELETE'])
            ->assertSessionHasErrors('ids');
    }

    public function test_other_admins_cannot_bulk_delete_orders(): void
    {
        config(['store.order_deletion' => true]);
        $admin = $this->userWithRole('admin');
        $order = $this->order(['order_number' => 'SHB-90004']);

        $this->actingAs($admin)->get(route('admin.orders'))->assertDontSee('name="ids[]"', false);
        $this->actingAs($admin)->delete(route('admin.orders.bulk-destroy'), ['ids' => [$order->id], 'confirm_text' => 'DELETE'])
            ->assertForbidden();
        $this->assertModelExists($order);
    }

    public function test_order_deletion_is_off_by_default(): void
    {
        $superAdmin = $this->userWithRole('super-admin');
        $order = $this->order(['order_number' => 'SHB-90005']);

        $this->actingAs($superAdmin)->get(route('admin.orders'))->assertOk()
            ->assertDontSee('data-delete-order', false)
            ->assertDontSee('name="ids[]"', false);
        $this->actingAs($superAdmin)->get(route('admin.orders.show', $order))->assertOk()
            ->assertDontSee('data-delete-order', false);

        $this->actingAs($superAdmin)->delete(route('admin.orders.destroy', $order), ['confirm_order_number' => 'SHB-90005'])
            ->assertForbidden();
        $this->actingAs($superAdmin)->delete(route('admin.orders.bulk-destroy'), ['ids' => [$order->id], 'confirm_text' => 'DELETE'])
            ->assertForbidden();
        $this->assertModelExists($order);
    }
}
