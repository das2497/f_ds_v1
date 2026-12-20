<?php

namespace Tests\Feature\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\ProductStockMonitor;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AliExpressBackupSourceTest extends TestCase
{
    use RefreshDatabase;

    private const PRIMARY = '1005000001';

    private const BACKUP = '1005000002';

    /**
     * Listing state per AliExpress item ID: null = delisted, otherwise
     * each size's stock and price.
     *
     * @var array<string, array<string, array{stock: int, price: string}>|null>
     */
    private array $listings = [];

    /** @var array<int, string> AliExpress item IDs that answer "All SKU Unsaleable" */
    private array $unsaleable = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.aliexpress.app_key' => '12345678', 'services.aliexpress.app_secret' => 'helloworld']);
        AppSetting::set('aliexpress.token', json_encode([
            'access_token' => 'live-token',
            'refresh_token' => 'refresh-1',
            'expire_time' => (int) (microtime(true) * 1000) + 86_400_000,
            'refresh_token_valid_time' => (int) (microtime(true) * 1000) + 30 * 86_400_000,
        ]));
        AppSetting::set('pricing.profit_margin_percent', '100');

        Http::fake(function (Request $request) {
            $method = $request['method'] ?? null;

            if ($method === 'aliexpress.ds.product.get') {
                return Http::response($this->productResponse((string) $request['product_id']));
            }

            if ($method === 'aliexpress.ds.order.create') {
                return Http::response(['aliexpress_ds_order_create_response' => [
                    'result' => ['is_success' => true, 'order_list' => ['number' => [777]]],
                ]]);
            }

            return Http::response(['error_response' => ['code' => 'NotFaked', 'msg' => (string) $method]]);
        });
    }

    /**
     * SKU IDs differ per listing (first digit of the item's last digit),
     * as they do on AliExpress: "11" is M on the primary, "21" on the backup.
     *
     * @return array<string, mixed>
     */
    private function productResponse(string $itemId): array
    {
        if (in_array($itemId, $this->unsaleable, true)) {
            return ['aliexpress_ds_product_get_response' => ['rsp_code' => 604, 'rsp_msg' => 'All SKU Unsaleable']];
        }

        $sizes = $this->listings[$itemId] ?? null;

        if ($sizes === null) {
            return ['aliexpress_ds_product_get_response' => ['rsp_code' => 404, 'rsp_msg' => 'The product does not exist']];
        }

        $prefix = substr($itemId, -1);
        $skus = [];

        foreach (array_keys($sizes) as $index => $size) {
            $skus[] = [
                'sku_id' => $prefix.($index + 1),
                'sku_attr' => "5:{$prefix}0{$index}",
                'offer_sale_price' => $sizes[$size]['price'],
                'sku_available_stock' => $sizes[$size]['stock'],
                'ae_sku_property_dtos' => ['ae_sku_property_d_t_o' => [
                    ['sku_property_name' => 'Color', 'sku_property_value' => 'black'],
                    ['sku_property_name' => 'Size', 'sku_property_value' => $size],
                ]],
            ];
        }

        return ['aliexpress_ds_product_get_response' => [
            'result' => [
                'ae_item_base_info_dto' => ['subject' => 'Baggy Jeans'],
                'ae_item_sku_info_dtos' => ['ae_item_sku_info_d_t_o' => $skus],
            ],
            'rsp_code' => 200,
        ]];
    }

    /**
     * A product imported before it could have backups: just a source link,
     * with its variants already linked to the primary's SKUs.
     */
    private function legacyProduct(): Product
    {
        $category = Category::create(['name' => 'Fashion', 'slug' => 'fashion']);

        $product = Product::create([
            'category_id' => $category->id,
            'source_vendor' => 'aliexpress',
            'source_url' => 'https://www.aliexpress.us/item/'.self::PRIMARY.'.html',
            'title' => 'Baggy Jeans',
            'slug' => 'baggy-jeans',
            'price' => 40,
            'images' => [],
            'is_active' => true,
        ]);

        foreach (['M' => '11', 'L' => '12'] as $size => $skuId) {
            ProductVariant::create([
                'product_id' => $product->id, 'sku' => "ALI-{$size}", 'vendor_sku' => $skuId, 'option_label' => "Black / {$size}",
                'color' => 'Black', 'size' => $size, 'cost_price' => 10, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true,
            ]);
        }

        return $product;
    }

    private function withBackup(Product $product): Product
    {
        app(AliExpressService::class)->sourcesFor($product);
        $product->sources()->create(['url' => 'https://www.aliexpress.com/item/'.self::BACKUP.'.html', 'external_id' => self::BACKUP, 'priority' => 2]);

        return $product;
    }

    private function sync(Product $product, bool $checkAllSources = false): array
    {
        return app(AliExpressService::class)->syncProductVariants($product->fresh(), $checkAllSources);
    }

    private function variant(string $size): ProductVariant
    {
        return ProductVariant::where('sku', "ALI-{$size}")->firstOrFail();
    }

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_a_legacy_products_link_becomes_its_primary_listing_with_variant_skus_carried_over(): void
    {
        $product = $this->legacyProduct();

        $sources = app(AliExpressService::class)->sourcesFor($product);

        $this->assertCount(1, $sources);
        $this->assertSame(self::PRIMARY, $sources->first()->external_id);
        $this->assertSame($sources->first()->id, $this->variant('M')->product_source_id);
        $this->assertDatabaseHas('product_variant_source_skus', ['product_variant_id' => $this->variant('L')->id, 'vendor_sku' => '12']);
    }

    public function test_a_variant_sold_out_on_the_primary_is_ordered_from_the_backup_at_its_price(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 0, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());
        $backup = ProductSource::where('external_id', self::BACKUP)->first();

        $summary = $this->sync($product);

        $this->assertSame(['Black / L → Backup 1'], $summary['switched']);
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-M', 'vendor_sku' => '11', 'stock_status' => 'in_stock', 'price' => 20.00]);
        // Cost from the backup, price = cost + the 100% margin.
        $this->assertDatabaseHas('product_variants', [
            'sku' => 'ALI-L', 'product_source_id' => $backup->id, 'vendor_sku' => '22',
            'stock_status' => 'in_stock', 'cost_price' => 12.50, 'price' => 25.00,
        ]);
        $this->assertSame(self::BACKUP, AliExpressService::productIdForVariant($this->variant('L')));
        $this->assertSame(self::PRIMARY, AliExpressService::productIdForVariant($this->variant('M')));
    }

    public function test_backups_are_not_asked_while_the_primary_has_every_active_variant_in_stock(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 5, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());

        $this->sync($product);

        Http::assertNotSent(fn (Request $request) => ($request['product_id'] ?? null) === self::BACKUP);
        $this->assertNull(ProductSource::where('external_id', self::BACKUP)->value('last_checked_at'));
    }

    public function test_a_variant_returns_to_the_primary_once_it_is_back_in_stock(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 0, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());
        $this->sync($product);

        $this->listings[self::PRIMARY]['L']['stock'] = 3;
        $summary = $this->sync($product);

        $this->assertSame(['Black / L → Primary'], $summary['switched']);
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-L', 'vendor_sku' => '12', 'cost_price' => 10.00, 'price' => 20.00]);
    }

    public function test_a_delisted_primary_keeps_the_product_on_sale_from_its_backup(): void
    {
        ProductStockMonitor::setEnabled(true);
        $this->listings = [
            self::PRIMARY => null,
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());

        $result = app(ProductStockMonitor::class)->check($product->fresh());

        $this->assertSame('in_stock', $result);
        $this->assertTrue($product->fresh()->is_active);
        $this->assertNotNull(ProductSource::where('external_id', self::PRIMARY)->value('unavailable_since'));
        $this->assertSame(self::BACKUP, AliExpressService::productIdForVariant($this->variant('M')));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Product Source Switched']);
    }

    public function test_the_product_is_only_reported_missing_when_every_listing_is_delisted(): void
    {
        $this->listings = [self::PRIMARY => null, self::BACKUP => null];
        $product = $this->withBackup($this->legacyProduct());

        try {
            $this->sync($product);
            $this->fail('A product with no listing left should not sync.');
        } catch (VendorApiException $e) {
            $this->assertTrue($e->productMissing);
        }
    }

    public function test_an_unsaleable_product_is_not_available_rather_than_an_aliexpress_outage(): void
    {
        ProductStockMonitor::setEnabled(true);
        $this->unsaleable = [self::PRIMARY, self::BACKUP];
        $product = $this->withBackup($this->legacyProduct());
        $monitor = app(ProductStockMonitor::class);
        $monitor->recordOutage('aliexpress', 'AliExpress rejected the request: All SKU Unsaleable (code 604)');

        $this->assertSame('missing', $monitor->check($product->fresh()));
        $this->assertNull($monitor->outage('aliexpress'));
        $this->assertTrue($product->fresh()->is_active);

        $this->travel(23)->hours();
        $monitor->check($product->fresh());

        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame('not_available', $product->fresh()->auto_deactivated_reason);
    }

    public function test_an_unsaleable_primary_keeps_the_product_on_sale_from_its_backup(): void
    {
        ProductStockMonitor::setEnabled(true);
        $this->unsaleable = [self::PRIMARY];
        $this->listings = [self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']]];
        $product = $this->withBackup($this->legacyProduct());

        $this->assertSame('in_stock', app(ProductStockMonitor::class)->check($product->fresh()));
        $this->assertTrue($product->fresh()->is_active);
        $this->assertSame(self::BACKUP, AliExpressService::productIdForVariant($this->variant('M')));
    }

    public function test_an_order_falls_back_to_the_backup_when_the_primary_sold_out_since_the_last_check(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 5, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());
        $this->sync($product, checkAllSources: true);
        $this->listings[self::PRIMARY]['M']['stock'] = 0;
        $variant = $this->variant('M');

        $result = app(AliExpressService::class)->createOrder('SHB-1-aliexpress', [[
            'vendor_sku' => $variant->vendor_sku,
            'product_id' => AliExpressService::productIdForVariant($variant),
            'options' => AliExpressService::orderOptionsFor($variant),
            'quantity' => 2,
            'label' => 'Baggy Jeans / Black / M',
        ]], ['name' => 'Jane Doe', 'address1' => '1 Main St', 'address2' => null, 'city' => 'Vineland', 'state_code' => 'NJ', 'zip' => '08360', 'country_code' => 'US']);

        $this->assertStringContainsString('backup listing', $result['sources']['Baggy Jeans / Black / M']);
        Http::assertSent(function (Request $request) {
            if (($request['method'] ?? null) !== 'aliexpress.ds.order.create') {
                return false;
            }

            $place = json_decode($request['param_place_order_request4_open_api_d_t_o'], true);
            $extend = json_decode($request['ds_extend_request'], true);

            return $place['product_items'][0]['product_id'] === (int) self::BACKUP
                && $place['product_items'][0]['sku_attr'] === '5:200'
                && $extend['payment']['try_to_pay'] === 'false';
        });
    }

    public function test_an_admin_can_add_a_backup_link(): void
    {
        $product = $this->legacyProduct();

        $this->actingAs($this->admin())
            ->post(route('admin.products.sources.store', $product), ['source_url' => 'https://www.aliexpress.com/item/'.self::BACKUP.'.html?spm=abc'])
            ->assertSessionHasNoErrors();

        $this->assertSame([self::PRIMARY, self::BACKUP], $product->sources()->pluck('external_id')->all());
    }

    public function test_a_non_aliexpress_or_duplicate_link_is_rejected(): void
    {
        $product = $this->legacyProduct();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.products.sources.store', $product), ['source_url' => 'https://example.com/jeans'])
            ->assertSessionHasErrors('source_url');
        $this->actingAs($admin)->post(route('admin.products.sources.store', $product), ['source_url' => 'https://www.aliexpress.com/item/'.self::PRIMARY.'.html'])
            ->assertSessionHasErrors('source_url');

        $this->assertSame(1, $product->sources()->count());
    }

    public function test_moving_a_backup_up_makes_it_the_primary_and_the_products_source_link(): void
    {
        $product = $this->withBackup($this->legacyProduct());
        $backup = ProductSource::where('external_id', self::BACKUP)->first();

        $this->actingAs($this->admin())->post(route('admin.product-sources.move-up', $backup))->assertSessionHasNoErrors();

        $this->assertSame([self::BACKUP, self::PRIMARY], $product->sources()->pluck('external_id')->all());
        $this->assertSame($backup->url, $product->fresh()->source_url);
        $this->assertSame(self::BACKUP, AliExpressService::productIdFor($product->fresh()));
    }

    public function test_removing_a_link_moves_its_variants_to_their_next_link(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 5, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());
        $this->sync($product, checkAllSources: true);
        $primary = ProductSource::where('external_id', self::PRIMARY)->first();
        $backup = ProductSource::where('external_id', self::BACKUP)->first();

        $this->actingAs($this->admin())->delete(route('admin.product-sources.destroy', $primary))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('product_sources', ['id' => $primary->id]);
        $this->assertDatabaseHas('product_variants', ['sku' => 'ALI-M', 'product_source_id' => $backup->id, 'vendor_sku' => '21']);
        $this->assertSame($backup->url, $product->fresh()->source_url);
    }

    public function test_the_only_link_cannot_be_removed(): void
    {
        $product = $this->legacyProduct();
        $primary = app(AliExpressService::class)->sourcesFor($product)->first();

        $this->actingAs($this->admin())->delete(route('admin.product-sources.destroy', $primary))->assertSessionHasErrors('source_url');

        $this->assertDatabaseHas('product_sources', ['id' => $primary->id]);
    }

    public function test_the_edit_page_lists_the_links_and_flags_variants_ordered_from_a_backup(): void
    {
        $this->listings = [
            self::PRIMARY => ['M' => ['stock' => 5, 'price' => '10.00'], 'L' => ['stock' => 0, 'price' => '10.00']],
            self::BACKUP => ['M' => ['stock' => 9, 'price' => '11.00'], 'L' => ['stock' => 7, 'price' => '12.50']],
        ];
        $product = $this->withBackup($this->legacyProduct());
        $this->sync($product);

        $this->actingAs($this->admin())->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('AliExpress Links')
            ->assertSee('Backup 1')
            ->assertSee('From Backup 1')
            ->assertSee(route('admin.products.sources.store', $product), false);
    }
}
