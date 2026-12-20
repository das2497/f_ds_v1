<?php

namespace Tests\Feature;

use App\Jobs\RecheckProductStock;
use App\Jobs\SendTelegramAlert;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\VendorProductCandidate;
use App\Services\Vendor\CJService;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class VendorStockWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cj.api_key' => 'cj-key', 'services.printful.api_key' => 'pf-key',
            'services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42',
        ]);
        AppSetting::set('stock_webhooks.token', 'secret');
        AppSetting::set('cj.open_id', '123');
        Cache::put('cj_access_token', 'token');
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function product(string $vendor, string $externalId, array $attributes = []): Product
    {
        $candidate = VendorProductCandidate::create([
            'vendor' => $vendor, 'vendor_external_id' => $externalId, 'raw_payload' => [], 'title' => 'Jacket', 'base_cost' => 5, 'status' => 'listed',
        ]);
        $product = Product::create($attributes + [
            'vendor_product_candidate_id' => $candidate->id, 'source_vendor' => $vendor, 'title' => 'Jacket',
            'slug' => "{$vendor}-{$externalId}", 'price' => 15, 'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => "{$vendor}-{$externalId}", 'vendor_sku' => 'CJ-PINK', 'option_label' => 'Pink', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'stock_quantity' => 50, 'is_active' => true,
        ]);

        return $product;
    }

    private function cjSends(array $message, string $openId = '123'): TestResponse
    {
        $body = json_encode($message);

        return $this->call('POST', route('api.vendor-stock.webhook', ['cj', 'secret']), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SIGN' => base64_encode(hash_hmac('sha256', $body, $openId, true)),
        ], content: $body);
    }

    private function assertRechecked(Product ...$products): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (Product $product) => $product->id, $products),
            Queue::pushed(RecheckProductStock::class)->pluck('productId')->all(),
        );
    }

    public function test_cj_signature_matches_the_example_in_its_documentation(): void
    {
        $this->assertTrue(app(CJService::class)->hasSigned(
            '{"messageId":"123111","messageType":"INSERT","params":"123","type":"PRODUCT"}',
            'AHxoGFMoS/4mZfJ5vFes5//Pz2QibFQhh3GlrTtnWpk=',
        ));
    }

    public function test_a_cj_stock_message_queues_a_check_of_the_product(): void
    {
        $product = $this->product('cj', '77');
        $this->product('cj', '88');
        Cache::put('cj_pid_for_vid:1424608152007086080', '77');

        $this->cjSends(['type' => 'STOCK', 'messageType' => 'INCREASE', 'params' => [
            '1424608152007086080' => [['vid' => '1424608152007086080', 'storageNum' => 3]],
            'UNKNOWN-VID' => [],
        ]])->assertOk();

        $this->assertRechecked($product);
    }

    public function test_a_cj_message_with_a_wrong_signature_is_ignored(): void
    {
        $this->product('cj', '77');

        $this->cjSends(['type' => 'PRODUCT', 'messageType' => 'DELETE', 'params' => ['pid' => '77']], '999')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_only_cj_product_changes_that_affect_availability_are_checked(): void
    {
        $removed = $this->product('cj', '77');
        $this->product('cj', '88');
        $this->product('cj', '99', ['is_active' => false]);

        $this->cjSends(['type' => 'PRODUCT', 'messageType' => 'DELETE', 'params' => ['pid' => '77']]);
        $this->cjSends(['type' => 'PRODUCT', 'messageType' => 'UPDATE', 'params' => ['pid' => '88', 'fields' => ['productDescription']]]);
        $this->cjSends(['type' => 'PRODUCT', 'messageType' => 'DELETE', 'params' => ['pid' => '99']]);

        $this->assertRechecked($removed);
    }

    public function test_a_printful_stock_message_needs_the_token(): void
    {
        $product = $this->product('printful', '71');
        $message = ['type' => 'stock_updated', 'data' => ['product_id' => 71, 'variant_stock' => ['out' => [1], 'discontinued' => []]]];

        $this->postJson(route('api.vendor-stock.webhook', ['printful', 'wrong']), $message)->assertNotFound();
        Queue::assertNothingPushed();

        $this->postJson(route('api.vendor-stock.webhook', ['printful', 'secret']), $message)->assertOk();
        $this->assertRechecked($product);
    }

    public function test_messages_are_refused_before_the_webhooks_are_registered(): void
    {
        AppSetting::set('stock_webhooks.token', '');

        $this->postJson('/api/vendor-stock/printful/anything', ['type' => 'stock_updated'])->assertNotFound();
    }

    public function test_a_recently_checked_product_waits_before_the_next_check(): void
    {
        $this->freezeSecond();
        $product = $this->product('printful', '71', ['stock_attempted_at' => now()->subMinutes(5)]);

        RecheckProductStock::dispatchFor($product->fresh());

        Queue::assertPushed(fn (RecheckProductStock $job) => now()->addMinutes(10)->equalTo($job->delay));
    }

    public function test_the_check_reads_the_stock_from_cj_and_alerts(): void
    {
        $product = $this->product('cj', '77');
        $this->fakeCjStock();

        app()->call([new RecheckProductStock($product->id), 'handle']);

        $this->assertSame(4, $product->variants()->first()->stock_quantity);
        $this->assertSame('77', Cache::get('cj_pid_for_vid:V1'));
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Pink: 4 left'));
    }

    public function test_webhook_checks_leave_part_of_the_daily_allowance_unused(): void
    {
        $product = $this->product('cj', '77');
        Cache::put('stock-extra-checks:cj:'.now()->toDateString(), 600, now()->addDay());

        app()->call([new RecheckProductStock($product->id), 'handle']);

        Http::assertNothingSent();
    }

    public function test_registering_subscribes_to_products_on_sale_or_auto_deactivated(): void
    {
        $this->usePublicAddress();
        AppSetting::set('cj.open_id', '');
        $this->product('cj', '77');
        $this->product('cj', '88', ['is_active' => false, 'auto_deactivated_reason' => 'out_of_stock']);
        $this->product('cj', '99', ['is_active' => false]);
        $this->product('printful', '71');
        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['result' => true, 'data' => ['accessToken' => 'new', 'openId' => 456]]),
            '*/webhook/*' => Http::response(['result' => true]),
            'api.printful.com/webhooks' => Http::response(['result' => ['url' => null]]),
        ]);

        $this->artisan('app:register-stock-webhooks')->assertSuccessful();

        $this->assertSame('456', AppSetting::get('cj.open_id'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/webhook/set')
            && $request['stock'] === ['type' => 'ENABLE', 'callbackUrls' => ['https://shop.example/api/vendor-stock/cj/secret']]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/product/subscribe') && $request['productIds'] === ['77', '88']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), 'printful')
            && $request['params'] === ['stock_updated' => ['product_ids' => [71]]]);
    }

    public function test_a_printful_webhook_of_another_site_is_only_replaced_when_asked(): void
    {
        $this->usePublicAddress();
        $this->product('printful', '71');
        Http::fake(['api.printful.com/webhooks' => Http::response(['result' => ['url' => 'https://other.example/hook']])]);

        $this->artisan('app:register-stock-webhooks')->assertFailed();
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $this->artisan('app:register-stock-webhooks', ['--replace' => true])->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_a_cj_refusal_is_reported(): void
    {
        $this->usePublicAddress();
        $this->product('cj', '77');
        Http::fake(['*/webhook/set' => Http::response(['result' => false, 'message' => 'URL is not reachable'])]);

        $this->artisan('app:register-stock-webhooks')->expectsOutputToContain('URL is not reachable')->assertFailed();
    }

    public function test_nothing_is_registered_from_a_local_address_or_by_the_schedule_before_the_first_time(): void
    {
        $this->product('cj', '77');
        $this->artisan('app:register-stock-webhooks')->assertFailed();

        $this->usePublicAddress();
        AppSetting::set('stock_webhooks.token', '');
        $this->artisan('app:register-stock-webhooks', ['--renew' => true])->assertSuccessful();

        $this->assertNull(StockWebhooks::token());
        Http::assertNothingSent();
    }

    private function usePublicAddress(): void
    {
        URL::forceRootUrl('https://shop.example');
        URL::forceScheme('https');
    }

    private function fakeCjStock(): void
    {
        Http::fake([
            '*/product/query*' => Http::response(['result' => true, 'data' => ['variants' => [
                ['vid' => 'V1', 'variantSku' => 'CJ-PINK', 'inventories' => [['countryCode' => 'US', 'totalInventory' => 4]]],
            ]]]),
            '*/getInventoryByPid*' => Http::response(['result' => true, 'data' => ['variantInventories' => [
                ['vid' => 'V1', 'inventory' => [['countryCode' => 'US', 'totalInventory' => 4]]],
            ]]]),
        ]);
    }
}
