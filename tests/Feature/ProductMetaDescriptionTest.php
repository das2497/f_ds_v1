<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductMetaDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function product(): Product
    {
        $category = Category::create(['name' => 'Home & Living', 'slug' => 'home-living']);

        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'GFCI Outlet',
            'slug' => 'gfci-outlet',
            'description' => '<p>Long shop description about the outlet.</p>',
            'price' => 16.38,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create(['sku' => 'GFCI-1', 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function updatePayload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'title' => $product->title,
            'description' => $product->description,
            'category_id' => $product->category_id,
            'price' => 16.38,
            'is_active' => '1',
        ], $overrides);
    }

    public function test_admin_can_set_meta_description_and_it_is_used_on_the_product_page(): void
    {
        $product = $this->product();

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->updatePayload($product, [
                'meta_description' => "  Tamper-resistant 20A GFCI outlet.\n Ships fast.  ",
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('Tamper-resistant 20A GFCI outlet. Ships fast.', $product->refresh()->meta_description);

        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('<meta name="description" content="Tamper-resistant 20A GFCI outlet. Ships fast.">', false);
    }

    public function test_blank_meta_description_falls_back_to_shop_description(): void
    {
        $product = $this->product();
        $product->update(['meta_description' => 'Old meta']);

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->updatePayload($product, ['meta_description' => '']))
            ->assertRedirect();

        $this->assertNull($product->refresh()->meta_description);

        $this->get(route('products.show', $product))
            ->assertSee('<meta name="description" content="Long shop description about the outlet.">', false);
    }

    public function test_meta_description_longer_than_320_characters_is_rejected(): void
    {
        $product = $this->product();

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->updatePayload($product, ['meta_description' => str_repeat('a', 321)]))
            ->assertSessionHasErrors('meta_description');
    }

    public function test_manual_create_page_shows_meta_description_field_and_saves_it(): void
    {
        Storage::fake('public');

        $admin = $this->admin();
        $category = Category::create(['name' => 'Home & Living', 'slug' => 'home-living']);

        $this->actingAs($admin)->get(route('admin.products.create-manual'))
            ->assertOk()
            ->assertSee('name="meta_description"', false);

        $this->actingAs($admin)->post(route('admin.products.store-manual'), [
            'title' => 'Hand-Poured Soy Candle',
            'description' => 'A lovely candle.',
            'meta_description' => "  Lavender soy candle,\n hand-poured.  ",
            'category_id' => $category->id,
            'price' => 24.99,
            'variants' => [
                ['sku' => 'SHB-CANDLE-1', 'option_label' => 'Lavender', 'cost_price' => 6.50],
            ],
        ])->assertRedirect(route('admin.products'));

        $this->assertSame('Lavender soy candle, hand-poured.', Product::where('title', 'Hand-Poured Soy Candle')->firstOrFail()->meta_description);
    }

    public function test_vendor_create_page_shows_meta_description_field_and_saves_it(): void
    {
        $admin = $this->admin();
        $category = Category::create(['name' => 'Home & Living', 'slug' => 'home-living']);
        $candidate = VendorProductCandidate::create([
            'vendor' => 'printful',
            'vendor_external_id' => '605',
            'raw_payload' => ['variants' => [
                ['vendor_sku' => '15524', 'option_label' => 'Black', 'color' => 'Black', 'cost_price' => 10.35],
            ]],
            'title' => 'Rubber Case for AirPods',
            'base_cost' => 10.35,
            'variant_count' => 1,
            'status' => 'selected',
        ]);

        $this->actingAs($admin)->get(route('admin.products.create', $candidate))
            ->assertOk()
            ->assertSee('name="meta_description"', false);

        $this->actingAs($admin)->post(route('admin.products.store'), [
            'candidate_id' => $candidate->id,
            'title' => 'Rubber Case for AirPods',
            'meta_description' => 'Soft rubber AirPods case.',
            'category_id' => $category->id,
            'price' => 25.88,
            'variants' => [
                ['list' => '1', 'sku' => 'SHB-CASE-1', 'vendor_sku' => '15524', 'option_label' => 'Black', 'color' => 'Black', 'cost_price' => 10.35],
            ],
        ])->assertRedirect(route('admin.products'));

        $this->assertSame('Soft rubber AirPods case.', Product::where('title', 'Rubber Case for AirPods')->firstOrFail()->meta_description);
    }
}
