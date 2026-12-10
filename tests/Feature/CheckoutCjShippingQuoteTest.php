<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Checkout used to charge a flat $8.50 for every order while CJ bills its
 * own freight on fulfillment (e.g. $15.33 for "CJPacket Ordinary"), so each
 * CJ order lost the difference. CJ items now pay CJ's live quote for the
 * configured logisticName, with the flat rate kept as a fallback.
 */
class CheckoutCjShippingQuoteTest extends TestCase
{
    use RefreshDatabase;

    private const CJ_SKU = 'CJBG1234567-Beige';

    private const CJ_VID = '439FC05B-1311-4349-87FA-1E1EF942C418';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cj.api_key' => 'test-key',
            'services.cj.logistic_name' => 'CJPacket Ordinary',
            'services.cj.from_country_code' => 'CN',
        ]);
    }

    private function fakeCj(bool $freightSucceeds = true): void
    {
        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/product/query*' => Http::response(['result' => true, 'data' => [
                'variants' => [['vid' => self::CJ_VID, 'variantSku' => self::CJ_SKU]],
            ]]),
            '*/logistic/freightCalculate' => $freightSucceeds
                ? Http::response(['result' => true, 'data' => [
                    ['logisticName' => 'USPS+', 'logisticPrice' => 9.10],
                    ['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => 15.33],
                ]])
                : Http::response(['result' => false, 'message' => 'Param error', 'data' => null]),
        ]);
    }

    private function cartWith(string $vendor, string $sessionId = 'cj-ship-session', ?Cart $cart = null): Cart
    {
        $product = Product::create([
            'source_vendor' => $vendor,
            'title' => "{$vendor} product",
            'slug' => "{$vendor}-product-".uniqid(),
            'price' => 7.84,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => strtoupper($vendor).'-'.uniqid(),
            'vendor_sku' => $vendor === 'cj' ? self::CJ_SKU : null,
            'option_label' => 'Default',
            'design_data' => $vendor === 'printful' ? ['front' => ['print_file_url' => 'https://example.com/art.png']] : null,
            'cost_price' => 7.13,
            'price' => 7.84,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $cart ??= Cart::create(['session_id' => $sessionId]);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        return $cart;
    }

    private function submitCheckout(string $method = 'standard'): void
    {
        Mail::fake();

        $this->withCookie('cart_token', 'cj-ship-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'New York',
            'shipping_state' => 'NY',
            'shipping_zip' => '10001',
            'shipping_method' => $method,
        ])->assertRedirect();
    }

    public function test_cj_items_are_charged_cjs_live_quote_for_the_configured_method(): void
    {
        $this->fakeCj();
        $this->cartWith('cj');

        $this->submitCheckout();

        $this->assertSame('15.33', (string) Order::firstOrFail()->shipping_total);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/logistic/freightCalculate')
            && $request->data()['products'] === [['vid' => self::CJ_VID, 'quantity' => 1]]
            && $request->data()['startCountryCode'] === 'CN'
            && $request->data()['endCountryCode'] === 'US'
            && $request->data()['zip'] === '10001');
    }

    public function test_express_adds_the_fixed_surcharge_over_the_live_quote(): void
    {
        $this->fakeCj();
        $this->cartWith('cj');

        $this->submitCheckout('express');

        $this->assertSame('26.82', (string) Order::firstOrFail()->shipping_total);
    }

    public function test_a_mixed_cart_adds_the_flat_standard_rate_for_non_cj_items(): void
    {
        $this->fakeCj();
        $cart = $this->cartWith('cj');
        $this->cartWith('printful', cart: $cart);

        $this->submitCheckout();

        $this->assertSame('23.83', (string) Order::firstOrFail()->shipping_total);
    }

    public function test_it_falls_back_to_the_flat_rate_when_cj_cannot_quote(): void
    {
        $this->fakeCj(freightSucceeds: false);
        $this->cartWith('cj');

        $this->submitCheckout();

        $this->assertSame('8.50', (string) Order::firstOrFail()->shipping_total);
    }

    public function test_the_quote_endpoint_returns_both_methods_prices(): void
    {
        $this->fakeCj();
        $this->cartWith('cj');

        $this->withCredentials()->withCookie('cart_token', 'cj-ship-session')
            ->postJson(route('checkout.shipping-quote'), ['shipping_zip' => '10001'])
            ->assertOk()
            ->assertJson(['standard' => 15.33, 'express' => 26.82, 'source' => 'cj_live']);
    }
}
