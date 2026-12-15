<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Vendor\AliExpressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * AliExpress items pay AliExpress's live freight quote at checkout, and
 * the order is later placed with the same delivery option that was quoted.
 */
class CheckoutAliExpressShippingQuoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.aliexpress.app_key' => '12345678', 'services.aliexpress.app_secret' => 'helloworld']);
        AppSetting::set('aliexpress.token', json_encode([
            'access_token' => 'live-token',
            'refresh_token' => 'refresh-1',
            'expire_time' => now()->addDay()->getTimestampMs(),
            'refresh_token_valid_time' => now()->addDays(30)->getTimestampMs(),
        ]));
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $optionsBySku
     */
    private function fakeFreight(array $optionsBySku): void
    {
        Http::fake(function (Request $request) use ($optionsBySku) {
            if (($request['method'] ?? null) !== 'aliexpress.ds.freight.query') {
                return Http::response(['error_response' => ['code' => 'NotFaked']]);
            }

            $query = json_decode($request['queryDeliveryReq'], true);
            $options = $optionsBySku[$query['selectedSkuId']] ?? null;

            return Http::response(['aliexpress_ds_freight_query_response' => ['result' => $options === null
                ? ['success' => false, 'code' => 505, 'msg' => 'DELIVERY_NOT_AVAILABLE_TO_YOUR_ADDRESS']
                : ['success' => true, 'code' => 200, 'delivery_options' => ['delivery_option_d_t_o' => $options]],
            ]]);
        });
    }

    private function option(string $code, string $fee, int $maxDays, bool $free = false): array
    {
        return ['code' => $code, 'shipping_fee_cent' => $fee, 'free_shipping' => $free, 'max_delivery_days' => $maxDays, 'company' => $code];
    }

    private function addAliExpressItem(Cart $cart, string $productId, ?string $skuId, int $quantity = 1): void
    {
        $product = Product::create([
            'source_vendor' => 'aliexpress',
            'source_url' => "https://www.aliexpress.us/item/{$productId}.html",
            'title' => "Item {$productId}",
            'slug' => "item-{$productId}",
            'price' => 20,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => "ALI-{$productId}", 'vendor_sku' => $skuId, 'option_label' => 'Default',
            'cost_price' => 10, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => $quantity]);
    }

    private function submitCheckout(string $method = 'standard'): void
    {
        Mail::fake();

        $this->withCookie('cart_token', 'ae-ship-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'phone' => '(555) 010-2030',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'New York',
            'shipping_state' => 'NY',
            'shipping_zip' => '10001',
            'shipping_method' => $method,
        ])->assertRedirect();
    }

    public function test_an_aliexpress_cart_needs_a_phone_number(): void
    {
        $this->fakeFreight(['111' => [$this->option('CAINIAO_STANDARD', '6.40', 20)]]);
        $cart = Cart::create(['session_id' => 'ae-ship-session']);
        $this->addAliExpressItem($cart, '1005001', '111');

        foreach ([null, '12345'] as $phone) {
            $this->withCookie('cart_token', 'ae-ship-session')->post(route('checkout.store'), [
                'email' => 'customer@example.com',
                'phone' => $phone,
                'shipping_name' => 'Jane Doe',
                'shipping_address_line1' => '123 Main St',
                'shipping_city' => 'New York',
                'shipping_state' => 'NY',
                'shipping_zip' => '10001',
                'shipping_method' => 'standard',
            ])->assertSessionHasErrors('phone');
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_each_aliexpress_line_is_charged_its_cheapest_live_delivery_option(): void
    {
        $this->fakeFreight([
            '111' => [$this->option('CAINIAO_STANDARD', '6.40', 20), $this->option('AE_EXPRESS', '18.00', 8)],
            '222' => [$this->option('CAINIAO_FULFILLMENT_STD', '0.00', 15, free: true), $this->option('CAINIAO_STANDARD', '3.10', 20)],
        ]);
        $cart = Cart::create(['session_id' => 'ae-ship-session']);
        $this->addAliExpressItem($cart, '1005001', '111', quantity: 2);
        $this->addAliExpressItem($cart, '1005002', '222');

        $this->submitCheckout();

        $this->assertSame('6.40', (string) Order::firstOrFail()->shipping_total);
        Http::assertSent(function (Request $request) {
            $query = json_decode($request['queryDeliveryReq'] ?? '{}', true);

            return ($query['selectedSkuId'] ?? null) === '111'
                && $query['productId'] === '1005001'
                && $query['quantity'] === 2
                && $query['shipToCountry'] === 'US'
                && $query['currency'] === 'USD';
        });
    }

    public function test_the_quote_endpoint_reports_the_aliexpress_live_source(): void
    {
        $this->fakeFreight(['111' => [$this->option('CAINIAO_STANDARD', '6.40', 20)]]);
        $cart = Cart::create(['session_id' => 'ae-ship-session']);
        $this->addAliExpressItem($cart, '1005001', '111');

        $this->withCredentials()->withCookie('cart_token', 'ae-ship-session')
            ->postJson(route('checkout.shipping-quote'), ['shipping_zip' => '10001'])
            ->assertOk()
            // Only one delivery option: express can't be any faster, so it costs the same.
            ->assertJson(['standard' => 6.40, 'express' => 6.40, 'source' => 'aliexpress_live']);
    }

    public function test_express_is_quoted_at_each_lines_fastest_option_with_aliexpresss_delivery_days(): void
    {
        $this->fakeFreight([
            '111' => [
                $this->option('CAINIAO_STANDARD', '6.40', 20) + ['min_delivery_days' => 12],
                $this->option('AE_EXPRESS', '18.00', 8) + ['min_delivery_days' => 5],
            ],
            '222' => [
                $this->option('CAINIAO_FULFILLMENT_STD', '0.00', 15, free: true) + ['min_delivery_days' => 10],
                $this->option('DHL', '25.00', 6) + ['min_delivery_days' => 3],
            ],
        ]);
        $cart = Cart::create(['session_id' => 'ae-ship-session']);
        $this->addAliExpressItem($cart, '1005001', '111');
        $this->addAliExpressItem($cart, '1005002', '222');

        $this->withCredentials()->withCookie('cart_token', 'ae-ship-session')
            ->postJson(route('checkout.shipping-quote'), ['shipping_zip' => '10001'])
            ->assertOk()
            ->assertJson([
                'standard' => 6.40,
                'express' => 43.00,
                // The order has arrived once its slowest line has.
                'standard_days' => '12–20 days',
                'express_days' => '5–8 days',
            ]);

        $this->submitCheckout('express');

        $this->assertSame('43.00', (string) Order::firstOrFail()->shipping_total);
    }

    public function test_an_express_order_is_placed_with_the_fastest_delivery_option(): void
    {
        Http::fake(function (Request $request) {
            return match ($request['method'] ?? null) {
                'aliexpress.ds.freight.query' => Http::response(['aliexpress_ds_freight_query_response' => ['result' => [
                    'success' => true, 'code' => 200,
                    'delivery_options' => ['delivery_option_d_t_o' => [$this->option('CAINIAO_STANDARD', '6.40', 20), $this->option('AE_EXPRESS', '18.00', 8)]],
                ]]]),
                'aliexpress.ds.product.get' => Http::response(['aliexpress_ds_product_get_response' => ['result' => [
                    'ae_item_sku_info_dtos' => ['ae_item_sku_info_d_t_o' => [['sku_id' => '111', 'sku_attr' => '14:29', 'offer_sale_price' => '10', 'sku_available_stock' => 9]]],
                ]]]),
                'aliexpress.ds.order.create' => Http::response(['aliexpress_ds_order_create_response' => ['result' => [
                    'is_success' => true, 'order_list' => ['number' => [42]],
                ]]]),
                default => Http::response(['error_response' => ['code' => 'NotFaked']]),
            };
        });

        app(AliExpressService::class)->createOrder('SHB-2-aliexpress', [['product_id' => '1005001', 'vendor_sku' => '111', 'quantity' => 1]], [
            'name' => 'Jane Doe', 'address1' => '123 Main St', 'address2' => null, 'city' => 'New York',
            'state_code' => 'NY', 'zip' => '10001', 'country_code' => 'US', 'shipping_method' => 'express',
        ]);

        Http::assertSent(fn (Request $request) => ($request['method'] ?? null) === 'aliexpress.ds.order.create'
            && json_decode($request['param_place_order_request4_open_api_d_t_o'], true)['product_items'][0]['logistics_service_name'] === 'AE_EXPRESS');
    }

    public function test_an_unsynced_or_undeliverable_item_falls_back_to_the_flat_rate(): void
    {
        $this->fakeFreight(['111' => [$this->option('CAINIAO_STANDARD', '6.40', 20)]]);
        $cart = Cart::create(['session_id' => 'ae-ship-session']);
        $this->addAliExpressItem($cart, '1005001', '111');
        $this->addAliExpressItem($cart, '1005002', null);

        $this->submitCheckout();

        $this->assertSame('8.50', (string) Order::firstOrFail()->shipping_total);
    }

    public function test_the_order_is_placed_with_the_delivery_option_that_was_quoted(): void
    {
        Http::fake(function (Request $request) {
            return match ($request['method'] ?? null) {
                'aliexpress.ds.freight.query' => Http::response(['aliexpress_ds_freight_query_response' => ['result' => [
                    'success' => true, 'code' => 200,
                    'delivery_options' => ['delivery_option_d_t_o' => [$this->option('AE_EXPRESS', '18.00', 8), $this->option('CAINIAO_STANDARD', '6.40', 20)]],
                ]]]),
                'aliexpress.ds.product.get' => Http::response(['aliexpress_ds_product_get_response' => ['result' => [
                    'ae_item_sku_info_dtos' => ['ae_item_sku_info_d_t_o' => [['sku_id' => '111', 'sku_attr' => '14:29', 'offer_sale_price' => '10', 'sku_available_stock' => 9]]],
                ]]]),
                'aliexpress.ds.order.create' => Http::response(['aliexpress_ds_order_create_response' => ['result' => [
                    'is_success' => true, 'order_list' => ['number' => [42]],
                ]]]),
                default => Http::response(['error_response' => ['code' => 'NotFaked']]),
            };
        });

        $aliExpress = app(AliExpressService::class);
        $aliExpress->quoteFreight([['product_id' => '1005001', 'vendor_sku' => '111', 'quantity' => 1]]);
        $aliExpress->createOrder('SHB-1-aliexpress', [['product_id' => '1005001', 'vendor_sku' => '111', 'quantity' => 1]], [
            'name' => 'Jane Doe', 'address1' => '123 Main St', 'address2' => null, 'city' => 'New York',
            'state_code' => 'NY', 'zip' => '10001', 'country_code' => 'US',
        ]);

        Http::assertSent(function (Request $request) {
            if (($request['method'] ?? null) !== 'aliexpress.ds.order.create') {
                return false;
            }

            $place = json_decode($request['param_place_order_request4_open_api_d_t_o'], true);

            return $place['product_items'][0]['logistics_service_name'] === 'CAINIAO_STANDARD';
        });
        Http::assertSentCount(3);
    }
}
