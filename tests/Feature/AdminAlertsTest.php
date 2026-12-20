<?php

namespace Tests\Feature;

use App\Exceptions\VendorApiException;
use App\Jobs\SendTelegramAlert;
use App\Models\Order;
use App\Models\Product;
use App\Services\Alerts\TelegramClient;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Payment\StripeRefundService;
use App\Services\Vendor\CJService;
use App\Services\Vendor\ProductStockMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class AdminAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'secret-token', 'services.telegram.chat_id' => '42']);
        Mail::fake();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function order(string $vendor, array $overrides = []): Order
    {
        $product = Product::create(['source_vendor' => $vendor, 'title' => 'Mug <Large>', 'slug' => 'mug-'.$vendor, 'price' => 25]);
        $variant = $product->variants()->create([
            'sku' => 'MUG-'.$vendor, 'vendor_sku' => 'V1', 'option_label' => 'Blue', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);
        $order = Order::create([
            'order_number' => 'SHB-10001', 'email' => 'jane@example.com', 'phone' => '5125550100',
            'shipping_name' => 'Jane Doe', 'shipping_address_line1' => '123 Main St', 'shipping_city' => 'Austin',
            'shipping_state' => 'TX', 'shipping_zip' => '78701', 'shipping_country' => 'US', 'shipping_method' => 'standard',
            'subtotal' => 50, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 50, 'currency' => 'USD',
            'status' => 'paid', 'release_at' => now()->subMinute(), ...$overrides,
        ]);
        $order->items()->create([
            'product_variant_id' => $variant->id, 'product_title' => $product->title, 'variant_option_label' => 'Blue',
            'sku' => $variant->sku, 'source_vendor' => $vendor, 'unit_price' => 25, 'unit_cost' => 8, 'quantity' => 2, 'line_total' => 50,
        ]);

        return $order;
    }

    private function assertAlerted(string $text, bool $silent = false): void
    {
        Queue::assertPushed(SendTelegramAlert::class, 1);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, $text) && $job->silent === $silent);
    }

    private function mockCj(?VendorApiException $failure = null): void
    {
        $this->partialMock(CJService::class, function ($mock) use ($failure) {
            $mock->shouldReceive('configured')->andReturn(true);
            $mock->shouldReceive('findOrderByExternalId')->andReturn(null);
            $create = $mock->shouldReceive('createOrder');
            $failure ? $create->andThrow($failure) : $create->andReturn(['orderId' => 'CJ-555']);
        });
    }

    private function postPaymentSucceeded(Order $order): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test']);
        $order->payment()->create(['stripe_payment_intent_id' => 'pi_1', 'amount' => 50, 'currency' => 'USD', 'status' => 'processing']);
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1', 'object' => 'payment_intent']]]);
        $time = time();

        $this->call('POST', route('stripe.webhook'), server: [
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$payload}", 'whsec_test'),
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload)->assertOk();
    }

    public function test_a_paid_order_is_announced_silently_without_customer_details(): void
    {
        $order = $this->order('cj', ['status' => 'pending_payment', 'release_at' => null]);

        $this->postPaymentSucceeded($order);

        $this->assertSame('paid', $order->refresh()->status);
        $this->assertAlerted('2 × Mug &lt;Large&gt; / Blue', silent: true);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, '#SHB-10001 · $50.00')
            && str_contains($job->html, route('admin.orders.show', $order))
            && ! str_contains($job->html, 'Jane') && ! str_contains($job->html, 'jane@'));
    }

    public function test_a_payment_for_an_expired_order_raises_an_alert(): void
    {
        $order = $this->order('cj', ['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->postPaymentSucceeded($order);

        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertAlerted('Payment received for a cancelled order');
    }

    public function test_an_order_accepted_by_cj_asks_for_payment_once(): void
    {
        $this->mockCj();
        $order = $this->order('cj');

        app(FulfillmentEngine::class)->submitReadyOrders();
        app(FulfillmentEngine::class)->submitVendorOrder($order->vendorOrders()->first());

        $this->assertAlerted('Pay CJDropshipping');
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'CJ-555') && str_contains($job->html, '$16.00'));
    }

    public function test_a_rejected_vendor_order_raises_an_alert_with_the_address_hidden(): void
    {
        $this->mockCj(new VendorApiException('Invalid address: Jane Doe, 123 Main St'));
        $this->order('cj');

        app(FulfillmentEngine::class)->submitReadyOrders();

        $this->assertAlerted('Invalid address: [hidden], [hidden]');
    }

    public function test_an_order_with_no_automated_vendor_is_reported_once_across_runs(): void
    {
        $this->order('manual');

        app(FulfillmentEngine::class)->submitReadyOrders();
        app(FulfillmentEngine::class)->submitReadyOrders();

        $this->assertAlerted('Order these items by hand');
    }

    public function test_a_failed_refund_raises_an_alert(): void
    {
        $order = $this->order('cj');

        app(StripeRefundService::class)->refund($order, 12.5, 'Test');

        $this->assertAlerted('Refund failed: $12.50');
    }

    public function test_an_ongoing_vendor_outage_is_reported_once(): void
    {
        $monitor = app(ProductStockMonitor::class);

        $monitor->recordOutage('cj', 'Token expired');
        $monitor->recordOutage('cj', 'Token expired');

        $this->assertAlerted('CJDropshipping is not reachable');
    }

    public function test_nothing_is_queued_until_telegram_is_set_up(): void
    {
        config(['services.telegram.chat_id' => null]);

        app(ProductStockMonitor::class)->recordOutage('cj', 'Token expired');

        Queue::assertNothingPushed();
    }

    public function test_the_message_is_sent_to_the_configured_chat(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        (new SendTelegramAlert('<b>Hi</b>', silent: true))->handle(app(TelegramClient::class));

        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/botsecret-token/sendMessage'
            && $request['chat_id'] === '42' && $request['text'] === '<b>Hi</b>' && $request['disable_notification'] === true);
    }

    public function test_a_connection_error_never_reveals_the_bot_token(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/botsecret-token/sendMessage'));

        try {
            app(TelegramClient::class)->sendMessage('Hi');
            $this->fail('Expected the connection error to be reported.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('secret-token', (string) $e);
        }
    }
}
