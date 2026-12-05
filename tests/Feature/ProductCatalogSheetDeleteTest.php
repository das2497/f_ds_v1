<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use App\Services\GoogleSheets\GoogleSheetsService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductCatalogSheetDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET_URL = 'https://docs.google.com/spreadsheets/d/catalog-sheet-id-0123456789/edit';

    private const EXTENSION_ITEM_ID = '1005003333333';

    protected function setUp(): void
    {
        parent::setUp();

        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $pem);

        AppSetting::set('google_sheets.credentials_json', json_encode([
            'client_email' => 'sync@example.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));

        $tabs = [
            'Pet' => [
                ['Pet: Product Entry'],
                ['Product ID (SKU)', 'Product Name', 'Subcategory', 'Product Category', 'Product Link Dropship Site', 'Average Retail  Price (USD)'],
                ['PRD-01', 'Plush Dog Bed', 'Dog Supplies', 'Dog Beds', 'https://www.aliexpress.us/item/1005001111111.html?spm=x', '$58.45'],
                ['PRD-02', 'Cat Tree', 'Cat Supplies', 'Cat Trees', 'https://www.aliexpress.us/item/1005002222222.html', '$20.10'],
                ['PRD-03', 'Wig Already From Extension', 'Dog Supplies', 'Dog Toys', 'https://www.aliexpress.us/item/'.self::EXTENSION_ITEM_ID.'.html', '$9.99'],
                ['PRD-04', 'CJ Feeder', 'Dog Supplies', 'Bowls', 'https://www.cjdropshipping.com/product/feeder.html', '$8.96'],
            ],
        ];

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

    /**
     * The extension's own import of one of the sheet's items — created
     * before the sheet import, which therefore skips that row.
     */
    private function extensionImportedProduct(): Product
    {
        $candidate = VendorProductCandidate::create([
            'vendor' => 'aliexpress',
            'vendor_external_id' => self::EXTENSION_ITEM_ID,
            'raw_payload' => ['vendor_external_id' => self::EXTENSION_ITEM_ID, 'title' => 'Blonde Wig', 'variants' => []],
            'title' => 'Blonde Wig',
            'base_cost' => 9,
            'variant_count' => 0,
            'status' => 'listed',
        ]);

        return Product::create([
            'vendor_product_candidate_id' => $candidate->id,
            'source_vendor' => 'aliexpress',
            'title' => 'Blonde Wig',
            'slug' => 'blonde-wig',
            'price' => 20,
            'images' => [],
            'is_active' => false,
        ]);
    }

    /**
     * Imports the sheet, then completes and activates the cat tree, the
     * way an admin would after "Fetch from AliExpress".
     */
    private function importAndActivateCatTree(): Product
    {
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $catTree = Product::where('title', 'Cat Tree')->firstOrFail();
        $catTree->variants()->create(['sku' => 'ALI-1005002222222-1', 'option_label' => 'Grey', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);
        $catTree->update(['is_active' => true]);

        return $catTree;
    }

    private function admin(string $role = 'admin'): User
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_a_dry_run_reports_inactive_and_active_matches_and_deletes_nothing(): void
    {
        $this->importAndActivateCatTree();

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--dry-run' => true]);

        $output = Artisan::output();
        $this->assertStringContainsString('2 inactive and 1 active products were imported from this sheet', $output);
        $this->assertStringContainsString('[Dry run] Would delete 2 products', $output);
        $this->assertSame(3, Product::count());
    }

    public function test_only_inactive_products_are_deleted_by_default(): void
    {
        $catTree = $this->importAndActivateCatTree();
        $dogBed = Product::where('title', 'Plush Dog Bed')->firstOrFail();

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--force' => true]);

        $this->assertStringContainsString('Deleted 2 products', Artisan::output());
        $this->assertNull(Product::find($dogBed->id));
        $this->assertNotNull(Product::find($catTree->id));
        $this->assertSame('discarded', VendorProductCandidate::where('vendor_external_id', '1005001111111')->value('status'));
    }

    public function test_active_products_and_their_variants_go_too_when_asked(): void
    {
        $catTree = $this->importAndActivateCatTree();

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--include-active' => true, '--force' => true]);

        $this->assertStringContainsString('Deleted 3 products', Artisan::output());
        $this->assertSame(0, Product::count());
        $this->assertDatabaseMissing('product_variants', ['product_id' => $catTree->id]);
    }

    public function test_a_product_imported_through_the_extension_is_never_matched(): void
    {
        $wig = $this->extensionImportedProduct();
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--include-active' => true, '--force' => true]);

        $this->assertStringContainsString('Deleted 2 products', Artisan::output());
        $this->assertNotNull(Product::find($wig->id));
    }

    public function test_importing_the_sheet_again_brings_deleted_products_back_as_drafts(): void
    {
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);
        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--force' => true]);
        $this->assertSame(0, Product::count());

        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->assertSame(3, Product::count());
        $this->assertFalse(Product::where('title', 'Plush Dog Bed')->firstOrFail()->is_active);
        $this->assertSame('listed', VendorProductCandidate::where('vendor_external_id', '1005001111111')->value('status'));
    }

    public function test_the_command_asks_before_deleting(): void
    {
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->artisan('products:delete-sheet', ['sheet' => self::SHEET_URL])
            ->expectsConfirmation('Delete 3 products? This cannot be undone.', 'no')
            ->expectsOutput('Cancelled — nothing was deleted.')
            ->assertSuccessful();

        $this->assertSame(3, Product::count());
    }

    public function test_deleted_rows_leave_the_sync_sheet_in_one_batched_call(): void
    {
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);
        $ids = Product::orderBy('id')->pluck('id')->all();

        AppSetting::set('google_sheets.spreadsheet_id', 'sync-sheet-123');
        Http::fake([
            '*sync-sheet-123?fields=sheets.properties*' => Http::response(['sheets' => [
                ['properties' => ['sheetId' => 1, 'title' => GoogleSheetsService::PRODUCTS_SHEET]],
                ['properties' => ['sheetId' => 2, 'title' => GoogleSheetsService::VARIANTS_SHEET]],
            ]]),
            '*sync-sheet-123/values/Products%21A%3AA*' => Http::response(['values' => [['ID'], ...array_map(fn ($id) => [(string) $id], $ids)]]),
            '*sync-sheet-123/values/Variants%21A%3AA*' => Http::response(['values' => [['ID']]]),
            '*sync-sheet-123:batchUpdate*' => Http::response(['replies' => []]),
        ]);

        Artisan::call('products:delete-sheet', ['sheet' => self::SHEET_URL, '--force' => true]);

        $deleteCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'sync-sheet-123:batchUpdate'));

        $this->assertCount(1, $deleteCalls);
        $this->assertSame(
            [4, 3, 2],
            collect($deleteCalls->first()[0]->data()['requests'])->pluck('deleteDimension.range.endIndex')->all()
        );
    }

    public function test_an_admin_previews_first_and_only_the_confirm_step_deletes(): void
    {
        $admin = $this->admin();
        $this->importAndActivateCatTree();

        $this->actingAs($admin)
            ->post(route('admin.products.delete-sheet.preview'), ['sheet_url' => self::SHEET_URL])
            ->assertRedirect(route('admin.products', ['origin' => 'aliexpress']))
            ->assertSessionHas('sheetDeletePreview', fn ($preview) => $preview['inactive'] === 2 && $preview['active'] === 1 && ! $preview['changed']);

        $this->assertSame(3, Product::count());

        $this->actingAs($admin)
            ->delete(route('admin.products.delete-sheet'), ['sheet_url' => self::SHEET_URL, 'include_active' => '0', 'expected_count' => 2])
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Deleted 2 products'));

        $this->assertSame(['Cat Tree'], Product::pluck('title')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Products Deleted via Google Sheet']);
    }

    public function test_the_preview_page_shows_the_confirm_button(): void
    {
        $admin = $this->admin();
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('admin.products.delete-sheet.preview'), ['sheet_url' => self::SHEET_URL])
            ->assertOk()
            ->assertSee('Delete 3 products');
    }

    public function test_confirming_with_a_stale_count_shows_a_fresh_preview_instead_of_deleting(): void
    {
        $admin = $this->admin();
        Artisan::call('products:import-sheet', ['sheet' => self::SHEET_URL]);

        $this->actingAs($admin)
            ->delete(route('admin.products.delete-sheet'), ['sheet_url' => self::SHEET_URL, 'expected_count' => 2])
            ->assertSessionHas('sheetDeletePreview', fn ($preview) => $preview['changed'] && $preview['inactive'] === 3);

        $this->assertSame(3, Product::count());
    }

    public function test_an_employee_cannot_preview_or_delete(): void
    {
        $employee = $this->admin('employee');

        $this->actingAs($employee)->post(route('admin.products.delete-sheet.preview'), ['sheet_url' => self::SHEET_URL])->assertForbidden();
        $this->actingAs($employee)->delete(route('admin.products.delete-sheet'), ['sheet_url' => self::SHEET_URL, 'expected_count' => 1])->assertForbidden();
    }
}
