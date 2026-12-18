<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductSlugEditTest extends TestCase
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

    private function product(string $slug = 'gfci-outlet', bool $customizable = false): Product
    {
        $category = Category::firstOrCreate(['slug' => 'home-living'], ['name' => 'Home & Living']);

        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'GFCI Outlet',
            'slug' => $slug,
            'source_vendor' => $customizable ? 'printful' : null,
            'price' => 16.38,
            'images' => [],
            'is_active' => true,
            'is_customizable' => $customizable,
        ]);
        $product->variants()->create(['sku' => "SKU-{$slug}", 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    private function saveSlug(Product $product, ?string $slug): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.products.update', $product), [
            'title' => $product->title,
            'slug' => $slug,
            'category_id' => $product->category_id,
            'price' => 16.38,
            'is_active' => '1',
        ]);
    }

    public function test_changing_the_slug_redirects_the_old_url_permanently(): void
    {
        $product = $this->product();

        $this->saveSlug($product, ' 20 Amp GFCI Outlet ')
            ->assertSessionHasNoErrors()
            ->assertRedirect(url('/admin/products/20-amp-gfci-outlet/edit'));

        $this->assertSame('20-amp-gfci-outlet', $product->refresh()->slug);

        $this->get('/products/gfci-outlet?utm_source=google')
            ->assertStatus(301)
            ->assertRedirect(url('/products/20-amp-gfci-outlet?utm_source=google'));
        $this->get('/products/20-amp-gfci-outlet')->assertOk();
        $this->get('/products/never-existed')->assertNotFound();
    }

    public function test_every_earlier_slug_goes_straight_to_the_current_one(): void
    {
        $product = $this->product('first');
        $this->saveSlug($product, 'second');
        $this->saveSlug($product->refresh(), 'third');

        $this->get('/products/first')->assertStatus(301)->assertRedirect(url('/products/third'));
        $this->get('/products/second')->assertStatus(301)->assertRedirect(url('/products/third'));
    }

    public function test_a_product_can_go_back_to_its_earlier_slug(): void
    {
        $product = $this->product('first');
        $this->saveSlug($product, 'second');
        $this->saveSlug($product->refresh(), 'first')->assertSessionHasNoErrors();

        $this->get('/products/first')->assertOk();
        $this->get('/products/second')->assertStatus(301)->assertRedirect(url('/products/first'));
    }

    public function test_old_custom_print_urls_redirect_too(): void
    {
        $product = $this->product('custom-mug', customizable: true);
        $product->update(['slug' => 'photo-mug']);

        $this->get('/custom-prints/custom-mug')->assertStatus(301)->assertRedirect(url('/custom-prints/photo-mug'));
    }

    public function test_slugs_in_use_or_redirecting_to_another_product_are_rejected(): void
    {
        $other = $this->product('old-name');
        $other->update(['slug' => 'new-name']);
        $product = $this->product();

        foreach (['new-name', 'old-name', 'create', '!!!'] as $slug) {
            $this->saveSlug($product, $slug)->assertSessionHasErrors('slug');
        }

        $this->assertSame('gfci-outlet', $product->refresh()->slug);
    }

    public function test_blank_slug_keeps_the_current_one(): void
    {
        $product = $this->product();

        $this->saveSlug($product, '')->assertSessionHasNoErrors();

        $this->assertSame('gfci-outlet', $product->refresh()->slug);
        $this->assertDatabaseCount('product_slug_redirects', 0);
    }

    public function test_create_uses_the_typed_slug_or_makes_one_that_avoids_old_urls(): void
    {
        $this->product('candle')->update(['slug' => 'soy-candle']);
        $payload = [
            'title' => 'Candle',
            'category_id' => Category::firstOrFail()->id,
            'price' => 24.99,
        ];

        $this->actingAs($this->admin)->get(route('admin.products.create-manual'))->assertOk()->assertSee('name="slug"', false);

        $this->post(route('admin.products.store-manual'), $payload + [
            'slug' => 'Lavender Candle',
            'variants' => [['sku' => 'C-1', 'option_label' => 'Lavender', 'cost_price' => 6.50]],
        ])->assertSessionHasNoErrors();
        $this->post(route('admin.products.store-manual'), $payload + [
            'variants' => [['sku' => 'C-2', 'option_label' => 'Rose', 'cost_price' => 6.50]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['lavender-candle', 'candle-2'], Product::where('title', 'Candle')->orderBy('id')->pluck('slug')->all());
    }
}
