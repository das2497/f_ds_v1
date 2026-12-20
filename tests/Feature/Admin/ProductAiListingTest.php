<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductAiListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ollama.api_key' => 'test-key',
            'services.aliexpress.app_key' => 'app', 'services.aliexpress.app_secret' => 'secret',
            'store.name' => 'Shobley',
        ]);
    }

    private function connectAliExpress(): void
    {
        $nowMs = (int) (microtime(true) * 1000);

        AppSetting::set('aliexpress.token', json_encode([
            'access_token' => 'live-token', 'refresh_token' => 'refresh-1',
            'expire_time' => $nowMs + 86_400_000, 'refresh_token_valid_time' => $nowMs + 30 * 86_400_000,
        ]));
    }

    private function product(string $vendor = 'aliexpress'): Product
    {
        return Product::create([
            'source_vendor' => $vendor, 'source_url' => 'https://www.aliexpress.com/item/1005001234.html',
            'title' => 'LED COB Strip Wholesale', 'slug' => 'led-cob-strip', 'price' => 20, 'images' => [], 'is_active' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $written
     */
    private function fakeApis(array $written): void
    {
        Http::fake([
            'api-sg.aliexpress.com/*' => Http::response(['aliexpress_ds_product_get_response' => ['rsp_code' => 200, 'result' => [
                'ae_item_base_info_dto' => ['subject' => 'LED COB Strip 5V USB', 'detail' => '<style>.a{top:77px}</style><p>Width: 8mm</p><p>Waterproof grade: IP20</p>'],
                'ae_item_properties' => ['ae_item_property' => [['attr_name' => 'Voltage', 'attr_value' => '5', 'attr_value_unit' => 'V']]],
                'package_info_dto' => ['gross_weight' => '0.120'],
            ]]]),
            'ollama.com/*' => Http::response(['choices' => [['message' => ['content' => "```json\n".json_encode($written)."\n```"]]]]),
        ]);
    }

    private function actingAsAdmin(): self
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $this->actingAs($admin);
    }

    private function write(Product $product): TestResponse
    {
        return $this->actingAsAdmin()->postJson(route('admin.products.ai-listing', $product));
    }

    /**
     * @return array<string, mixed> the product data the AI was given
     */
    private function factsSentToAi(): array
    {
        $request = Http::recorded(fn (Request $request) => str_contains($request->url(), 'ollama.com'))->first()[0];

        return json_decode($request['messages'][1]['content'], true);
    }

    public function test_it_returns_a_listing_written_from_aliexpress_data_without_saving(): void
    {
        $this->connectAliExpress();
        $this->fakeApis([
            'title' => 'USB LED Strip Light',
            'intro' => 'Soft <b>even</b> light & no dark spots.',
            'features' => [['title' => 'Slim:', 'text' => 'Only 8mm wide.'], 'junk'],
            'specifications' => [['name' => 'Voltage', 'value' => '5 V'], ['name' => 'Power', 'value' => '99W']],
            'whats_included' => [],
            'good_to_know' => ['Rated IP20, for indoor use.'],
            'slug' => 'USB LED strip light',
            'meta_title' => 'USB LED Strip Light for TV, Mirror and Wall Decoration at Home',
            'meta_description' => 'Lasts 50,000 hours.',
        ]);
        $product = $this->product();
        Product::create(['source_vendor' => 'manual', 'title' => 'x', 'slug' => 'usb-led-strip-light', 'price' => 1, 'images' => [], 'is_active' => false]);

        $response = $this->write($product)->assertOk();

        $this->assertSame(
            '<p>Soft even light &amp; no dark spots.</p>'
            .'<h3>Why You\'ll Love It</h3><ul><li><strong>Slim:</strong> Only 8mm wide.</li></ul>'
            .'<h3>Specifications</h3><table><tbody><tr><th>Voltage</th><td>5 V</td></tr></tbody></table>'
            .'<h3>Good to Know</h3><ul><li>Rated IP20, for indoor use.</li></ul>',
            $response->json('listing.description'),
        );
        $this->assertSame('usb-led-strip-light-2', $response->json('listing.slug'));
        $this->assertSame('USB LED Strip Light for TV, Mirror and Wall', $response->json('listing.meta_title'));
        $this->assertSame(['50000'], $response->json('unverified_numbers'));
        $this->assertSame('LED COB Strip Wholesale', $product->refresh()->title);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'ollama.com')
            && json_decode($request['messages'][1]['content'], true)['supplier_description'] === 'Width: 8mm Waterproof grade: IP20'
            && json_decode($request['messages'][1]['content'], true)['specifications'] === [['name' => 'Voltage', 'value' => '5 V']]);
    }

    public function test_it_writes_the_short_description_and_only_usable_highlights(): void
    {
        $this->connectAliExpress();
        $this->fakeApis([
            'title' => 'USB LED Strip Light',
            'intro' => 'Soft, even light.',
            'short_description' => 'Even light for 12 rooms.',
            'highlights' => ['Runs on <b>5</b> V USB power', 'Lasts 50,000 hours', str_repeat('long ', 17), ['junk'], 'Slim 8mm strip', 'Runs on 5 V USB power', 'Soft even glow', 'One too many'],
        ]);

        $this->write($this->product())->assertOk()
            ->assertJsonPath('listing.short_description', 'Even light for 12 rooms.')
            ->assertJsonPath('listing.highlights', ['Runs on 5 V USB power', 'Slim 8mm strip', 'Soft even glow'])
            ->assertJsonPath('unverified_numbers', ['12']);
    }

    public function test_it_writes_the_page_sections_and_flags_numbers_the_listing_lacks(): void
    {
        $this->connectAliExpress();
        $this->fakeApis([
            'title' => 'USB LED Strip Light',
            'intro' => 'Soft, even light.',
            'page_sections' => [
                ['icon' => 'brightness-high', 'heading' => 'Light <b>Without</b> Dark Spots', 'text' => 'Glows evenly for 12 hours.'],
                'junk',
                ['icon' => 'made-up', 'heading' => 'Slim Enough to Hide', 'text' => 'Only 8mm wide.'],
                ['icon' => 'heart', 'heading' => 'No text'],
                ['icon' => 'heart', 'heading' => 'Too long', 'text' => str_repeat('long ', 90)],
            ],
            'section_points' => ['Plugs into USB', 'Lasts 50,000 hours', ['junk']],
            'section_tip' => 'Wipe the wall <b>before</b> you stick it on.',
            'closing_line' => 'Light up your room',
            'specifications' => [['name' => 'Voltage', 'value' => '5 V'], ['name' => 'Power', 'value' => '99W']],
        ]);

        $this->write($this->product())->assertOk()
            ->assertJsonPath('listing.page_sections', '<h3 class="bi-brightness-high">Light Without Dark Spots</h3><p>Glows evenly for 12 hours.</p><ul><li>Plugs into USB</li></ul>'
                .'<h3 class="bi-stars">Slim Enough to Hide</h3><p>Only 8mm wide.</p><p class="rte-card">Wipe the wall before you stick it on.</p>'
                .'<table><tbody><tr><th>Voltage</th><td>5 V</td></tr></tbody></table><p class="rte-banner"><strong>Light up your room</strong></p>')
            ->assertJsonPath('unverified_numbers', ['12']);
    }

    public function test_a_missing_short_description_uses_the_intro_and_missing_highlights_stay_empty(): void
    {
        $this->connectAliExpress();
        $this->fakeApis(['title' => 'USB LED Strip Light', 'intro' => 'Soft, even light.']);

        $this->write($this->product())->assertOk()
            ->assertJsonPath('listing.short_description', 'Soft, even light.')
            ->assertJsonPath('listing.highlights', []);
    }

    public function test_it_explains_when_aliexpress_is_not_connected(): void
    {
        Http::fake();

        $this->write($this->product())->assertUnprocessable()->assertJsonFragment(['message' => 'AliExpress isn\'t connected — connect it on the Gateway Settings page first.']);

        Http::assertNothingSent();
    }

    public function test_a_rejected_ollama_key_is_named_as_the_problem(): void
    {
        $this->connectAliExpress();
        Http::fake(['ollama.com/*' => Http::response(['error' => 'Unauthorized'], 401)]);
        $this->fakeApis([]);

        $this->write($this->product())->assertUnprocessable()->assertJsonFragment(['message' => 'Ollama rejected the API key — check it on the Gateway Settings page.']);
    }

    public function test_an_unusable_ai_answer_is_reported_instead_of_blanking_the_form(): void
    {
        $this->connectAliExpress();
        $this->fakeApis(['title' => '']);

        $this->write($this->product())->assertUnprocessable()->assertJsonMissingPath('listing');
    }

    public function test_the_button_is_not_offered_without_vendor_data(): void
    {
        $this->write($manual = $this->product('manual'))->assertNotFound();

        $this->get(route('admin.products.edit', $manual))->assertOk()->assertDontSee('id="aiListingBtn"', false);

        $manual->update(['source_vendor' => 'aliexpress']);
        $this->get(route('admin.products.edit', $manual))->assertOk()->assertSee('id="aiListingBtn"', false);
    }

    public function test_the_manual_create_page_writes_from_the_pasted_link(): void
    {
        $this->connectAliExpress();
        $this->fakeApis(['title' => 'USB LED Strip', 'intro' => 'Even light.', 'slug' => 'led-cob-strip']);
        $this->product();

        $this->actingAsAdmin()->get(route('admin.products.create-manual'))->assertOk()->assertSee('Write with AI from AliExpress');

        $this->postJson(route('admin.products.ai-listing.draft'), ['source_url' => 'https://example.com/lamp'])
            ->assertUnprocessable()->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Paste the AliExpress product link'));

        $this->postJson(route('admin.products.ai-listing.draft'), [
            'source_url' => 'https://www.aliexpress.com/item/1005001234.html?spm=a1', 'category' => 'Home > Lighting', 'options' => ['Warm / 2m', 'Warm / 2m'],
        ])->assertOk()->assertJsonPath('listing.title', 'USB LED Strip')->assertJsonPath('listing.slug', 'led-cob-strip-2');

        $facts = $this->factsSentToAi();
        $this->assertSame('LED COB Strip 5V USB', $facts['supplier_title']);
        $this->assertSame(['Warm / 2m'], $facts['options_we_sell']);
        $this->assertSame('Home > Lighting', $facts['shop_category']);
        $this->assertSame(1, Product::count());
    }

    public function test_the_vendor_create_page_writes_from_the_saved_vendor_data_without_aliexpress(): void
    {
        $this->fakeApis(['title' => 'Leather Watch Band', 'intro' => 'A soft band.']);
        $candidate = VendorProductCandidate::create([
            'vendor' => 'cj', 'vendor_external_id' => 'E4A8', 'title' => 'Two Section Ring Strap', 'base_cost' => 6.64, 'status' => 'selected',
            'raw_payload' => ['description' => '<p>Material: Leather<br>Style: Fashion</p>', 'material' => 'Leather', 'supplier_name' => 'Secret Supplier', 'variants' => []],
        ]);

        $this->actingAsAdmin()->get(route('admin.products.create', $candidate))->assertOk()->assertSee('Write with AI from CJ Dropshipping');

        $this->postJson(route('admin.products.ai-listing.draft'), ['candidate_id' => $candidate->id, 'options' => ['Black']])
            ->assertOk()->assertJsonPath('listing.title', 'Leather Watch Band');

        $facts = $this->factsSentToAi();
        $this->assertSame('Material: Leather Style: Fashion', $facts['supplier_description']);
        $this->assertSame(['Black'], $facts['options_we_sell']);
        $this->assertStringNotContainsString('Secret Supplier', json_encode($facts));
        Http::assertSentCount(1);
    }

    public function test_a_saved_cj_or_printful_product_is_written_from_its_saved_vendor_data(): void
    {
        $this->fakeApis(['title' => 'Performance Tee', 'intro' => 'A light tee.', 'slug' => 'led-cob-strip']);
        $candidate = VendorProductCandidate::create([
            'vendor' => 'printful', 'vendor_external_id' => '605', 'title' => 'Unisex Tee | A4 N3142', 'base_cost' => 19, 'status' => 'listed',
            'raw_payload' => ['description' => '100% polyester', 'variants' => []],
        ]);
        $product = $this->product('printful');
        $product->update(['vendor_product_candidate_id' => $candidate->id]);
        $product->variants()->create(['sku' => 'T-1', 'option_label' => 'Black / M', 'color' => 'Black', 'size' => 'M', 'cost_price' => 19, 'stock_status' => 'in_stock', 'is_active' => true]);
        $product->variants()->create(['sku' => 'T-2', 'option_label' => 'Red / M', 'color' => 'Red', 'size' => 'M', 'cost_price' => 19, 'stock_status' => 'in_stock', 'is_active' => false]);

        $this->actingAsAdmin()->get(route('admin.products.edit', $product))->assertOk()->assertSee('Write with AI from Printful');

        // Its own slug isn't "taken".
        $this->postJson(route('admin.products.ai-listing', $product))
            ->assertOk()->assertJsonPath('listing.title', 'Performance Tee')->assertJsonPath('listing.slug', 'led-cob-strip');

        $facts = $this->factsSentToAi();
        $this->assertSame('Unisex Tee | A4 N3142', $facts['supplier_title']);
        $this->assertSame('100% polyester', $facts['supplier_description']);
        $this->assertSame(['Black / M'], $facts['options_we_sell']);
    }
}
