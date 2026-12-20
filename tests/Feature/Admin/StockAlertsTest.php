<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendTelegramAlert;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use App\Services\Alerts\StockChanges;
use App\Services\Vendor\CJService;
use App\Services\Vendor\ProductStockMonitor;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StockAlertsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> vendor SKU => quantity at CJ */
    private array $stock = ['Pink' => 50, 'Black' => 50];

    private int $checks = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config(['services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42']);
        Queue::fake();
        ProductStockMonitor::setEnabled(true);

        $this->partialMock(CJService::class, function ($mock) {
            $mock->shouldReceive('configured')->andReturn(true);
            $mock->shouldReceive('stockByVendorSku')->andReturnUsing(function () {
                $this->checks++;

                return $this->stock;
            });
        });
    }

    private function product(array $attributes = []): Product
    {
        $candidate = VendorProductCandidate::create([
            'vendor' => 'cj', 'vendor_external_id' => '77', 'raw_payload' => [], 'title' => 'Jacket', 'base_cost' => 5, 'status' => 'listed',
        ]);
        $product = Product::create($attributes + [
            'vendor_product_candidate_id' => $candidate->id, 'source_vendor' => 'cj', 'title' => 'Jacket', 'slug' => 'jacket', 'price' => 15, 'is_active' => true,
        ]);

        foreach (['Pink', 'Black'] as $name) {
            $product->variants()->create([
                'sku' => $name, 'vendor_sku' => $name, 'option_label' => $name, 'cost_price' => 5,
                'stock_status' => 'in_stock', 'stock_quantity' => 50, 'is_active' => true,
            ]);
        }

        return $product->fresh();
    }

    private function sync(): void
    {
        $this->artisan('app:sync-product-stock')->assertSuccessful();
    }

    /**
     * Runs the next day's check with this much stock.
     *
     * @return list<SendTelegramAlert>
     */
    private function alertsFor(int $pink, int $black): array
    {
        $this->stock = ['Pink' => $pink, 'Black' => $black];
        Queue::fake();
        $this->travel(24)->hours();
        $this->sync();

        return Queue::pushed(SendTelegramAlert::class)->all();
    }

    public function test_low_stock_is_reported_once_until_it_recovers(): void
    {
        $this->product();

        $alerts = $this->alertsFor(10, 11);
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('Jacket – Pink: 10 left', $alerts[0]->html);
        $this->assertStringNotContainsString('Black', $alerts[0]->html);
        $this->assertTrue($alerts[0]->silent);

        $this->assertSame([], $this->alertsFor(4, 11));
        $this->assertSame([], $this->alertsFor(30, 11));
        $this->assertCount(1, $this->alertsFor(9, 11));
    }

    public function test_one_message_covers_a_variant_selling_out_and_another_coming_back(): void
    {
        $this->product();
        $this->alertsFor(0, 50);

        $alerts = $this->alertsFor(5, 0);

        $this->assertCount(1, $alerts);
        $this->assertStringContainsString("Sold out</b> (1)\n• Jacket – Black", $alerts[0]->html);
        $this->assertStringContainsString("Back in stock</b> (1)\n• Jacket – Pink: 5 left", $alerts[0]->html);
        $this->assertStringNotContainsString('Low stock', $alerts[0]->html);
    }

    public function test_auto_deactivation_is_loud_and_availability_is_reported_afterwards(): void
    {
        $product = $this->product();

        $alerts = $this->alertsFor(0, 0);
        $this->assertCount(1, $alerts);
        $this->assertFalse($alerts[0]->silent);
        $this->assertStringContainsString('• Jacket: Out of stock', $alerts[0]->html);
        $this->assertStringNotContainsString('Sold out', $alerts[0]->html);

        $alerts = $this->alertsFor(50, 0);
        $this->assertStringContainsString('Available again', $alerts[0]->html);
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame([], $this->alertsFor(50, 0));
    }

    public function test_products_kept_off_sale_by_an_admin_are_not_reported(): void
    {
        $this->product(['is_active' => false]);

        $this->assertSame([], $this->alertsFor(2, 0));
    }

    public function test_a_changed_cost_is_reported(): void
    {
        $product = $this->product();
        $changes = app(StockChanges::class);
        $before = $changes->snapshot($product);
        $product->variants()->where('sku', 'Pink')->update(['cost_price' => 6.8]);

        $changes->compare($product, $before);
        $changes->send();

        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Jacket – Pink: $5.00 → $6.80'));
    }

    public function test_long_lists_are_split_into_messages_telegram_accepts(): void
    {
        $changes = app(StockChanges::class);

        foreach (range(1, 40) as $number) {
            $changes->deactivated(new Product(['title' => str_repeat('<&>', 20).$number]), 'Out of stock');
        }
        $changes->send();

        $jobs = Queue::pushed(SendTelegramAlert::class);
        $this->assertGreaterThan(1, $jobs->count());
        $jobs->each(fn (SendTelegramAlert $job) => $this->assertLessThanOrEqual(4096, mb_strlen($job->html)));
        $this->assertStringContainsString('… and 10 more', $jobs->last()->html);
    }

    public function test_low_stock_products_are_checked_hourly_and_others_every_six_hours(): void
    {
        $product = $this->product();
        $this->sync();
        $this->checks = 0;

        $this->travel(2)->hours();
        $this->sync();
        $this->assertSame(0, $this->checks);

        $this->travel(5)->hours();
        $this->sync();
        $this->assertSame(1, $this->checks);

        $product->variants()->update(['stock_quantity' => 3]);
        $this->travel(1)->hours();
        $this->sync();
        $this->assertSame(2, $this->checks);
    }

    public function test_extra_checks_stop_at_the_daily_allowance_but_the_daily_check_goes_on(): void
    {
        $this->travelTo(now()->startOfDay());
        $this->product();
        $this->sync();
        Cache::put('stock-extra-checks:cj:'.now()->toDateString(), 1000, now()->addDays(2));
        $this->checks = 0;

        $this->travel(7)->hours();
        $this->sync();
        $this->assertSame(0, $this->checks);

        $this->travel(16 * 60 + 30)->minutes();
        $this->sync();
        $this->assertSame(1, $this->checks);
    }

    public function test_turning_a_product_on_or_off_names_who_did_it(): void
    {
        $product = $this->product();
        $this->actingAs(User::factory()->create(['name' => 'Sam Admin'])->assignRole('admin'));

        $this->put(route('admin.products.toggle-status', $product));
        Queue::assertPushed(fn (SendTelegramAlert $job) => $job->silent && str_contains($job->html, "Deactivated</b> by Sam Admin (1)\n• Jacket"));

        $this->post(route('admin.products.bulk-activate'), ['ids' => [$product->id]]);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Activated</b> by Sam Admin'));
        Queue::assertPushed(SendTelegramAlert::class, 2);
    }

    public function test_a_status_change_in_the_google_sheet_is_reported_but_other_edits_are_not(): void
    {
        $product = $this->product();
        $edit = fn (string $active) => $this->withoutMiddleware()->postJson(route('api.sheet-sync.webhook'), [
            'sheet' => 'Products', 'id' => $product->id, 'values' => ['Title' => 'Jacket', 'Price' => 20, 'Active' => $active],
        ])->assertOk();

        $edit('TRUE');
        Queue::assertNothingPushed();

        $edit('FALSE');
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Deactivated</b> by the Google Sheet'));
    }

    public function test_an_admin_can_change_the_low_stock_level(): void
    {
        $this->assertSame(10, StockChanges::lowStockThreshold());

        $this->actingAs(User::factory()->create()->assignRole('employee'));
        $this->post(route('admin.products.low-stock-threshold'), ['threshold' => 3])->assertForbidden();

        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->post(route('admin.products.low-stock-threshold'), ['threshold' => 3])->assertRedirect();
        $this->assertSame(3, StockChanges::lowStockThreshold());
        $this->get(route('admin.products'))->assertOk()->assertSee('name="threshold" value="3"', false);
    }
}
