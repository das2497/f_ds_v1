<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendTelegramAlert;
use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ContactMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_a_sent_message_is_saved_and_announced_without_customer_details(): void
    {
        config(['services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42']);
        Mail::fake();
        Queue::fake();

        $this->post(route('contact.store'), [
            'name' => 'Jane Buyer', 'email' => 'jane@example.com', 'topic' => 'return', 'message' => 'The lamp broke.',
        ])->assertRedirect();

        $message = ContactMessage::sole();
        $this->assertSame(['Jane Buyer', 'The lamp broke.', null], [$message->name, $message->message, $message->read_at]);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, route('admin.messages.show', $message))
            && ! str_contains($job->html, 'jane@example.com') && ! str_contains($job->html, 'Jane') && ! str_contains($job->html, 'lamp'));
    }

    public function test_opening_a_message_marks_it_read_and_it_can_be_marked_unread_again(): void
    {
        $message = ContactMessage::factory()->create(['message' => 'Hello <script>alert(1)</script>']);
        $this->actingAs($this->userWithRole('admin'));

        $this->get(route('admin.messages'))->assertOk()->assertSee('1<span class="visually-hidden"> unread</span>', false);
        $this->get(route('admin.messages.show', $message))->assertOk()->assertSee('Hello &lt;script&gt;', false)->assertDontSee(' unread</span>', false);
        $this->assertNotNull($message->fresh()->read_at);

        $this->post(route('admin.messages.unread', $message))->assertRedirect(route('admin.messages'));
        $this->assertNull($message->fresh()->read_at);
    }

    public function test_messages_can_be_filtered_and_searched(): void
    {
        ContactMessage::factory()->create(['name' => 'Unread Una']);
        ContactMessage::factory()->create(['name' => 'Read Rita', 'order_number' => 'SHB-77', 'read_at' => now()]);
        $this->actingAs($this->userWithRole('admin'));

        $this->get(route('admin.messages', ['status' => 'unread']))->assertSee('Unread Una')->assertDontSee('Read Rita');
        $this->get(route('admin.messages', ['q' => 'SHB-77']))->assertSee('Read Rita')->assertDontSee('Unread Una');
    }

    public function test_an_order_placed_with_another_email_is_flagged(): void
    {
        $order = Order::create([
            'order_number' => 'SHB-1', 'email' => 'owner@example.com', 'status' => 'paid', 'shipping_name' => 'Owner',
            'shipping_address_line1' => '1 Main St', 'shipping_city' => 'Austin', 'shipping_state' => 'TX', 'shipping_zip' => '78701',
            'shipping_country' => 'US', 'shipping_method' => 'standard', 'subtotal' => 10, 'shipping_total' => 0, 'tax_total' => 0,
            'total' => 10, 'currency' => 'USD',
        ]);
        $this->actingAs($this->userWithRole('admin'));

        $own = ContactMessage::factory()->create(['email' => 'Owner@example.com', 'order_number' => '#SHB-1']);
        $other = ContactMessage::factory()->create(['email' => 'stranger@example.com', 'order_number' => 'SHB-1']);

        $this->get(route('admin.messages.show', $own))->assertSee(route('admin.orders.show', $order))->assertDontSee('different email address');
        $this->get(route('admin.messages.show', $other))->assertSee('different email address');
    }

    public function test_a_message_can_be_deleted(): void
    {
        $message = ContactMessage::factory()->create();

        $this->actingAs($this->userWithRole('admin'))->delete(route('admin.messages.destroy', $message))->assertRedirect(route('admin.messages'));

        $this->assertModelMissing($message);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Contact Message Deleted']);
    }

    public function test_employees_and_guests_cannot_read_messages(): void
    {
        $message = ContactMessage::factory()->create();

        $this->get(route('admin.messages'))->assertRedirect(route('login'));
        $this->actingAs($this->userWithRole('employee'));
        $this->get(route('admin.messages'))->assertForbidden();
        $this->get(route('admin.messages.show', $message))->assertForbidden();
    }
}
