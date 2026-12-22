<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerListTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes = []): User
    {
        $customer = User::factory()->create($attributes);
        $customer->assignRole('customer');

        return $customer;
    }

    private function paidOrder(User $user, float $total): Order
    {
        return Order::create([
            'order_number' => 'SHB-'.random_int(10000, 99999),
            'user_id' => $user->id,
            'email' => $user->email,
            'shipping_name' => $user->name,
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => $total,
            'shipping_total' => 0,
            'tax_total' => 0,
            'total' => $total,
            'currency' => 'USD',
            'status' => 'paid',
        ]);
    }

    public function test_customers_can_be_filtered_by_sign_in_orders_spend_and_status(): void
    {
        $admin = $this->admin();
        $bigSpender = $this->customer(['name' => 'Big Spender', 'google_id' => 'g-1']);
        $this->paidOrder($bigSpender, 120);
        $smallSpender = $this->customer(['name' => 'Small Spender']);
        $this->paidOrder($smallSpender, 15);
        $this->customer(['name' => 'Window Shopper']);
        $this->customer(['name' => 'Banned Buyer', 'suspended_at' => now()]);

        $this->actingAs($admin)->get(route('admin.customers', ['orders' => 'with', 'spend_min' => 100]))
            ->assertOk()->assertSee('Big Spender')->assertDontSee('Small Spender')->assertDontSee('Window Shopper');

        $this->actingAs($admin)->get(route('admin.customers', ['orders' => 'without', 'status' => 'active']))
            ->assertSee('Window Shopper')->assertDontSee('Banned Buyer')->assertDontSee('Big Spender');

        $this->actingAs($admin)->get(route('admin.customers', ['sign_in' => 'google']))
            ->assertSee('Big Spender')->assertDontSee('Small Spender');
    }

    public function test_customers_can_be_sorted_by_lifetime_spend(): void
    {
        $admin = $this->admin();
        $this->paidOrder($this->customer(['name' => 'Middle Mona']), 50);
        $this->paidOrder($this->customer(['name' => 'Top Tina']), 90);
        $this->paidOrder($this->customer(['name' => 'Low Larry']), 5);

        $this->actingAs($admin)->get(route('admin.customers', ['sort' => 'lifetime_spend', 'direction' => 'desc']))
            ->assertSeeInOrder(['Top Tina', 'Middle Mona', 'Low Larry']);
    }

    public function test_an_admin_can_save_their_own_columns_and_page_size(): void
    {
        $admin = $this->admin();
        $this->paidOrder($this->customer(['name' => 'Gina Google', 'google_id' => 'g-2']), 40);

        $this->actingAs($admin)->put(route('admin.customers.list-preferences'), [
            'columns' => ['sign_in', 'name', 'average_order'],
            'per_page' => 100,
        ])->assertRedirect()->assertSessionHas('status');

        $this->actingAs($admin)->get(route('admin.customers'))
            ->assertSeeInOrder(['Sign-in', 'Name', 'Avg. Order'])
            ->assertSee('$40.00')
            ->assertDontSee('sort=lifetime_spend')
            ->assertSee('<option value="100" selected>', false);

        $this->actingAs($admin)->put(route('admin.customers.list-preferences'), ['reset' => 1]);
        $this->actingAs($admin)->get(route('admin.customers'))->assertSee('sort=lifetime_spend');
    }
}
