<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductCatalogSheetImportTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET_URL = 'https://docs.google.com/spreadsheets/d/catalog-sheet-id-0123456789/edit?usp=sharing';

    /**
     * Only the service account — no sync spreadsheet ID — so the
     * importer can read but the DB→Sheet push stays out of the way.
     */
    private function configureServiceAccount(): void
    {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $pem);

        AppSetting::set('google_sheets.credentials_json', json_encode([
            'client_email' => 'sync@example.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));
    }

    /**
     * Shaped like the real catalog sheet: a title row, header row(s), and
     * a "Category Lists" lookup grid off to the right with its own
     * "Subcategory" header and filler rows.
     *
     * @return array<string, array<int, array<int, string>>>
     */
    private function catalogTabs(): array
    {
        return [
            'Pet' => [
                ['Pet: Product Entry'],
                [],
                ['Product ID (SKU)', 'Product Name', 'Subcategory', 'Product Category', 'Marketplace  Product Link ', 'Product Link Dropship Site', 'Average Retail  Price (USD)', 'Retail High Price (USD)', 'Retail Low Price (USD)', 'Status', 'Category Check', '', 'Subcategory'],
                ['PRD-01', 'Plush Dog Bed', 'Dog Supplies', 'Dog Beds', '', 'https://www.aliexpress.us/item/3256811621494051.html?spm=a2g0o.productlist&pdp_npi=6', '$58.45', '$185.86', '$43.36', '', 'OK', '', 'Product Category 1'],
                ['PRD-02', 'Slow Feeder Bowl', 'Dog Supplies', 'Dog Bowls & Feeders', '', 'https://www.temu.com/slow-feeder-g-601099.html', '$8.96'],
                ['PRD-03', 'Cat Tree', 'Cat Supplies', 'Cat Trees & Condos', '', 'https://www.aliexpress.com/item/1005001234567.html', '', '', '$20.10'],
                ['', '', '', '', '', '', '', '', '', '', '', '', 'Dog Toys'],
            ],
            'Kitchen and dining ' => [
                ['Kitchen & Dining: Product Entry'],
                ['Product ID (SKU)', 'Product Name', 'Subcategory', 'Product Category', 'Product Link Dropship Site'],
                ['PRD - 01', 'Cast Iron Skillet Set', 'Cookware', 'Frying Pans & Skillets', 'https://www.aliexpress.us/item/3256809589897897.html'],
                // Same item as the Pet tab's dog bed — must not be created twice.
                ['PRD - 02', 'Duplicate Dog Bed Row', 'Cookware', 'Pots', 'https://www.aliexpress.us/item/3256811621494051.html'],
            ],
            'Notes' => [
                ['Anything that is not a product tab is ignored'],
            ],
        ];
    }

    private function fakeCatalogSheet(): void
    {
        $tabs = $this->catalogTabs();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            '*catalog-sheet-id-0123456789/values:batchGet*' => Http::response([
                'valueRanges' => array_map(fn ($rows) => ['values' => $rows], array_values($tabs)),
            ]),
            '*catalog-sheet-id-0123456789?*' => Http::response([
                'sheets' => array_map(fn ($title) => ['properties' => ['title' => $title]], array_keys($tabs)),
            ]),
        ]);
    }

    public function test_every_aliexpress_row_becomes_an_inactive_draft_product(): void
    {
        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        $exitCode = Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Imported 3 draft products (3 AliExpress, 0 CJ); 1 already imported; 1 rows skipped', Artisan::output());
        $this->assertSame(3, Product::count());

        $dogBed = Product::where('title', 'Plush Dog Bed')->firstOrFail();

        $this->assertFalse($dogBed->is_active);
        $this->assertSame('aliexpress', $dogBed->source_vendor);
        $this->assertSame('https://www.aliexpress.us/item/3256811621494051.html', $dogBed->source_url);
        $this->assertSame('58.45', $dogBed->price);
        $this->assertSame([], $dogBed->images);
        $this->assertSame(0, $dogBed->variants()->count());
        $this->assertSame('3256811621494051', $dogBed->vendorProductCandidate->vendor_external_id);
        $this->assertSame('Pet', $dogBed->category->name);
        $this->assertSame('Dog Supplies', $dogBed->subcategory->name);

        // No average price on this row — falls back to the next figure.
        $this->assertSame('20.10', Product::where('title', 'Cat Tree')->firstOrFail()->price);
        $this->assertFalse(Product::where('title', 'Slow Feeder Bowl')->exists());
    }

    public function test_new_categories_are_named_from_the_tab_title_cell_and_start_inactive(): void
    {
        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $kitchen = Category::where('name', 'Kitchen & Dining')->firstOrFail();

        $this->assertFalse($kitchen->is_active);
        $this->assertSame(['Cookware'], $kitchen->subcategories()->pluck('name')->all());
        $this->assertFalse($kitchen->subcategories()->first()->is_active);
        $this->assertSame(['Cat Supplies', 'Dog Supplies'], Category::where('name', 'Pet')->firstOrFail()->subcategories()->orderBy('name')->pluck('name')->all());
    }

    public function test_an_existing_category_is_reused_regardless_of_case(): void
    {
        $existing = Category::create(['name' => 'PET', 'slug' => 'pet', 'is_active' => true]);

        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(1, Category::whereRaw('LOWER(name) = ?', ['pet'])->count());
        $this->assertSame($existing->id, Product::where('title', 'Plush Dog Bed')->firstOrFail()->category_id);
        $this->assertTrue($existing->fresh()->is_active);
    }

    public function test_running_the_import_again_creates_no_duplicates(): void
    {
        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(3, Product::count());
        $this->assertStringContainsString('Imported 0 draft products (0 AliExpress, 0 CJ); 4 already imported', Artisan::output());
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL, '--dry-run' => true]);

        $this->assertStringContainsString('[Dry run] Would import 3 draft products', Artisan::output());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, Category::count());
    }

    public function test_a_sheet_not_shared_with_the_service_account_explains_how_to_fix_it(): void
    {
        $this->configureServiceAccount();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            '*' => Http::response(['error' => ['code' => 403, 'message' => 'The caller does not have permission']], 403),
        ]);

        $exitCode = Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Share it with sync@example.iam.gserviceaccount.com', Artisan::output());
    }

    public function test_the_import_refuses_to_run_without_a_service_account(): void
    {
        $exitCode = Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("isn't configured", Artisan::output());
        Http::assertNothingSent();
    }

    public function test_an_admin_can_run_the_import_from_the_products_page(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->configureServiceAccount();
        $this->fakeCatalogSheet();

        $this->actingAs($admin)
            ->post(route('admin.products.import-sheet'), ['sheet_url' => self::SHEET_URL])
            ->assertRedirect(route('admin.products', ['origin' => 'aliexpress']))
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Imported 3 draft products (inactive) — 3 AliExpress'));

        $this->assertSame(3, Product::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Products Imported from Google Sheet']);
    }

    public function test_an_invalid_link_is_rejected_with_a_message(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->configureServiceAccount();

        $this->actingAs($admin)
            ->post(route('admin.products.import-sheet'), ['sheet_url' => 'https://example.com/not-a-sheet'])
            ->assertRedirect()
            ->assertSessionHasErrors('sheet_url');

        $this->assertSame(0, Product::count());
    }

    public function test_an_employee_cannot_run_the_import(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create();
        $employee->assignRole('employee');

        $this->actingAs($employee)
            ->post(route('admin.products.import-sheet'), ['sheet_url' => self::SHEET_URL])
            ->assertForbidden();
    }
}
