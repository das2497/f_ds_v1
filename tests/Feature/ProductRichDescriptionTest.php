<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductRichDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private const RICH_DESCRIPTION = '<h3>Specs</h3><table><tbody><tr><th>Color</th><td>Black &amp; white</td></tr></tbody></table><p><img src="/storage/products/descriptions/a.webp" alt="Outlet" class="rte-img-left rte-w-50"></p>';

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function product(?string $description = null): Product
    {
        $category = Category::create(['name' => 'Home & Living', 'slug' => 'home-living']);

        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'GFCI Outlet',
            'slug' => 'gfci-outlet',
            'description' => $description,
            'price' => 16.38,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create(['sku' => 'GFCI-1', 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    public function test_images_and_tables_survive_saving_and_show_on_the_product_page(): void
    {
        $product = $this->product();

        $this->actingAs($this->admin())->put(route('admin.products.update', $product), [
            'title' => $product->title,
            'slug' => $product->slug,
            'description' => self::RICH_DESCRIPTION.'<script>alert(1)</script>',
            'category_id' => $product->category_id,
            'price' => 16.38,
            'is_active' => '1',
        ])->assertSessionHasNoErrors();

        $this->get(route('products.show', $product->refresh()))
            ->assertOk()
            ->assertSee('<th>Color</th>', false)
            ->assertSee('class="rte-img-left rte-w-50"', false)
            ->assertDontSee('alert(1)', false)
            ->assertSee('<meta name="description" content="Specs Color Black &amp; white">', false);
    }

    public function test_an_admin_can_upload_a_description_image(): void
    {
        Storage::fake('public');

        $url = $this->actingAs($this->admin())
            ->postJson(route('admin.products.description-images'), ['image' => UploadedFile::fake()->image('photo.jpg')])
            ->assertOk()
            ->json('url');

        $this->assertStringStartsWith('/storage/products/descriptions/', $url);
        Storage::disk('public')->assertExists(substr($url, strlen('/storage/')));
    }

    public function test_description_image_upload_rejects_other_files_and_customers(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.products.description-images'), ['image' => UploadedFile::fake()->create('evil.svg', 5, 'image/svg+xml')])
            ->assertJsonValidationErrors('image');

        $this->actingAs(User::factory()->create())
            ->postJson(route('admin.products.description-images'), ['image' => UploadedFile::fake()->image('photo.jpg')])
            ->assertForbidden();
    }

    public function test_a_sheet_edit_to_another_column_keeps_the_formatted_description(): void
    {
        config(['services.google_sheets.sync_token' => 'test-sheet-token']);
        $product = $this->product(self::RICH_DESCRIPTION);

        $edit = fn (string $description) => $this->postJson('/api/sheet-sync/webhook', [
            'sheet' => 'Products',
            'id' => $product->id,
            'values' => ['Title' => 'New title', 'Description' => $description, 'Price' => '20', 'Active' => 'TRUE'],
        ], ['Authorization' => 'Bearer test-sheet-token'])->assertOk();

        $edit(trim(strip_tags(self::RICH_DESCRIPTION)));
        $this->assertSame('New title', $product->refresh()->title);
        $this->assertSame(self::RICH_DESCRIPTION, $product->description);

        $edit('Rewritten in the sheet');
        $this->assertSame('Rewritten in the sheet', $product->refresh()->description);
    }
}
