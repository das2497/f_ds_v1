<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VendorOrder;
use App\Models\VendorOrderItem;
use App\Services\Fulfillment\FulfillmentEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FulfillmentEngineDesignDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.printful.api_key' => 'test-printful-key']);
    }

    private function makeOrder(): Order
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
            'subtotal' => 25,
            'shipping_total' => 0,
            'tax_total' => 0,
            'total' => 25,
            'currency' => 'USD',
            'status' => 'paid',
            'release_at' => now()->subMinute(),
        ]);
    }

    public function test_a_customer_customized_order_items_own_design_data_is_sent_to_printful_over_the_variants(): void
    {
        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Fulfillment Design Test Tee',
            'slug' => 'fulfillment-design-test-tee',
            'price' => 25,
            'is_customizable' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'FULFILL-DESIGN-SKU',
            'vendor_sku' => '12345',
            'option_label' => 'M / Black',
            'cost_price' => 8,
            'price' => 25,
            'stock_status' => 'in_stock',
            'is_active' => true,
            // The variant's own saved design should never reach Printful
            // for a customer-customized line — only the order item's own
            // design should.
            'design_data' => ['front' => ['print_file_url' => '/storage/variant-design.png']],
        ]);

        $order = $this->makeOrder();
        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'product_title' => $product->title,
            'sku' => $variant->sku,
            'source_vendor' => 'printful',
            'unit_price' => 25,
            'unit_cost' => 8,
            'quantity' => 1,
            'line_total' => 25,
            'design_data' => ['front' => ['print_file_url' => '/storage/customer-design.png']],
        ]);

        $vendorOrder = VendorOrder::create([
            'order_id' => $order->id,
            'vendor' => 'printful',
            'internal_reference' => 'fulfillment-design-test-ref',
            'status' => 'pending',
        ]);
        VendorOrderItem::create([
            'vendor_order_id' => $vendorOrder->id,
            'order_item_id' => $orderItem->id,
            'quantity' => 1,
        ]);

        Http::fake([
            'api.printful.com/orders/@*' => Http::response('', 404),
            'api.printful.com/orders' => Http::response(['result' => ['id' => 999]], 200),
        ]);

        app(FulfillmentEngine::class)->submitVendorOrder($vendorOrder);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.printful.com/orders' || $request->method() !== 'POST') {
                return false;
            }

            $files = $request->data()['items'][0]['files'] ?? null;

            return $files === [['type' => 'default', 'url' => '/storage/customer-design.png']];
        });

        $this->assertSame('submitted', $vendorOrder->fresh()->status);
    }

    public function test_an_admin_curated_catalog_item_with_no_order_item_design_still_falls_back_to_the_variants_design(): void
    {
        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Fulfillment Fallback Test Tee',
            'slug' => 'fulfillment-fallback-test-tee',
            'price' => 25,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'FULFILL-FALLBACK-SKU',
            'vendor_sku' => '67890',
            'option_label' => 'M / Black',
            'cost_price' => 8,
            'price' => 25,
            'stock_status' => 'in_stock',
            'is_active' => true,
            'design_data' => ['front' => ['print_file_url' => '/storage/variant-design.png']],
        ]);

        $order = $this->makeOrder();
        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'product_title' => $product->title,
            'sku' => $variant->sku,
            'source_vendor' => 'printful',
            'unit_price' => 25,
            'unit_cost' => 8,
            'quantity' => 1,
            'line_total' => 25,
        ]);

        $vendorOrder = VendorOrder::create([
            'order_id' => $order->id,
            'vendor' => 'printful',
            'internal_reference' => 'fulfillment-fallback-test-ref',
            'status' => 'pending',
        ]);
        VendorOrderItem::create([
            'vendor_order_id' => $vendorOrder->id,
            'order_item_id' => $orderItem->id,
            'quantity' => 1,
        ]);

        Http::fake([
            'api.printful.com/orders/@*' => Http::response('', 404),
            'api.printful.com/orders' => Http::response(['result' => ['id' => 999]], 200),
        ]);

        app(FulfillmentEngine::class)->submitVendorOrder($vendorOrder);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.printful.com/orders' || $request->method() !== 'POST') {
                return false;
            }

            $files = $request->data()['items'][0]['files'] ?? null;

            return $files === [['type' => 'default', 'url' => '/storage/variant-design.png']];
        });
    }
}
