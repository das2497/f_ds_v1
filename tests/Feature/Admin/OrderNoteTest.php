<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderNoteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function order(): Order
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
        ]);
    }

    public function test_an_admin_can_add_an_internal_note_to_an_order(): void
    {
        $admin = $this->admin();
        $order = $this->order();

        $response = $this->actingAs($admin)->post(route('admin.orders.notes.store', $order), [
            'body' => 'Customer called to confirm address.',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status', 'Note added.');

        $this->assertDatabaseHas('order_notes', [
            'order_id' => $order->id,
            'user_id' => $admin->id,
            'body' => 'Customer called to confirm address.',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.orders.show', $order))
            ->assertSee('Customer called to confirm address.');
    }

    public function test_a_note_requires_a_body(): void
    {
        $admin = $this->admin();
        $order = $this->order();

        $response = $this->actingAs($admin)->post(route('admin.orders.notes.store', $order), [
            'body' => '',
        ]);

        $response->assertSessionHasErrors('body');
        $this->assertDatabaseCount('order_notes', 0);
    }

    public function test_an_employee_cannot_add_order_notes(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create();
        $employee->assignRole('employee');

        $order = $this->order();

        $this->actingAs($employee)
            ->post(route('admin.orders.notes.store', $order), ['body' => 'Should not work.'])
            ->assertForbidden();

        $this->assertDatabaseCount('order_notes', 0);
    }
}
