<?php

namespace Tests\Feature;

use App\Mail\ContactMessageMail;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function input(array $overrides = []): array
    {
        return [
            'name' => 'Jane Buyer',
            'email' => 'jane@example.com',
            'topic' => 'return',
            'order_number' => 'SHB-1001',
            'message' => "The lamp <b>broke</b>.\nCan I return it?",
            'website' => '',
            ...$overrides,
        ];
    }

    public function test_the_page_is_linked_and_fills_in_a_signed_in_customer(): void
    {
        $user = User::factory()->create();

        $this->get(route('home'))->assertSee('href="'.route('contact').'"', false);
        $this->get(route('sitemap'))->assertSee('<loc>'.route('contact').'</loc>', false);
        $this->actingAs($user)->get(route('contact'))
            ->assertOk()
            ->assertSee('value="'.$user->email.'"', false)
            ->assertSee('"ContactPage"', false);
    }

    public function test_a_signed_in_customer_is_offered_only_their_own_orders(): void
    {
        $user = User::factory()->create();

        foreach (['MINE-1' => $user->id, 'OTHER-1' => User::factory()->create()->id] as $number => $userId) {
            Order::create([
                'order_number' => $number, 'user_id' => $userId, 'email' => 'buyer@example.com', 'status' => 'paid',
                'shipping_name' => 'Buyer', 'shipping_address_line1' => '1 Main St', 'shipping_city' => 'Austin',
                'shipping_state' => 'TX', 'shipping_zip' => '78701', 'shipping_country' => 'US', 'shipping_method' => 'standard', 'subtotal' => 10, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 10, 'currency' => 'USD',
            ]);
        }

        $this->get(route('contact'))->assertOk()->assertDontSee('recentOrders');
        $this->actingAs($user)->get(route('contact'))->assertSee('<option value="MINE-1">', false)->assertDontSee('OTHER-1');
    }

    public function test_a_message_reaches_support_and_can_be_replied_to(): void
    {
        Mail::fake();

        $this->post(route('contact.store'), $this->input())->assertRedirect(route('contact'))->assertSessionHas('status');

        Mail::assertQueued(ContactMessageMail::class, function (ContactMessageMail $mail): bool {
            $mail->assertTo(config('store.contact.email'));
            $mail->assertHasReplyTo('jane@example.com', 'Jane Buyer');
            $mail->assertHasSubject('Contact form: Return or refund (order SHB-1001)');
            $mail->assertSeeInHtml('The lamp &lt;b&gt;broke&lt;/b&gt;.<br />', false);

            return true;
        });
    }

    public function test_incomplete_messages_are_refused(): void
    {
        Mail::fake();

        $this->post(route('contact.store'), $this->input(['name' => '', 'email' => 'nope', 'topic' => 'spam', 'message' => 'Hi']))
            ->assertSessionHasErrors(['name', 'email', 'topic', 'message']);

        Mail::assertNothingQueued();
    }

    public function test_a_bot_that_fills_the_hidden_field_sends_nothing(): void
    {
        Mail::fake();

        $this->post(route('contact.store'), $this->input(['website' => 'https://spam.example']))->assertRedirect(route('contact'));

        Mail::assertNothingQueued();
        $this->assertDatabaseEmpty('contact_messages');
    }

    public function test_repeated_messages_are_limited(): void
    {
        Mail::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('contact.store'), $this->input())->assertRedirect();
        }

        $this->post(route('contact.store'), $this->input())->assertTooManyRequests();
    }
}
