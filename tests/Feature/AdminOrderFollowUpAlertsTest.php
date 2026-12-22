<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramAlert;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Models\VendorOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminOrderFollowUpAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42']);
        Mail::fake();
        Queue::fake();
    }

    private function order(string $number, array $overrides = []): Order
    {
        return Order::create([
            'order_number' => $number, 'email' => 'jane@example.com', 'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St', 'shipping_city' => 'Austin', 'shipping_state' => 'TX',
            'shipping_zip' => '78701', 'shipping_country' => 'US', 'shipping_method' => 'standard',
            'subtotal' => 50, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 50, 'currency' => 'USD',
            'status' => 'paid', 'release_at' => now()->subHour(), ...$overrides,
        ]);
    }

    private function vendorOrder(string $number, array $attributes = [], array $order = []): VendorOrder
    {
        return VendorOrder::create([
            'order_id' => $this->order($number, $order)->id, 'vendor' => 'cj', 'internal_reference' => "{$number}-cj",
            'status' => 'submitted', 'submitted_at' => now()->subHours(7), 'vendor_status' => 'UNPAID', ...$attributes,
        ]);
    }

    public function test_unpaid_vendor_orders_are_reminded_about_once_in_one_message(): void
    {
        $this->vendorOrder('SHB-1');
        $this->vendorOrder('SHB-2', ['vendor' => 'aliexpress', 'vendor_status' => 'PLACE_ORDER_SUCCESS']);
        $this->vendorOrder('SHB-3', ['vendor_status' => null]);
        $this->vendorOrder('SHB-4', ['submitted_at' => now()->subHours(5)]);
        $this->vendorOrder('SHB-5', ['vendor_status' => 'UNSHIPPED']);
        $this->vendorOrder('SHB-6', order: ['status' => 'refunded']);
        $this->vendorOrder('SHB-7', ['vendor' => 'printful', 'vendor_status' => null]);

        $this->artisan('app:send-order-reminders')->assertSuccessful();
        $this->artisan('app:send-order-reminders')->assertSuccessful();

        Queue::assertPushed(SendTelegramAlert::class, 1);
        $html = Queue::pushed(SendTelegramAlert::class)->first()->html;
        $this->assertSame(['#SHB-1', '#SHB-2', '#SHB-3'], $this->orderNumbers($html));
        $this->assertStringContainsString('status unknown', $html);
    }

    public function test_paid_vendor_orders_without_tracking_are_reported_after_five_days(): void
    {
        $old = ['submitted_at' => now()->subDays(6)];
        $this->vendorOrder('SHB-1', ['vendor_status' => 'UNSHIPPED', ...$old]);
        $this->vendorOrder('SHB-2', ['vendor_status' => 'SHIPPED', 'tracking_number' => 'YT1', ...$old]);
        $this->vendorOrder('SHB-3', ['vendor_status' => 'CANCELLED', ...$old]);
        $this->vendorOrder('SHB-4', ['vendor' => 'printful', 'vendor_status' => 'canceled', ...$old]);
        $this->vendorOrder('SHB-5', ['vendor' => 'printful', 'vendor_status' => null, ...$old]);
        $this->vendorOrder('SHB-6', ['vendor_status' => 'UNSHIPPED', 'submitted_at' => now()->subDays(4)]);

        $this->artisan('app:send-order-reminders')->assertSuccessful();

        Queue::assertPushed(SendTelegramAlert::class, 1);
        $html = Queue::pushed(SendTelegramAlert::class)->first()->html;
        $this->assertStringContainsString('No tracking number after 5 days', $html);
        $this->assertSame(['#SHB-1', '#SHB-5'], $this->orderNumbers($html));
    }

    public function test_orders_are_not_marked_as_reminded_while_telegram_is_not_set_up(): void
    {
        config(['services.telegram.chat_id' => null]);
        $vendorOrder = $this->vendorOrder('SHB-1');

        $this->artisan('app:send-order-reminders')->assertSuccessful();

        $this->assertNull($vendorOrder->fresh()->payment_reminded_at);
    }

    public function test_a_vendor_cancelling_an_order_is_reported_once(): void
    {
        $vendorOrder = $this->vendorOrder('SHB-1');
        $engine = app(FulfillmentEngine::class);

        $engine->recordTracking($vendorOrder, ['vendor_status' => 'CANCELLED']);
        $engine->recordTracking($vendorOrder, ['vendor_status' => 'CANCELLED']);

        Queue::assertPushed(SendTelegramAlert::class, 1);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Cancelled or closed at CJDropshipping'));
    }

    public function test_a_delivered_aliexpress_order_is_not_mistaken_for_a_closed_one(): void
    {
        $delivered = $this->vendorOrder('SHB-1', ['vendor' => 'aliexpress', 'tracking_number' => 'YT1']);
        $delivered->shipments()->create(['tracking_number' => 'YT1', 'notified_at' => now()]);
        $closed = $this->vendorOrder('SHB-2', ['vendor' => 'aliexpress']);

        app(FulfillmentEngine::class)->recordTracking($delivered, ['vendor_status' => 'FINISH']);
        Queue::assertNothingPushed();

        app(FulfillmentEngine::class)->recordTracking($closed, ['vendor_status' => 'FINISH']);
        Queue::assertPushed(SendTelegramAlert::class, 1);
    }

    public function test_a_stripe_dispute_is_reported_with_its_deadline(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test', 'app.timezone' => 'UTC']);
        $this->order('SHB-1')->payment()->create(['stripe_payment_intent_id' => 'pi_1', 'amount' => 50, 'currency' => 'USD', 'status' => 'succeeded']);
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'charge.dispute.created', 'data' => ['object' => [
            'id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_1', 'amount' => 5000, 'currency' => 'usd',
            'reason' => 'product_not_received', 'evidence_details' => ['due_by' => 1798761600],
        ]]]);
        $time = time();

        $this->call('POST', route('stripe.webhook'), server: [
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$payload}", 'whsec_test'),
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload)->assertOk();

        Queue::assertPushed(fn (SendTelegramAlert $job) => ! $job->silent
            && str_contains($job->html, 'Payment dispute: 50.00 USD')
            && str_contains($job->html, '#SHB-1')
            && str_contains($job->html, 'product not received')
            && str_contains($job->html, 'Jan 1, 2027'));
    }

    public function test_a_customer_cancelling_is_reported(): void
    {
        $user = User::factory()->create();
        $order = $this->order('SHB-1', ['user_id' => $user->id, 'release_at' => now()->addHour()]);

        $this->actingAs($user)->post(route('orders.cancel.destroy', $order))->assertRedirect();

        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Order cancelled by the customer'));
    }

    public function test_only_poor_reviews_are_reported(): void
    {
        $product = Product::create(['title' => 'Mug', 'slug' => 'mug', 'price' => 25, 'is_active' => true]);
        $variant = $product->variants()->create(['sku' => 'MUG', 'option_label' => 'Blue', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        foreach ([3, 2] as $rating) {
            $user = User::factory()->create();
            $this->order("SHB-{$rating}", ['user_id' => $user->id])->items()->create([
                'product_variant_id' => $variant->id, 'product_title' => 'Mug', 'sku' => 'MUG', 'source_vendor' => 'cj',
                'unit_price' => 25, 'unit_cost' => 8, 'quantity' => 1, 'line_total' => 25,
            ]);
            $this->actingAs($user)->post(route('reviews.store', $product), ['rating' => $rating, 'body' => 'It was as it was.'])->assertRedirect();
        }

        $this->assertDatabaseCount('reviews', 2);
        Queue::assertPushed(SendTelegramAlert::class, 1);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, '2-star review'));
    }

    public function test_the_daily_summary_covers_yesterday_only(): void
    {
        $this->travelTo(now()->startOfDay()->subHours(2));
        $order = $this->vendorOrder('SHB-1')->order;
        $order->payment()->create(['stripe_payment_intent_id' => 'pi_1', 'amount' => 50, 'currency' => 'USD', 'status' => 'succeeded']);
        Refund::create(['order_id' => $order->id, 'amount' => 12.5, 'reason' => 'Test', 'status' => 'succeeded']);
        Log::error('Google Sheets sync: failed to push product row.');
        Log::error('Something else.');

        $this->travel(10)->hours();
        $this->order('SHB-2')->payment()->create(['stripe_payment_intent_id' => 'pi_2', 'amount' => 99, 'currency' => 'USD', 'status' => 'succeeded']);
        $this->artisan('app:send-daily-summary')->assertSuccessful();

        Queue::assertPushed(fn (SendTelegramAlert $job) => $job->silent
            && str_contains($job->html, 'Paid orders: 1 · $50.00')
            && str_contains($job->html, 'Refunds: 1 · $12.50')
            && str_contains($job->html, 'sync errors: 1'));
        Queue::assertPushed(fn (SendTelegramAlert $job) => $this->orderNumbers($job->html) === ['#SHB-1']);
    }

    /**
     * @return list<string>
     */
    private function orderNumbers(string $html): array
    {
        preg_match_all('/#SHB-\d+/', $html, $matches);

        return $matches[0];
    }
}
