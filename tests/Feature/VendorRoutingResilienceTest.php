<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Fulfillment\VendorRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression coverage for a production incident: an order item sourced from
 * a vendor with no automated integration (e.g. 'aliexpress' or 'manual') has
 * no matching value in the vendor_orders.vendor enum (printful|cj). Routing
 * it used to throw a DB truncation error that aborted the whole scheduled
 * app:vendor-sync-job run — silently blocking every other ready order behind
 * it, every five minutes, indefinitely.
 */
class VendorRoutingResilienceTest extends TestCase
{
    use RefreshDatabase;

    private function orderWithItem(string $sourceVendor, ?string $suffix = null): Order
    {
        $suffix ??= $sourceVendor;

        $product = Product::create([
            'source_vendor' => $sourceVendor,
            'title' => "Routing Test Product {$suffix}",
            'slug' => "routing-test-product-{$suffix}",
            'price' => 25,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => "ROUTE-{$suffix}",
            'vendor_sku' => "VSKU-{$suffix}",
            'option_label' => 'Default',
            'design_data' => ['front' => ['print_file_url' => 'https://example.com/art.png']],
            'cost_price' => 8,
            'price' => 25,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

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
            'subtotal' => 25,
            'shipping_total' => 0,
            'tax_total' => 0,
            'total' => 25,
            'currency' => 'USD',
            'status' => 'paid',
            'release_at' => now()->subMinute(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'product_title' => $product->title,
            'sku' => $variant->sku,
            'source_vendor' => $sourceVendor,
            'unit_price' => 25,
            'unit_cost' => 8,
            'quantity' => 1,
            'line_total' => 25,
        ]);

        return $order;
    }

    public function test_an_item_from_a_vendor_with_no_automated_integration_is_not_routed_into_a_vendor_order(): void
    {
        $order = $this->orderWithItem('aliexpress');

        $vendorOrders = app(VendorRouter::class)->routeOrder($order);

        $this->assertTrue($vendorOrders->isEmpty());
        $this->assertDatabaseCount('vendor_orders', 0);
    }

    public function test_one_unroutable_order_never_blocks_the_rest_of_a_scheduled_run(): void
    {
        config(['services.printful.api_key' => 'test-printful-key']);
        Http::fake([
            'api.printful.com/orders/@*' => Http::response('', 404),
            'api.printful.com/orders' => Http::response(['result' => ['id' => 999]], 200),
        ]);

        // Sorts before the printful order by release_at, so it's processed
        // first in the same chunk — this is exactly the production scenario.
        $unroutable = $this->orderWithItem('aliexpress', 'first');
        $unroutable->update(['release_at' => now()->subMinutes(5)]);

        $routable = $this->orderWithItem('printful', 'second');
        $routable->update(['release_at' => now()->subMinute()]);

        $submitted = app(FulfillmentEngine::class)->submitReadyOrders();

        $this->assertSame(1, $submitted);
        $this->assertDatabaseHas('vendor_orders', [
            'order_id' => $routable->id,
            'vendor' => 'printful',
            'status' => 'submitted',
        ]);
        $this->assertDatabaseCount('vendor_orders', 1);
    }
}
