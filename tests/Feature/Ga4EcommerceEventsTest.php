<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Analytics\Ga4MeasurementProtocolService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GA4 recommended ecommerce events must carry value, currency and items,
 * or GA4's monetization reports stay empty. Browser events only fire for
 * visitors who accepted cookies.
 */
class Ga4EcommerceEventsTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::set('ga4.measurement_id', 'G-TEST');

        $category = Category::create(['slug' => 'kitchen', 'name' => 'Kitchen']);
        $product = Product::create([
            'category_id' => $category->id, 'title' => 'Glass Kettle', 'slug' => 'glass-kettle',
            'price' => 30.0, 'images' => [], 'is_active' => true,
        ]);
        $this->variant = $product->variants()->create([
            'sku' => 'KETTLE-1', 'option_label' => 'Clear', 'cost_price' => 10, 'price' => 30,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);
    }

    private function consented(): static
    {
        return $this->withCookie('analytics_consent', 'granted');
    }

    public function test_consent_mode_v2_signals_are_set_before_the_tag_is_configured(): void
    {
        $html = $this->consented()->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression("/gtag\\('consent', 'default', \\{.*ad_user_data: 'granted',.*ad_personalization: 'granted'.*\\}\\);.*gtag\\('js'/s", $html);
    }

    public function test_a_product_page_sends_view_item_with_its_item(): void
    {
        $response = $this->consented()->get(route('products.show', 'glass-kettle'));

        $response->assertOk()
            ->assertSee("gtag('event', \"view_item\", {\"currency\":\"USD\",\"value\":30,\"items\":[{\"item_id\":\"", false)
            ->assertSee('"item_name":"Glass Kettle","item_category":"Kitchen","price":30,"quantity":1}', false);
    }

    public function test_without_consent_events_still_go_to_ga4_as_cookieless_pings(): void
    {
        $this->withCookie('analytics_consent', 'denied')
            ->get(route('products.show', 'glass-kettle'))
            ->assertOk()
            ->assertSee("analytics_storage: 'denied'", false)
            ->assertSee("gtag('event', \"view_item\"", false);
    }

    public function test_adding_to_cart_sends_add_to_cart_on_the_next_page(): void
    {
        $this->consented()->from(route('home'))
            ->post(route('cart.store'), ['product_variant_id' => $this->variant->id, 'quantity' => 2])
            ->assertRedirect(route('home'));

        $this->consented()->get(route('home'))
            ->assertSee("gtag('event', \"add_to_cart\", {\"currency\":\"USD\",\"value\":60,", false)
            ->assertSee('"item_id":"KETTLE-1","item_name":"Glass Kettle","item_category":"Kitchen","item_variant":"Clear","price":30,"quantity":2', false);

        // Flashed once: a later page doesn't repeat it.
        $this->consented()->get(route('home'))->assertDontSee('add_to_cart', false);
    }

    public function test_the_checkout_page_sends_begin_checkout_with_the_cart_items(): void
    {
        $user = User::factory()->create();
        Cart::create(['user_id' => $user->id])->items()->create(['product_variant_id' => $this->variant->id, 'quantity' => 1]);

        $this->actingAs($user)->consented()->get(route('checkout.show'))
            ->assertOk()
            ->assertSee("gtag('event', \"begin_checkout\", {\"currency\":\"USD\",\"value\":30,", false)
            ->assertSee('"item_id":"KETTLE-1"', false);
    }

    private function paidOrder(?User $user = null): Order
    {
        $order = Order::create([
            'order_number' => 'SHB-20001', 'user_id' => $user?->id, 'email' => 'jane@example.com', 'phone' => '5125550100',
            'shipping_name' => 'Jane Doe', 'shipping_address_line1' => '123 Main St', 'shipping_city' => 'Austin',
            'shipping_state' => 'TX', 'shipping_zip' => '78701', 'shipping_country' => 'US', 'shipping_method' => 'standard',
            'subtotal' => 60, 'shipping_total' => 5, 'tax_total' => 4.8, 'total' => 69.8, 'currency' => 'USD', 'status' => 'paid',
        ]);
        $order->items()->create([
            'product_variant_id' => $this->variant->id, 'product_title' => 'Glass Kettle', 'variant_option_label' => 'Clear',
            'sku' => 'KETTLE-1', 'source_vendor' => 'cj', 'unit_price' => 30, 'unit_cost' => 10, 'quantity' => 2, 'line_total' => 60,
        ]);

        return $order;
    }

    public function test_the_order_success_page_sends_purchase_with_items_shipping_and_tax(): void
    {
        $user = User::factory()->create();
        $order = $this->paidOrder($user);

        $this->actingAs($user)->consented()->get(route('order-success', $order))
            ->assertOk()
            ->assertSee('gtag(\'event\', \'purchase\', {"transaction_id":"SHB-20001","currency":"USD","value":69.8,"shipping":5,"tax":4.8,"items":[{"item_id":"KETTLE-1","item_name":"Glass Kettle","item_variant":"Clear","price":30,"quantity":2}]}', false);
    }

    public function test_the_server_side_purchase_hit_carries_the_same_items(): void
    {
        AppSetting::set('ga4.api_secret', 'secret');
        Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);
        $order = $this->paidOrder();
        $event = AnalyticsEvent::create([
            'session_id' => 'sess-1', 'event_name' => 'purchase', 'event_id' => 'purchase-SHB-20001',
            'order_id' => $order->id, 'value' => 69.8, 'currency' => 'USD',
        ]);

        app(Ga4MeasurementProtocolService::class)->sendPurchase($event);

        Http::assertSent(function (ClientRequest $request) {
            $params = $request->data()['events'][0]['params'] ?? [];

            return ($params['transaction_id'] ?? null) === 'SHB-20001'
                && ($params['value'] ?? null) === 69.8
                && ($params['items'][0]['item_id'] ?? null) === 'KETTLE-1'
                && ($params['items'][0]['quantity'] ?? null) === 2;
        });
    }
}
