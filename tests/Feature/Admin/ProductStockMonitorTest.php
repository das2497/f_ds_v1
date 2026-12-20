<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendTelegramAlert;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use App\Services\Vendor\PrintfulService;
use App\Services\Vendor\ProductStockMonitor;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ProductStockMonitorTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{0: mixed, 1: int}> Printful product id => [body, status] */
    private array $printful = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Sleep::fake();
        config(['services.printful.api_key' => 'test-key']);
        ProductStockMonitor::setEnabled(true);

        Http::fake(function (Request $request) {
            [$body, $status] = $this->printful[basename(parse_url($request->url(), PHP_URL_PATH))] ?? [[], 500];

            return Http::response($body, $status);
        });
    }

    private function product(string $externalId, array $attributes = [], string $vendor = 'printful'): Product
    {
        $candidate = VendorProductCandidate::create([
            'vendor' => $vendor, 'vendor_external_id' => $externalId, 'raw_payload' => [], 'title' => "P{$externalId}", 'base_cost' => 5, 'status' => 'listed',
        ]);
        $product = Product::create($attributes + [
            'vendor_product_candidate_id' => $candidate->id, 'source_vendor' => $vendor, 'title' => "P{$externalId}",
            'slug' => "p{$externalId}", 'price' => 15, 'is_active' => true, 'is_customizable' => $vendor === 'printful',
        ]);

        foreach (['A', 'B'] as $sku) {
            $product->variants()->create([
                'sku' => "{$externalId}-{$sku}", 'vendor_sku' => $sku, 'option_label' => $sku, 'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
            ]);
        }

        return $product->fresh();
    }

    private function printfulStock(string $externalId, bool $a, bool $b): void
    {
        $this->printful[$externalId] = [['result' => ['product' => ['id' => $externalId], 'variants' => [
            ['id' => 1, 'sku' => 'A', 'in_stock' => $a],
            ['id' => 2, 'sku' => 'B', 'in_stock' => $b],
        ]]], 200];
    }

    private function check(Product $product): string
    {
        return app(ProductStockMonitor::class)->check($product->fresh());
    }

    public function test_a_product_goes_inactive_only_when_every_active_variant_is_sold_out(): void
    {
        $product = $this->product('1');

        $this->printfulStock('1', false, true);
        $this->assertSame('in_stock', $this->check($product));
        $this->assertTrue($product->fresh()->is_active);
        $this->assertDatabaseHas('product_variants', ['sku' => '1-A', 'stock_status' => 'out_of_stock']);

        $this->printfulStock('1', false, false);
        $this->assertSame('out_of_stock', $this->check($product));
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame('out_of_stock', $product->fresh()->auto_deactivated_reason);
    }

    public function test_restocked_products_wait_for_an_admin_to_activate_them(): void
    {
        $product = $this->product('1');
        $this->printfulStock('1', false, false);
        $this->check($product);

        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->put(route('admin.products.toggle-status', $product))->assertSessionHasErrors('is_active');

        $this->printfulStock('1', true, true);
        $this->check($product);
        $this->assertFalse($product->fresh()->is_active);
        $this->get(route('admin.products', ['stock' => 'ready']))->assertOk()->assertSee('Back in stock');

        $this->post(route('admin.products.bulk-activate'), ['ids' => [$product->id]])->assertSessionHasNoErrors();
        $this->assertTrue($product->fresh()->is_active);
        $this->assertNull($product->fresh()->auto_deactivated_reason);
    }

    public function test_stock_is_updated_but_nothing_is_deactivated_when_the_option_is_off(): void
    {
        ProductStockMonitor::setEnabled(false);
        $product = $this->product('1');
        $this->printfulStock('1', false, false);

        $this->check($product);

        $this->assertTrue($product->fresh()->is_active);
        $this->assertDatabaseHas('product_variants', ['sku' => '1-B', 'stock_status' => 'out_of_stock']);
    }

    public function test_a_product_turned_off_by_an_admin_is_not_marked_as_auto_deactivated(): void
    {
        $product = $this->product('1', ['is_active' => false]);
        $this->printfulStock('1', false, false);

        $this->check($product);

        $this->assertNull($product->fresh()->auto_deactivated_reason);
    }

    public function test_a_missing_product_is_deactivated_after_a_second_daily_check(): void
    {
        $product = $this->product('1');
        $this->printful['1'] = [['error' => 'Not found'], 404];

        $this->check($product);
        $this->check($product);
        $this->assertTrue($product->fresh()->is_active);

        $this->travel(23)->hours();
        $this->check($product);
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame('not_available', $product->fresh()->auto_deactivated_reason);
    }

    public function test_an_error_on_one_product_deactivates_it_and_keeps_its_last_known_stock(): void
    {
        $healthy = $this->product('1');
        $this->printfulStock('1', true, true);
        $this->check($healthy);

        $broken = $this->product('2');
        $this->assertSame('error', $this->check($broken));

        $this->assertFalse($broken->fresh()->is_active);
        $this->assertSame('api_error', $broken->fresh()->auto_deactivated_reason);
        $this->assertDatabaseHas('product_variants', ['sku' => '2-A', 'stock_status' => 'in_stock']);
        $this->assertTrue($healthy->fresh()->is_active);
        // Three attempts, plus the healthy product's check and the probe.
        Http::assertSentCount(5);

        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->get(route('admin.products', ['stock' => 'api_error']))->assertOk()->assertSee('pl-row--error', false)->assertSee('Auto: API error');
        $this->get(route('admin.products.edit', $healthy))->assertOk()->assertSee('Stock last checked');
    }

    public function test_an_error_of_the_site_itself_keeps_products_on_sale_and_alerts_once(): void
    {
        config(['services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42']);
        Queue::fake();
        $first = $this->product('1');
        $second = $this->product('2');
        $this->partialMock(PrintfulService::class, function ($mock) {
            $mock->shouldReceive('configured')->andReturn(true);
            $mock->shouldReceive('stockByVendorSku')->twice()->andThrow(
                new QueryException('mysql', 'update `x` set `y` = ?', ['private value'], new \PDOException("Unknown column 'design_uncertain_since'")),
            );
        });

        $this->assertSame('internal', $this->check($first));
        $this->assertSame('internal', $this->check($second));

        $this->assertTrue($first->fresh()->is_active);
        $this->assertNull($first->fresh()->auto_deactivated_reason);
        $this->assertStringContainsString('design_uncertain_since', $first->fresh()->stock_check_error);
        $this->assertNull(app(ProductStockMonitor::class)->outage('printful'));
        Queue::assertPushed(SendTelegramAlert::class, 1);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Unknown column') && ! str_contains($job->html, 'private value'));
    }

    public function test_a_failed_check_is_repeated_after_an_hour_even_when_the_last_good_one_is_recent(): void
    {
        $healthy = $this->product('1');
        $product = $this->product('2');
        $this->printfulStock('1', true, true);
        $this->printfulStock('2', true, true);
        $this->check($healthy);
        $this->check($product);

        $this->travel(10)->minutes();
        $this->printful['2'] = [[], 500];
        $this->assertSame('error', $this->check($product));
        $this->printfulStock('2', true, true);

        $this->travel(30)->minutes();
        $this->artisan('app:sync-product-stock');
        $this->assertFalse($product->fresh()->isReadyToReactivate());

        $this->travel(31)->minutes();
        $this->artisan('app:sync-product-stock');
        $this->assertTrue($product->fresh()->isReadyToReactivate());
    }

    public function test_a_source_outage_deactivates_its_products_only_after_24_hours(): void
    {
        $first = $this->product('1');
        $second = $this->product('2');
        $this->printful = ['1' => [[], 401], '2' => [[], 401]];

        $this->artisan('app:sync-product-stock')->assertSuccessful();
        $this->assertNotNull(app(ProductStockMonitor::class)->outage('printful'));
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get(route('admin.products'))->assertOk()->assertSee("Printful can't be reached", false);

        $this->travel(23)->hours();
        $this->artisan('app:sync-product-stock');
        $this->assertTrue($first->fresh()->is_active);

        $this->travel(2)->hours();
        $this->artisan('app:sync-product-stock');
        $this->assertFalse($first->fresh()->is_active);
        $this->assertFalse($second->fresh()->is_active);
        $this->assertSame('api_error', $second->fresh()->auto_deactivated_reason);

        $this->printfulStock('1', true, true);
        $this->printfulStock('2', true, true);
        $this->travel(2)->hours();
        $this->artisan('app:sync-product-stock');
        $this->assertNull(app(ProductStockMonitor::class)->outage('printful'));
        $this->assertTrue($first->fresh()->isReadyToReactivate());
        $this->assertFalse($first->fresh()->is_active);
    }

    public function test_cj_quantities_are_saved_and_a_failed_inventory_call_is_not_read_as_sold_out(): void
    {
        config(['services.cj.api_key' => 'test-key']);
        Cache::put('cj_access_token', 'token');
        $product = $this->product('77', vendor: 'cj');
        $inventory = ['data' => ['variantInventories' => [
            ['vid' => 'v1', 'inventory' => [['totalInventory' => 30], ['totalInventory' => 12]]],
            ['vid' => 'v2', 'inventory' => [['totalInventory' => 0]]],
        ]]];
        $inventoryStatus = 200;

        Http::swap(new Factory);
        Http::fake(function (Request $request) use (&$inventory, &$inventoryStatus) {
            return str_contains($request->url(), 'getInventoryByPid')
                ? Http::response($inventory, $inventoryStatus)
                : Http::response(['result' => true, 'data' => ['pid' => '77', 'variants' => [
                    ['vid' => 'v1', 'variantSku' => 'A'], ['vid' => 'v2', 'variantSku' => 'B'],
                ]]]);
        });

        $this->assertSame('in_stock', $this->check($product));
        $this->assertDatabaseHas('product_variants', ['sku' => '77-A', 'stock_quantity' => 42, 'stock_status' => 'in_stock']);
        $this->assertDatabaseHas('product_variants', ['sku' => '77-B', 'stock_quantity' => 0, 'stock_status' => 'out_of_stock']);

        [$inventory, $inventoryStatus] = [['message' => 'Server Error'], 500];
        $this->check($product);
        $this->assertDatabaseHas('product_variants', ['sku' => '77-A', 'stock_quantity' => 42, 'stock_status' => 'in_stock']);

        [$inventory, $inventoryStatus] = [['data' => ['variantInventories' => []]], 200];
        $this->check($product);
        $this->assertDatabaseHas('product_variants', ['sku' => '77-A', 'stock_quantity' => 42, 'stock_status' => 'in_stock']);
    }

    public function test_a_product_whose_variants_are_not_linked_is_flagged_but_stays_on_sale(): void
    {
        $product = $this->product('1');
        $product->variants()->update(['vendor_sku' => null]);
        $this->printfulStock('1', true, true);

        $this->assertSame('unlinked', $this->check($product));
        $this->assertTrue($product->fresh()->is_active);
        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->get(route('admin.products'))->assertOk()->assertSee("Can't check stock", false);
    }

    public function test_only_admins_can_change_the_option(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('employee'));
        $this->post(route('admin.products.auto-deactivate'), ['enabled' => 0])->assertForbidden();
        $this->assertTrue(ProductStockMonitor::enabled());

        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->post(route('admin.products.auto-deactivate'), ['enabled' => 0])->assertRedirect();
        $this->assertFalse(ProductStockMonitor::enabled());
    }
}
