<?php

namespace Tests\Feature\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TaxRate;
use App\Models\VendorProductCandidate;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Vendor\AliExpressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AliExpressServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.aliexpress.app_key' => '12345678', 'services.aliexpress.app_secret' => 'helloworld']);
        TaxRate::create(['state_code' => 'NJ', 'state_name' => 'New Jersey', 'rate' => 0.0663]);
    }

    private function connect(?int $expiresInMs = 86_400_000): void
    {
        $nowMs = (int) (microtime(true) * 1000);

        AppSetting::set('aliexpress.token', json_encode([
            'access_token' => 'live-token',
            'refresh_token' => 'refresh-1',
            'expire_time' => $nowMs + $expiresInMs,
            'refresh_token_valid_time' => $nowMs + 30 * 86_400_000,
            'user_nick' => 'shobley-ds',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function productResponse(int $redStock = 50): array
    {
        return ['aliexpress_ds_product_get_response' => [
            'result' => [
                'ae_item_base_info_dto' => ['subject' => 'Desk Lamp'],
                'ae_item_sku_info_dtos' => ['ae_item_sku_info_d_t_o' => [
                    [
                        'sku_id' => '111', 'sku_attr' => '14:29#Red;5:100', 'offer_sale_price' => '7.25',
                        'sku_available_stock' => $redStock,
                        'ae_sku_property_dtos' => ['ae_sku_property_d_t_o' => [
                            ['sku_property_name' => 'Color', 'sku_property_value' => 'red', 'property_value_definition_name' => 'Red'],
                            ['sku_property_name' => 'Size', 'sku_property_value' => 'Large'],
                        ]],
                    ],
                    [
                        'sku_id' => '222', 'sku_attr' => '14:173#Blue;5:100', 'offer_sale_price' => '7.50',
                        'sku_available_stock' => 0,
                        'ae_sku_property_dtos' => ['ae_sku_property_d_t_o' => [
                            ['sku_property_name' => 'Color', 'sku_property_value' => 'blue', 'property_value_definition_name' => 'Blue'],
                            ['sku_property_name' => 'Size', 'sku_property_value' => 'Large'],
                        ]],
                    ],
                ]],
            ],
            'rsp_code' => 200,
        ]];
    }

    /**
     * @param  array<string, array<string, mixed>>  $responses  keyed by API method
     */
    private function fakeApi(array $responses): void
    {
        Http::fake(function (Request $request) use ($responses) {
            $method = $request['method'] ?? null;

            return Http::response($responses[$method] ?? ['error_response' => ['code' => 'NotFaked', 'msg' => (string) $method]]);
        });
    }

    private function aliExpressProduct(?string $vendorSku = '111'): Product
    {
        $candidate = VendorProductCandidate::create([
            'vendor' => 'aliexpress', 'vendor_external_id' => '1005001234', 'raw_payload' => [], 'title' => 'Desk Lamp', 'base_cost' => 7, 'status' => 'listed',
        ]);

        $product = Product::create([
            'vendor_product_candidate_id' => $candidate->id,
            'source_vendor' => 'aliexpress',
            'source_url' => 'https://www.aliexpress.com/item/1005001234.html',
            'title' => 'Desk Lamp',
            'slug' => 'desk-lamp',
            'price' => 20,
        ]);

        ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'ALI-1', 'vendor_sku' => $vendorSku, 'option_label' => 'Red / Large',
            'color' => 'Red', 'size' => 'Large', 'cost_price' => 7, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        return $product->load('variants');
    }

    private function paidOrderFor(Product $product): Order
    {
        $variant = $product->variants->first();

        $order = Order::create([
            'order_number' => 'SHB-77777', 'email' => 'customer@example.com', 'phone' => '+1 (555) 010-2030',
            'shipping_name' => 'Jane Doe', 'shipping_address_line1' => '1 Main St', 'shipping_city' => 'Vineland',
            'shipping_state' => 'NJ', 'shipping_zip' => '08360', 'shipping_country' => 'US', 'shipping_method' => 'standard',
            'subtotal' => 20, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 20, 'currency' => 'USD',
            'status' => 'paid', 'release_at' => now()->subMinute(),
        ]);

        OrderItem::create([
            'order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_title' => $product->title,
            'variant_option_label' => $variant->option_label, 'sku' => $variant->sku, 'source_vendor' => 'aliexpress',
            'unit_price' => 20, 'unit_cost' => 7, 'quantity' => 2, 'line_total' => 40,
        ]);

        return $order;
    }

    public function test_requests_are_signed_with_hmac_sha256_as_in_aliexpresss_documented_example(): void
    {
        Http::fake(['*/rest/auth/token/create' => Http::response(['code' => '0', 'access_token' => 'new-token'])]);
        $this->travelTo(Carbon::createFromTimestampMs(1517820392000));

        app(AliExpressService::class)->connectWithCode('3_500102_JxZ05Ux3cnnSSUm6dCxYg6Q26');

        Http::assertSent(fn (Request $request) => $request['sign'] === '35607762342831B6A417A0DED84B79C05FEFBF116969C48AD6DC00279A9F4D81');
    }

    public function test_a_paid_order_is_placed_unpaid_on_aliexpress_with_the_resolved_sku_and_full_state_name(): void
    {
        $this->connect();
        $this->fakeApi([
            'aliexpress.ds.product.get' => $this->productResponse(),
            'aliexpress.ds.order.create' => ['aliexpress_ds_order_create_response' => [
                'result' => ['is_success' => true, 'order_list' => ['number' => [8198352049851315]]],
            ]],
        ]);

        $order = $this->paidOrderFor($this->aliExpressProduct());

        app(FulfillmentEngine::class)->submitReadyOrders();

        $this->assertDatabaseHas('vendor_orders', [
            'order_id' => $order->id,
            'vendor' => 'aliexpress',
            'status' => 'submitted',
            'vendor_external_order_id' => '8198352049851315',
        ]);

        Http::assertSent(function (Request $request) {
            if (($request['method'] ?? null) !== 'aliexpress.ds.order.create') {
                return false;
            }

            $extend = json_decode($request['ds_extend_request'], true);
            $place = json_decode($request['param_place_order_request4_open_api_d_t_o'], true);

            return $extend['payment']['try_to_pay'] === 'false'
                && $place['out_order_id'] === 'SHB-77777-aliexpress'
                && $place['product_items'] === [['product_id' => 1005001234, 'product_count' => 2, 'sku_attr' => '14:29#Red;5:100']]
                && $place['logistics_address']['province'] === 'New Jersey'
                && $place['logistics_address']['mobile_no'] === '5550102030'
                && $place['logistics_address']['country'] === 'US';
        });
    }

    public function test_an_order_whose_name_aliexpress_would_reject_fails_with_a_clear_reason_before_ordering(): void
    {
        $this->connect();
        $this->fakeApi(['aliexpress.ds.product.get' => $this->productResponse()]);

        $order = $this->paidOrderFor($this->aliExpressProduct());
        $order->update(['shipping_name' => 'Nimal T']);

        app(FulfillmentEngine::class)->submitReadyOrders();

        $vendorOrder = $order->vendorOrders()->first();
        $this->assertSame('failed', $vendorOrder->status);
        $this->assertStringContainsString('Edit the customer\'s name', $vendorOrder->attempts()->first()->error_message);
        Http::assertNotSent(fn (Request $request) => ($request['method'] ?? null) === 'aliexpress.ds.order.create');
    }

    public function test_a_configured_shipping_method_the_item_does_not_offer_is_not_sent_to_aliexpress(): void
    {
        $this->connect();
        AppSetting::set('aliexpress.logistics_service_name', 'CAINIAO_FULFILLMENT_STD');
        $this->fakeApi([
            'aliexpress.ds.product.get' => $this->productResponse(),
            'aliexpress.ds.freight.query' => ['aliexpress_ds_freight_query_response' => ['result' => [
                'success' => true,
                'delivery_options' => ['delivery_option_d_t_o' => [
                    ['code' => 'CAINIAO_STANDARD', 'shipping_fee_cent' => '299', 'max_delivery_days' => 15],
                ]],
            ]]],
            'aliexpress.ds.order.create' => ['aliexpress_ds_order_create_response' => [
                'result' => ['is_success' => true, 'order_list' => ['number' => [8198352049851315]]],
            ]],
        ]);

        app(AliExpressService::class)->createOrder('SHB-1-aliexpress', [
            ['vendor_sku' => '111', 'quantity' => 1, 'product_id' => '1005001234', 'label' => 'Desk Lamp'],
        ], ['name' => 'Jane Doe', 'address1' => '1 Main St', 'address2' => null, 'city' => 'Vineland', 'state_code' => 'NJ', 'zip' => '08360', 'country_code' => 'US']);

        Http::assertSent(function (Request $request) {
            if (($request['method'] ?? null) !== 'aliexpress.ds.order.create') {
                return false;
            }

            $place = json_decode($request['param_place_order_request4_open_api_d_t_o'], true);

            return ! array_key_exists('logistics_service_name', $place['product_items'][0]);
        });
    }

    public function test_an_unlinked_variant_fails_with_a_clear_reason_instead_of_ordering_a_guess(): void
    {
        $this->connect();
        $this->fakeApi(['aliexpress.ds.product.get' => $this->productResponse()]);

        $order = $this->paidOrderFor($this->aliExpressProduct(vendorSku: null));

        app(FulfillmentEngine::class)->submitReadyOrders();

        $vendorOrder = $order->vendorOrders()->first();
        $this->assertSame('failed', $vendorOrder->status);
        $this->assertStringContainsString('Sync from AliExpress API', $vendorOrder->attempts()->first()->error_message);
        Http::assertNotSent(fn (Request $request) => ($request['method'] ?? null) === 'aliexpress.ds.order.create');
    }

    public function test_a_sku_sold_out_on_aliexpress_is_not_ordered(): void
    {
        $this->connect();
        $this->fakeApi(['aliexpress.ds.product.get' => $this->productResponse(redStock: 1)]);

        $this->expectException(VendorApiException::class);
        $this->expectExceptionMessage('only 1 left');

        app(AliExpressService::class)->createOrder('SHB-1-aliexpress', [
            ['vendor_sku' => '111', 'quantity' => 2, 'product_id' => '1005001234', 'label' => 'Desk Lamp'],
        ], ['name' => 'Jane Doe', 'address1' => '1 Main St', 'address2' => null, 'city' => 'Vineland', 'state_code' => 'NJ', 'zip' => '08360', 'country_code' => 'US']);
    }

    public function test_an_access_token_about_to_expire_is_refreshed_before_the_call(): void
    {
        $this->connect(expiresInMs: 60_000);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/rest/auth/token/refresh')) {
                return Http::response(['code' => '0', 'access_token' => 'refreshed-token', 'refresh_token' => 'refresh-2',
                    'expire_time' => (int) (microtime(true) * 1000) + 86_400_000]);
            }

            return Http::response($this->productResponse());
        });

        app(AliExpressService::class)->getProduct('1005001234');

        Http::assertSent(fn (Request $request) => ($request['method'] ?? null) === 'aliexpress.ds.product.get'
            && $request['access_token'] === 'refreshed-token');
        $this->assertSame('refreshed-token', json_decode(AppSetting::get('aliexpress.token'), true)['access_token']);
    }

    public function test_syncing_a_product_links_variants_to_their_sku_and_updates_cost_price_and_stock(): void
    {
        $this->connect();
        AppSetting::set('pricing.profit_margin_percent', '100');
        $this->fakeApi(['aliexpress.ds.product.get' => $this->productResponse()]);

        $product = $this->aliExpressProduct(vendorSku: null);
        ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'ALI-2', 'option_label' => 'Blue / Large', 'color' => 'Blue', 'size' => 'Large',
            'cost_price' => 7, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $summary = app(AliExpressService::class)->syncProductVariants($product->fresh(['variants', 'vendorProductCandidate']));

        $this->assertSame(2, $summary['matched']);
        // Selling price = new cost + the 100% margin from Pricing Settings.
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-1', 'vendor_sku' => '111', 'cost_price' => 7.25, 'stock_status' => 'in_stock', 'price' => 14.50]);
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-2', 'vendor_sku' => '222', 'cost_price' => 7.50, 'stock_status' => 'out_of_stock', 'price' => 15.00]);
        // The product's base retail price follows its cheapest synced variant.
        $this->assertSame('14.50', (string) $product->fresh()->price);
        $this->assertSame(['Red / Large: $20.00 → $14.50', 'Blue / Large: $20.00 → $15.00'], $summary['price_changes']);
    }

    public function test_syncing_fills_a_blank_size_from_the_option_beside_color(): void
    {
        $this->connect();
        $response = $this->productResponse();
        $skus = &$response['aliexpress_ds_product_get_response']['result']['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o'];
        foreach (['10pcs', '30pcs'] as $index => $capacity) {
            $skus[$index]['ae_sku_property_dtos']['ae_sku_property_d_t_o'][1] = ['sku_property_name' => 'Capacity', 'sku_property_value' => $capacity];
        }
        unset($skus);
        $this->fakeApi(['aliexpress.ds.product.get' => $response]);
        $product = $this->aliExpressProduct(null);
        $variant = $product->variants->first();
        $variant->update(['option_label' => 'Red / 10pcs', 'size' => null]);

        app(AliExpressService::class)->syncProductVariants($product);
        $this->assertSame('10pcs', $variant->refresh()->size);

        $variant->update(['size' => 'Pack of 10']);
        app(AliExpressService::class)->syncProductVariants($product);
        $this->assertSame('Pack of 10', $variant->refresh()->size);
    }

    /**
     * A striped photo whose pattern depends on $seed, as a JPEG of the
     * given width.
     */
    private function photo(int $seed, int $width = 400): string
    {
        $image = imagecreatetruecolor(400, 400);
        mt_srand($seed);

        for ($block = 0; $block < 64; $block++) {
            $color = (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledrectangle($image, ($block % 8) * 50, intdiv($block, 8) * 50, ($block % 8) * 50 + 49, intdiv($block, 8) * 50 + 49, $color);
        }

        ob_start();
        imagejpeg(imagescale($image, $width), null, 75);

        return (string) ob_get_clean();
    }

    /**
     * Two "paper cups" designs at different prices, told apart only by
     * their photos, and the variants selling them.
     *
     * @param  array<string, string>  $photos  photo contents by host/name
     */
    private function sameNamedDesigns(array $photos, ?string $linkedSku): Product
    {
        $this->connect();
        $response = $this->productResponse();
        $response['aliexpress_ds_product_get_response']['result']['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o'] = array_map(fn (array $sku) => [
            'sku_id' => $sku[0], 'sku_attr' => "14:{$sku[1]}#paper cups", 'offer_sale_price' => $sku[2], 'sku_available_stock' => 9,
            'ae_sku_property_dtos' => ['ae_sku_property_d_t_o' => [
                ['sku_property_name' => 'Color', 'sku_property_value' => $sku[1], 'property_value_definition_name' => 'paper cups', 'sku_image' => "https://ae01.test/{$sku[1]}.jpg"],
                ['sku_property_name' => 'Capacity', 'sku_property_value' => $sku[3]],
            ]],
        ], [['301', 'red', '2.00', '10pcs'], ['302', 'black', '3.00', '10pcs'], ['303', 'red', '4.00', '30pcs'], ['304', 'black', '5.00', '30pcs']]);

        Http::fake(function (Request $request) use ($response, $photos) {
            foreach ($photos as $name => $contents) {
                if (str_ends_with($request->url(), $name)) {
                    return Http::response($contents);
                }
            }

            return ($request['method'] ?? null) === 'aliexpress.ds.product.get'
                ? Http::response($response)
                : Http::response(['error_response' => ['code' => 'NotFaked', 'msg' => 'x']], str_contains($request->url(), '.jpg') ? 404 : 200);
        });

        $product = $this->aliExpressProduct($linkedSku);
        $product->variants->first()->update(['option_label' => 'paper cups / 10pcs', 'color' => 'paper cups', 'size' => null, 'image' => 'https://shop.test/ours.jpg']);

        return $product;
    }

    public function test_designs_sharing_a_name_are_linked_by_photo(): void
    {
        $product = $this->sameNamedDesigns(['red.jpg' => $this->photo(1), 'black.jpg' => $this->photo(2), 'ours.jpg' => $this->photo(2, 300)], null);

        $summary = app(AliExpressService::class)->syncProductVariants($product);

        // Not the cheaper design of the same name.
        $this->assertSame('302', $product->variants()->first()->vendor_sku);
        $this->assertSame([], $summary['uncertain']);
    }

    public function test_a_link_to_the_wrong_design_of_the_same_name_is_corrected(): void
    {
        $product = $this->sameNamedDesigns(['red.jpg' => $this->photo(1), 'black.jpg' => $this->photo(2), 'ours.jpg' => $this->photo(2, 300)], '301');

        $product->variants()->toBase()->update(['design_uncertain_since' => now()]);

        app(AliExpressService::class)->syncProductVariants($product);

        $this->assertSame('302', $product->variants()->first()->vendor_sku);
        $this->assertNull($product->variants()->first()->design_uncertain_since);
        $this->assertDatabaseHas('product_variant_source_skus', ['vendor_sku' => '302']);
        $this->assertDatabaseMissing('product_variant_source_skus', ['vendor_sku' => '301']);
    }

    /**
     * @param  array<string, int>  $seeds
     */
    #[DataProvider('inconclusivePhotos')]
    public function test_a_design_is_never_guessed_when_the_photos_do_not_settle_it(array $seeds): void
    {
        $product = $this->sameNamedDesigns(array_map(fn (int $seed) => $this->photo($seed), $seeds), null);

        $summary = app(AliExpressService::class)->syncProductVariants($product);

        $this->assertNull($product->variants()->first()->vendor_sku);
        $this->assertCount(1, $summary['uncertain']);
        $this->assertNotNull($product->variants()->first()->design_uncertain_since);

        // An existing link is kept, and reported, rather than dropped.
        $product->variants()->first()->sourceSkus()->create(['product_source_id' => $product->sources()->first()->id, 'vendor_sku' => '301', 'stock_quantity' => 1]);
        $summary = app(AliExpressService::class)->syncProductVariants($product);

        $this->assertSame('301', $product->variants()->first()->vendor_sku);
        $this->assertCount(1, $summary['uncertain']);
    }

    public function test_a_design_warning_stays_while_a_listing_could_not_be_checked(): void
    {
        $product = $this->sameNamedDesigns(['red.jpg' => $this->photo(1), 'black.jpg' => $this->photo(2), 'ours.jpg' => $this->photo(2, 300)], null);
        app(AliExpressService::class)->sourcesFor($product);
        $product->sources()->create(['url' => 'https://www.aliexpress.com/item/1005009999.html', 'external_id' => '1005009999', 'priority' => 2]);
        $product->variants()->toBase()->update(['design_uncertain_since' => now()]);

        // The primary covers every variant, so the backup isn't asked.
        app(AliExpressService::class)->syncProductVariants($product);

        $this->assertNotNull($product->variants()->first()->design_uncertain_since);
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public static function inconclusivePhotos(): array
    {
        return [
            'both designs look like ours' => [['red.jpg' => 1, 'black.jpg' => 1, 'ours.jpg' => 1]],
            'neither design looks like ours' => [['red.jpg' => 1, 'black.jpg' => 2, 'ours.jpg' => 3]],
            'a photo cannot be downloaded' => [['red.jpg' => 1, 'ours.jpg' => 1]],
        ];
    }

    public function test_syncing_saves_quantities_and_reports_a_delisted_product_as_missing(): void
    {
        $this->connect();
        $product = $this->aliExpressProduct();
        $this->fakeApi(['aliexpress.ds.product.get' => $this->productResponse(redStock: 37)]);
        app(AliExpressService::class)->syncProductVariants($product->fresh(['variants', 'vendorProductCandidate']));
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-1', 'stock_quantity' => 37]);

        $offline = $this->productResponse();
        $offline['aliexpress_ds_product_get_response']['result']['ae_item_base_info_dto']['product_status_type'] = 'offline';
        Http::swap(new Factory);
        $this->fakeApi(['aliexpress.ds.product.get' => $offline]);

        try {
            app(AliExpressService::class)->syncProductVariants($product->fresh(['variants', 'vendorProductCandidate']));
            $this->fail('A delisted product should not sync.');
        } catch (VendorApiException $e) {
            $this->assertTrue($e->productMissing);
        }
    }

    public function test_size_only_variants_match_skus_that_also_carry_a_shared_color_and_ships_from_option(): void
    {
        $this->connect();

        $sku = fn (string $id, string $size, string $shipsFrom, string $price, int $stock) => [
            'sku_id' => $id, 'sku_attr' => "attr-{$id}", 'offer_sale_price' => $price, 'sku_available_stock' => $stock,
            'ae_sku_property_dtos' => ['ae_sku_property_d_t_o' => [
                ['sku_property_name' => 'Color', 'sku_property_value' => 'black'],
                ['sku_property_name' => 'Size', 'sku_property_value' => $size, 'property_value_definition_name' => "{$size} 50-80L"],
                ['sku_property_name' => 'Ships From', 'sku_property_value' => $shipsFrom],
            ]],
        ];

        $this->fakeApi(['aliexpress.ds.product.get' => ['aliexpress_ds_product_get_response' => ['result' => [
            'ae_item_sku_info_dtos' => ['ae_item_sku_info_d_t_o' => [
                $sku('1', 'S', 'China', '20.00', 10),
                $sku('2', 'S', 'United States', '25.00', 10),
                $sku('3', 'M', 'China', '22.00', 0),
                $sku('4', 'M', 'United States', '27.00', 5),
            ]],
        ]]]]);

        $product = $this->aliExpressProduct(vendorSku: null);
        $product->variants()->delete();

        foreach (['Small', 'Medium', 'Large'] as $size) {
            ProductVariant::create([
                'product_id' => $product->id, 'sku' => "ALI-{$size}", 'option_label' => $size, 'size' => $size,
                'cost_price' => 20, 'price' => 40, 'stock_status' => 'in_stock', 'is_active' => true,
            ]);
        }

        $summary = app(AliExpressService::class)->syncProductVariants($product->fresh(['variants', 'vendorProductCandidate']));

        $this->assertSame(2, $summary['matched']);
        $this->assertSame(['Large'], $summary['unmatched']);
        $this->assertSame(['S 50-80L', 'M 50-80L'], $summary['available']);
        // Same size from two warehouses: the cheapest one in stock wins.
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-Small', 'vendor_sku' => '1']);
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-Medium', 'vendor_sku' => '4']);
    }

    public function test_syncing_reports_each_variants_us_shipping_quote_or_why_there_is_none(): void
    {
        $this->connect();
        Http::fake(function (Request $request) {
            return match ($request['method'] ?? null) {
                'aliexpress.ds.product.get' => Http::response($this->productResponse()),
                'aliexpress.ds.freight.query' => json_decode($request['queryDeliveryReq'], true)['selectedSkuId'] === '111'
                    ? Http::response(['aliexpress_ds_freight_query_response' => ['result' => [
                        'success' => true, 'code' => 200,
                        'delivery_options' => ['delivery_option_d_t_o' => [
                            ['code' => 'CAINIAO_STANDARD', 'shipping_fee_cent' => '4.20', 'free_shipping' => false, 'max_delivery_days' => 20],
                        ]],
                    ]]])
                    : Http::response(['aliexpress_ds_freight_query_response' => ['result' => [
                        'success' => false, 'code' => 505, 'msg' => 'DELIVERY_NOT_AVAILABLE_TO_YOUR_ADDRESS',
                    ]]]),
                default => Http::response(['error_response' => ['code' => 'NotFaked']]),
            };
        });

        $product = $this->aliExpressProduct(vendorSku: null);
        ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'ALI-2', 'option_label' => 'Blue / Large', 'color' => 'Blue', 'size' => 'Large',
            'cost_price' => 7, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $summary = app(AliExpressService::class)->syncProductVariants($product->fresh(['variants', 'vendorProductCandidate']));

        $this->assertSame([
            'Red / Large: standard $4.20 via CAINIAO_STANDARD (up to 20 days), no faster option',
            'Blue / Large: no quote — AliExpress: DELIVERY_NOT_AVAILABLE_TO_YOUR_ADDRESS (code 505)',
        ], $summary['shipping']);
    }

    public function test_tracking_is_read_from_the_aliexpress_order(): void
    {
        $this->connect();
        $this->fakeApi(['aliexpress.trade.ds.order.get' => ['aliexpress_trade_ds_order_get_response' => ['result' => [
            'order_status' => 'WAIT_BUYER_ACCEPT_GOODS',
            'child_order_list' => ['aeop_child_order_info' => [['product_id' => 1005001, 'product_count' => 1]]],
            'logistics_info_list' => ['aeop_order_logistics_info' => [['logistics_no' => 'LP00123', 'logistics_service' => 'Cainiao']]],
        ]]]]);

        $tracking = app(AliExpressService::class)->getTracking('SHB-1-aliexpress', '8198352049851315');

        $this->assertSame([
            'vendor_status' => 'WAIT_BUYER_ACCEPT_GOODS',
            'packages' => [[
                'external_order_id' => '8198352049851315',
                'tracking_number' => 'LP00123',
                'carrier' => 'Cainiao',
                'tracking_url' => null,
                'product_ids' => ['1005001'],
            ]],
        ], $tracking);
    }

    public function test_a_split_order_is_not_finished_while_one_part_cannot_be_read(): void
    {
        $this->connect();
        Http::fake(fn ($request) => str_contains((string) $request['single_order_query'], '111')
            ? Http::response(['aliexpress_trade_ds_order_get_response' => ['result' => ['order_status' => 'FINISH']]])
            : Http::response(['error_response' => ['code' => 'ServiceUnavailable', 'msg' => 'try later']]));

        $tracking = app(AliExpressService::class)->getTracking('SHB-1-aliexpress', '111,222');

        $this->assertNull($tracking['vendor_status']);
    }
}
