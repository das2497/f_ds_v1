<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

class ProductSpreadsheetUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    /**
     * Shaped like the store's own export: inline strings, numbers and
     * booleans, a blank product ID column, and a hidden lookup tab.
     *
     * @return array<string, array<int, array<int, string|float|bool|null>>>
     */
    private function workbookTabs(): array
    {
        return [
            'Products' => [
                ['ID', 'Title', 'Description', 'Price', 'Compare At Price', 'Active', 'Source Vendor', 'Updated At', 'Category', 'Subcategory', 'Source URL', 'Sync Status'],
                ['1005010572717555', 'Rechargeable Hand Warmer', "Fast heating\n3 speeds", 68.98999999999999, null, true, 'aliexpress', 46373.56, 'Winter Gear', 'Warmers', 'https://www.aliexpress.us/item/3256810386402803.html', null],
                ['1005012718937640', 'Feeder Desiccant', null, 81.99, 99.0, true, 'aliexpress', 46373.56, null, null, 'https://www.aliexpress.us/item/3256812532622888.html', null],
            ],
            'Variants' => [
                ['ID', 'Product ID', 'SKU', 'Option Label', 'Color', 'Size', 'Cost Price', 'Price', 'Stock Status', 'Active', 'Updated At', 'Sync Status'],
                [null, '1005010572717555', 'SHB-1005010572717555-1', 'Hand Warmer White', 'White', null, 15.95, 68.98999999999999, 'in_stock', true],
                [null, '1005010572717555', 'SHB-1005010572717555-2', 'Hand Warmer Black', 'Black', null, 12.25, 53.99, 'out_of_stock', false],
                [null, '1005012718937640', 'SHB-1005012718937640-1', 'Desiccant 5 Pieces', '5 Pieces', 'No plug', 5.45, 27.99, 'in_stock', true],
            ],
            'Categories' => [
                ['Category', 'Subcategory'],
                ['Home & Tech', 'Smart Home'],
            ],
        ];
    }

    /**
     * @param  array<string, array<int, array<int, string|float|bool|null>>>  $tabs
     */
    private function xlsx(array $tabs): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        $sheets = '';
        $rels = '';
        $i = 0;

        foreach ($tabs as $title => $rows) {
            $i++;
            $sheets .= '<sheet name="'.e($title).'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';

            $xmlRows = '';

            foreach ($rows as $r => $row) {
                $cells = '';

                foreach ($row as $c => $value) {
                    $ref = chr(65 + $c).($r + 1);
                    $cells .= match (true) {
                        $value === null => '',
                        is_bool($value) => '<c r="'.$ref.'" t="b"><v>'.($value ? 1 : 0).'</v></c>',
                        is_float($value) => '<c r="'.$ref.'" t="n"><v>'.$value.'</v></c>',
                        default => '<c r="'.$ref.'" t="inlineStr"><is><t>'.e($value).'</t></is></c>',
                    };
                }

                $xmlRows .= '<row r="'.($r + 1).'">'.$cells.'</row>';
            }

            $zip->addFromString("xl/worksheets/sheet{$i}.xml", '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xmlRows.'</sheetData></worksheet>');
        }

        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
        $zip->close();

        return new UploadedFile($path, 'store-import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_an_uploaded_sheet_becomes_inactive_draft_products_with_their_variants(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->workbookTabs())])
            ->assertRedirect(route('admin.products'))
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Imported 2 draft products (inactive) with 3 variants'));

        $warmer = Product::where('title', 'Rechargeable Hand Warmer')->firstOrFail();

        $this->assertFalse($warmer->is_active);
        $this->assertSame('aliexpress', $warmer->source_vendor);
        $this->assertSame('https://www.aliexpress.us/item/3256810386402803.html', $warmer->source_url);
        $this->assertSame('68.99', $warmer->price);
        $this->assertSame('3256810386402803', $warmer->vendorProductCandidate->vendor_external_id);
        $this->assertSame('Winter Gear', $warmer->category->name);
        $this->assertFalse($warmer->category->is_active);
        $this->assertSame('Warmers', $warmer->subcategory->name);

        $black = ProductVariant::where('sku', 'SHB-1005010572717555-2')->firstOrFail();
        $this->assertSame($warmer->id, $black->product_id);
        $this->assertSame('12.25', $black->cost_price);
        $this->assertSame('53.99', $black->price);
        $this->assertSame('out_of_stock', $black->stock_status);
        $this->assertFalse($black->is_active);

        $desiccant = Product::where('title', 'Feeder Desiccant')->firstOrFail();
        $this->assertSame('99.00', $desiccant->compare_at_price);
        $this->assertNull($desiccant->category_id);
        $this->assertSame(1, $desiccant->variants()->count());

        $this->assertDatabaseHas('audit_logs', ['action' => 'Products Imported from Uploaded Sheet', 'user_id' => $this->admin->id]);
    }

    public function test_uploading_the_same_sheet_again_creates_nothing_new(): void
    {
        Category::create(['name' => 'Winter Gear', 'slug' => 'winter-gear', 'sort_order' => 1, 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->workbookTabs())]);

        $this->actingAs($this->admin)
            ->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->workbookTabs())])
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Imported 0 draft products (inactive) with 0 variants; 2 were already in the store'));

        $this->assertSame(2, Product::count());
        $this->assertSame(3, ProductVariant::count());
        $this->assertSame(1, Category::count());
    }

    /**
     * @return array<string, array<int, array<int, string|float|bool|null>>>
     */
    private function manualWorkbookTabs(string $title = 'Handmade Mug', string $sku = 'MUG-1'): array
    {
        return [
            'Products' => [
                ['ID', 'Title', 'Price', 'Source Vendor', 'Source URL'],
                ['m1', $title, 20.0, 'manual', null],
            ],
            'Variants' => [
                ['ID', 'Product ID', 'SKU', 'Option Label', 'Cost Price', 'Price'],
                [null, 'm1', $sku, 'Default', 5.0, 20.0],
            ],
        ];
    }

    public function test_uploading_the_same_manual_rows_again_creates_nothing_new(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs())]);

        $this->actingAs($this->admin)
            ->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs())])
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Imported 0 draft products (inactive) with 0 variants; 1 were already in the store'));

        $this->assertSame(1, Product::count());
        $this->assertSame(1, ProductVariant::count());
    }

    public function test_a_manual_row_matches_an_existing_product_by_title_ignoring_case(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('Handmade Mug', 'MUG-1'))]);

        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('HANDMADE MUG', 'MUG-OTHER'))]);

        $this->assertSame(1, Product::count());
    }

    public function test_a_manual_row_matches_an_existing_product_by_variant_sku(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('Handmade Mug', 'MUG-1'))]);

        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('Renamed Mug', 'MUG-1'))]);

        $this->assertSame(1, Product::count());
    }

    public function test_the_same_manual_title_twice_in_one_file_is_imported_once(): void
    {
        $tabs = $this->manualWorkbookTabs();
        $tabs['Products'][] = ['m2', 'Handmade Mug', 20.0, 'manual', null];

        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($tabs)]);

        $this->assertSame(1, Product::count());
    }

    public function test_a_manual_row_with_a_new_title_and_sku_is_imported(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('Handmade Mug', 'MUG-1'))]);

        $this->actingAs($this->admin)->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx($this->manualWorkbookTabs('Ceramic Bowl', 'BOWL-1'))]);

        $this->assertSame(2, Product::count());
    }

    public function test_a_file_without_a_products_tab_is_rejected_with_a_reason(): void
    {
        $this->actingAs($this->admin)
            ->from(route('admin.products'))
            ->post(route('admin.products.upload-sheet'), ['sheet_file' => $this->xlsx(['Sheet1' => [['Name', 'Link']]])])
            ->assertRedirect(route('admin.products'))
            ->assertSessionHasErrors(['sheet_file' => 'No "Products" tab with a "Title" column was found in that file. Use the same layout as the store\'s product sheet: a Products tab and a Variants tab.']);

        $this->assertSame(0, Product::count());
    }

    public function test_a_file_that_is_not_xlsx_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.products.upload-sheet'), ['sheet_file' => UploadedFile::fake()->createWithContent('products.csv', "Title\nThing")])
            ->assertSessionHasErrors(['sheet_file' => 'Upload an Excel workbook (.xlsx).']);
    }
}
