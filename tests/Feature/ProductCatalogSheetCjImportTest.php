<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductCatalogSheetCjImportTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET_URL = 'https://docs.google.com/spreadsheets/d/cj-sheet-id-0123456789/edit?usp=sharing';

    private const DOG_BED_PID = '1602233277266538496';

    private const BACKPACK_PID = 'FF10D3C0-679C-4C38-8F48-8961E85AE312';

    protected function setUp(): void
    {
        parent::setUp();

        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $pem);

        AppSetting::set('google_sheets.credentials_json', json_encode([
            'client_email' => 'sync@example.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));
        AppSetting::set('pricing.profit_margin_percent', '100');
    }

    /**
     * Shaped like the real CJ catalog sheet: "Price (USD)" is CJ's cost,
     * and links carry a "?warehouse=US" query string. The backpack has an
     * older UUID-style pid.
     *
     * @param  array<int, array<int, string>>  $extraRows
     */
    private function fakeSheetAndCj(int $cjStatus = 200, array $extraRows = []): void
    {
        $tabs = [
            'Pet' => [
                ['Pet: Product Entry'],
                ['Product ID (SKU)', 'Product Name', 'Subcategory', 'Product Category', 'Product Link of CJ Dropshipping Store ', 'Price (USD)', 'Status', 'Category Check', '', 'Subcategory'],
                ['CJGY1636313', 'Dog Bed', 'Dog Supplies', 'Dog Beds', 'https://www.cjdropshipping.com/product/dog-bed-p-'.self::DOG_BED_PID.'.html?warehouse=US', '$5.92', 'Draft', 'OK', '', 'Dog Supplies'],
                ['CJJJCWGY02426', 'Dog Carrier Backpack', 'Travel & Safety', 'Pet Carriers', 'https://www.cjdropshipping.com/product/dog-carrier-backpack-p-'.self::BACKPACK_PID.'.html?warehouse=US', '$9.62', 'Draft', 'OK'],
                ...$extraRows,
            ],
        ];

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            '*cj-sheet-id-0123456789/values:batchGet*' => Http::response([
                'valueRanges' => array_map(fn ($rows) => ['values' => $rows], array_values($tabs)),
            ]),
            '*cj-sheet-id-0123456789?*' => Http::response([
                'sheets' => array_map(fn ($title) => ['properties' => ['title' => $title]], array_keys($tabs)),
            ]),
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'cj-token']]),
            '*/product/stock/getInventoryByPid*' => Http::response(['data' => ['variantInventories' => []]]),
            '*/product/query*' => function (Request $request) use ($cjStatus) {
                if ($cjStatus !== 200) {
                    return Http::response(['message' => 'error'], $cjStatus);
                }

                $pid = $request->data()['pid'];

                return Http::response(['data' => [
                    'pid' => $pid,
                    'productNameEn' => "CJ name for {$pid}",
                    'productSku' => "SKU-{$pid}",
                    'bigImage' => "https://cf.cjdropshipping.com/{$pid}-main.jpg",
                    'productImageSet' => ["https://cf.cjdropshipping.com/{$pid}-2.jpg"],
                    'description' => '<p>Soft and washable.</p>',
                    'productKeyEn' => 'Color',
                    'variants' => [
                        ['vid' => "{$pid}-1", 'variantSku' => "{$pid}-GREY", 'variantNameEn' => 'Grey', 'variantKey' => 'Grey', 'variantSellPrice' => 6.5],
                        ['vid' => "{$pid}-2", 'variantSku' => "{$pid}-BLUE", 'variantNameEn' => 'Blue', 'variantKey' => 'Blue', 'variantSellPrice' => 5.0],
                    ],
                ]]);
            },
        ]);
    }

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_cj_rows_become_drafts_with_photos_description_and_a_variant_list(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertStringContainsString('Imported 2 draft products (0 AliExpress, 2 CJ)', Artisan::output());

        $dogBed = Product::where('title', 'Dog Bed')->firstOrFail();
        $this->assertSame('cj', $dogBed->source_vendor);
        $this->assertFalse($dogBed->is_active);
        $this->assertSame('https://www.cjdropshipping.com/product/dog-bed-p-'.self::DOG_BED_PID.'.html', $dogBed->source_url);
        $this->assertSame(['https://cf.cjdropshipping.com/'.self::DOG_BED_PID.'-main.jpg', 'https://cf.cjdropshipping.com/'.self::DOG_BED_PID.'-2.jpg'], $dogBed->images);
        $this->assertStringContainsString('Soft and washable.', $dogBed->description);
        // Cheapest variant ($5.00) plus the shop's 100% margin.
        $this->assertEquals(10.00, $dogBed->price);
        $this->assertSame(0, $dogBed->variants()->count());

        $candidate = $dogBed->vendorProductCandidate;
        $this->assertSame(self::DOG_BED_PID, $candidate->vendor_external_id);
        $this->assertSame('google_sheet', $candidate->raw_payload['source']);
        $this->assertCount(2, $candidate->raw_payload['variants']);

        $this->assertSame(self::BACKPACK_PID, Product::where('title', 'Dog Carrier Backpack')->firstOrFail()->vendorProductCandidate->vendor_external_id);
    }

    public function test_the_edit_page_offers_the_cj_variants_to_add(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj();
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->actingAs($this->admin())
            ->get(route('admin.products.edit', Product::where('title', 'Dog Bed')->firstOrFail()))
            ->assertOk()
            ->assertSee('Add More Variants')
            ->assertSee(self::DOG_BED_PID.'-BLUE');
    }

    public function test_without_cj_connected_drafts_are_still_created_and_the_next_import_fills_them_in(): void
    {
        config(['services.cj.api_key' => null]);
        $this->fakeSheetAndCj();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertStringContainsString("2 CJ products have no photos or variants yet — CJ Dropshipping isn't connected", Artisan::output());
        $dogBed = Product::where('title', 'Dog Bed')->firstOrFail();
        $this->assertSame([], $dogBed->images);
        // The sheet's CJ cost ($5.92) plus the 100% margin.
        $this->assertEquals(11.84, $dogBed->price);

        config(['services.cj.api_key' => 'test-cj-key']);
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $output = Artisan::output();
        $this->assertStringContainsString('Imported 0 draft products (0 AliExpress, 0 CJ); 2 already imported', $output);
        $this->assertStringNotContainsString('have no photos', $output);
        $dogBed->refresh();
        $this->assertCount(2, $dogBed->images);
        $this->assertEquals(10.00, $dogBed->price);
        $this->assertCount(2, $dogBed->vendorProductCandidate->raw_payload['variants']);
        $this->assertSame('google_sheet', $dogBed->vendorProductCandidate->raw_payload['source']);
    }

    public function test_a_cj_outage_is_reported_without_stopping_the_import(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj(cjStatus: 500);

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $output = Artisan::output();
        $this->assertStringContainsString('Imported 2 draft products', $output);
        $this->assertStringContainsString("2 CJ products have no photos or variants yet — CJ Dropshipping couldn't be reached", $output);
    }

    public function test_a_product_already_published_from_cj_research_is_skipped_and_never_deleted_by_the_sheet(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj();
        $candidate = VendorProductCandidate::create([
            'vendor' => 'cj',
            'vendor_external_id' => self::DOG_BED_PID,
            'raw_payload' => ['vendor_external_id' => self::DOG_BED_PID, 'variants' => []],
            'title' => 'Researched Dog Bed',
            'base_cost' => 5,
            'variant_count' => 0,
            'status' => 'listed',
        ]);
        $researched = Product::create([
            'vendor_product_candidate_id' => $candidate->id,
            'source_vendor' => 'cj',
            'title' => 'Researched Dog Bed',
            'slug' => 'researched-dog-bed',
            'price' => 15,
            'images' => [],
            'is_active' => false,
        ]);

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);
        $this->assertStringContainsString('Imported 1 draft products (0 AliExpress, 1 CJ); 1 already imported', Artisan::output());

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--force' => true]);

        $this->assertStringContainsString('Deleted 1 products', Artisan::output());
        $this->assertSame(['Researched Dog Bed'], Product::pluck('title')->all());
        $this->assertSame([], $researched->fresh()->images);
    }

    public function test_the_products_page_import_lands_on_the_cj_filter(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj();

        $this->actingAs($this->admin())
            ->post(route('admin.products.import-sheet'), ['sheet_url' => self::SHEET_URL])
            ->assertRedirect(route('admin.products', ['origin' => 'cj']))
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Imported 2 draft products (inactive) — 2 CJ'));
    }

    public function test_a_sheet_mixing_aliexpress_and_cj_rows_imports_both(): void
    {
        config(['services.cj.api_key' => 'test-cj-key']);
        $this->fakeSheetAndCj(extraRows: [
            ['PRD-9', 'Cat Tree', 'Cat Supplies', 'Cat Trees', 'https://www.aliexpress.us/item/1005001234567.html', '$20.10'],
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.products.import-sheet'), ['sheet_url' => self::SHEET_URL])
            ->assertRedirect(route('admin.products'))
            ->assertSessionHas('status', fn ($status) => str_contains($status, '1 AliExpress, 2 CJ'));

        $this->assertSame('aliexpress', Product::where('title', 'Cat Tree')->value('source_vendor'));
    }
}
