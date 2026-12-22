<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Analytics\StoreEcommerceReport;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StoreEcommerceReportTest extends TestCase
{
    use RefreshDatabase;

    private Product $mug;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mug = Product::create(['source_vendor' => 'cj', 'title' => 'Blue Mug', 'slug' => 'blue-mug', 'price' => 25]);
        $this->mug->variants()->create([
            'sku' => 'MUG-1', 'vendor_sku' => 'V1', 'option_label' => 'Blue', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        // Three sessions: one only looks around, one adds to cart, one buys.
        $this->event('s1', 'page_view');
        $this->event('s2', 'page_view');
        $this->event('s2', 'view_item', ['product_id' => $this->mug->id]);
        $this->event('s2', 'add_to_cart', ['product_id' => $this->mug->id]);
        $this->event('s3', 'page_view');
        $this->event('s3', 'view_item', ['product_id' => $this->mug->id]);
        $this->event('s3', 'add_to_cart', ['product_id' => $this->mug->id]);
        $this->event('s3', 'begin_checkout');
        $order = $this->paidOrder();
        $this->event('s3', 'purchase', ['order_id' => $order->id, 'value' => 50, 'utm_source' => 'google', 'utm_medium' => 'cpc', 'event_id' => 'purchase-1']);
        $this->event('s3', 'refund', ['order_id' => $order->id, 'value' => 10, 'event_id' => 'refund-1']);

        // Outside the period: must not be counted.
        $this->event('old', 'purchase', ['value' => 999, 'event_id' => 'purchase-old'], now()->subDays(60));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function event(string $session, string $name, array $attributes = [], ?Carbon $at = null): void
    {
        $event = AnalyticsEvent::create(['session_id' => $session, 'event_name' => $name, ...$attributes]);
        $event->forceFill(['created_at' => $at ?? now()->subDay()])->save();
    }

    private function paidOrder(): Order
    {
        $order = Order::create([
            'order_number' => 'SHB-10001', 'email' => 'jane@example.com', 'phone' => '5125550100',
            'shipping_name' => 'Jane Doe', 'shipping_address_line1' => '123 Main St', 'shipping_city' => 'Austin',
            'shipping_state' => 'TX', 'shipping_zip' => '78701', 'shipping_country' => 'US', 'shipping_method' => 'standard',
            'subtotal' => 50, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 50, 'currency' => 'USD', 'status' => 'paid',
        ]);
        $order->items()->create([
            'product_variant_id' => $this->mug->variants()->first()->id, 'product_title' => 'Blue Mug', 'variant_option_label' => 'Blue',
            'sku' => 'MUG-1', 'source_vendor' => 'cj', 'unit_price' => 25, 'unit_cost' => 8, 'quantity' => 2, 'line_total' => 50,
        ]);

        return $order;
    }

    private function report(): StoreEcommerceReport
    {
        return app(StoreEcommerceReport::class);
    }

    public function test_summary_counts_revenue_refunds_and_conversion_for_the_period_only(): void
    {
        $summary = $this->report()->summary(now()->subDays(29)->startOfDay(), now()->endOfDay());

        $this->assertSame(1, $summary['orders']);
        $this->assertSame(50.0, $summary['grossRevenue']);
        $this->assertSame(10.0, $summary['refunds']);
        $this->assertSame(40.0, $summary['netRevenue']);
        $this->assertSame(50.0, $summary['averageOrderValue']);
        $this->assertSame(3, $summary['sessions']);
        $this->assertSame(33.33, $summary['conversionRate']);
    }

    public function test_the_funnel_counts_sessions_per_step_with_drop_off(): void
    {
        $funnel = collect($this->report()->funnel(now()->subDays(29)->startOfDay(), now()->endOfDay()));

        $this->assertSame([3, 2, 2, 1, 1], $funnel->pluck('sessions')->all());
        $this->assertSame(33.3, $funnel[4]['percentOfStart']);
        $this->assertSame(50.0, $funnel[3]['dropOff']);
        $this->assertNull($funnel[0]['dropOff']);
    }

    public function test_top_products_join_views_carts_and_sales(): void
    {
        $product = $this->report()->topProducts(now()->subDays(29)->startOfDay(), now()->endOfDay())->first();

        $this->assertSame('Blue Mug', $product['title']);
        $this->assertSame(2, $product['views']);
        $this->assertSame(2, $product['addToCarts']);
        $this->assertSame(2, $product['units']);
        $this->assertSame(50.0, $product['revenue']);
        $this->assertSame(100.0, $product['cartRate']);
    }

    public function test_revenue_by_channel_uses_the_last_touch_source(): void
    {
        $channels = $this->report()->revenueByChannel(now()->subDays(29)->startOfDay(), now()->endOfDay());

        $this->assertSame([['channel' => 'google / cpc', 'orders' => 1, 'revenue' => 50.0, 'share' => 100.0]], $channels->all());
    }

    public function test_daily_sales_cover_every_day_of_the_period(): void
    {
        $days = $this->report()->dailySales(now()->subDays(2)->startOfDay(), now()->endOfDay());

        $this->assertSame([0, 1, 0], $days->pluck('orders')->all());
        $this->assertSame([0.0, 50.0, 0.0], $days->pluck('revenue')->all());
        $this->assertSame(3, $days[1]['sessions']);
    }

    public function test_the_dashboard_shows_sales_even_without_ga4_connected(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $response = $this->actingAs($admin)->get(route('admin.analytics-ga4'));

        $response->assertOk()
            ->assertSee("GA4 reporting isn't connected yet", false)
            ->assertSee('Sales &amp; Conversion', false)
            ->assertSee('$40.00')
            ->assertSee('Purchase Funnel')
            ->assertSee('google / cpc')
            ->assertSee('Blue Mug')
            ->assertSee('New — none in prior period');
    }
}
