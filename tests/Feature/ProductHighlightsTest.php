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

class ProductHighlightsTest extends TestCase
{
    use RefreshDatabase;

    private const COPY = [
        'short_description' => "  A steady surface\n for daily chopping. ",
        'highlights' => ['Gentle on <b>knives</b>', '  ', ' Easy   to clean '],
    ];

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function category(): Category
    {
        return Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
    }

    private function product(): Product
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Bamboo Board',
            'slug' => 'bamboo-board',
            'price' => 40,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create(['sku' => 'BOARD-1', 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function updatePayload(Product $product, array $overrides): array
    {
        return [
            'title' => $product->title,
            'slug' => $product->slug,
            'category_id' => $product->category_id,
            'price' => 40,
            'is_active' => '1',
            ...$overrides,
        ];
    }

    private function assertCopySaved(Product $product): void
    {
        $this->assertSame('A steady surface for daily chopping.', $product->short_description);
        $this->assertSame(['Gentle on <b>knives</b>', 'Easy to clean'], $product->highlights);
    }

    public function test_edited_copy_is_saved_and_shown_escaped_on_the_product_page(): void
    {
        $product = $this->product();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.products.update', $product), $this->updatePayload($product, self::COPY))
            ->assertSessionHasNoErrors();

        $this->assertCopySaved($product->refresh());

        $this->actingAs($admin)->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('A steady surface for daily chopping.')
            ->assertSee('value="Easy to clean"', false);

        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('A steady surface for daily chopping.')
            ->assertSee('Gentle on <b>knives</b>')
            ->assertDontSee('Gentle on <b>knives</b>', false);
    }

    public function test_blank_copy_is_cleared_and_hidden_on_the_product_page(): void
    {
        $product = $this->product();
        $product->update(['short_description' => 'Old', 'highlights' => ['Old']]);

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->updatePayload($product, ['short_description' => '', 'highlights' => ['', '', '']]))
            ->assertSessionHasNoErrors();

        $this->assertNull($product->refresh()->short_description);
        $this->assertNull($product->highlights);

        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertDontSee('pdp-short-description', false)
            ->assertDontSee('pdp-highlights', false);
    }

    public function test_copy_over_the_limits_is_rejected(): void
    {
        $product = $this->product();

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->updatePayload($product, [
                'short_description' => str_repeat('a', 201),
                'highlights' => [str_repeat('a', 81)],
            ]))
            ->assertSessionHasErrors(['short_description', 'highlights.0']);
    }

    public function test_manual_create_form_saves_the_copy(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.products.create-manual'))
            ->assertOk()
            ->assertSee('name="highlights[2]"', false);

        $this->actingAs($admin)->post(route('admin.products.store-manual'), [
            'title' => 'Soy Candle',
            'category_id' => $this->category()->id,
            'price' => 24.99,
            'variants' => [['sku' => 'CANDLE-1', 'option_label' => 'Lavender', 'cost_price' => 6.50]],
            ...self::COPY,
        ])->assertRedirect(route('admin.products'));

        $this->assertCopySaved(Product::where('title', 'Soy Candle')->firstOrFail());
    }

    public function test_vendor_create_form_saves_the_copy(): void
    {
        $admin = $this->admin();
        $candidate = VendorProductCandidate::create([
            'vendor' => 'printful',
            'vendor_external_id' => '605',
            'raw_payload' => ['variants' => [
                ['vendor_sku' => '15524', 'option_label' => 'Black', 'color' => 'Black', 'cost_price' => 10.35],
            ]],
            'title' => 'Rubber Case',
            'base_cost' => 10.35,
            'variant_count' => 1,
            'status' => 'selected',
        ]);

        $this->actingAs($admin)->get(route('admin.products.create', $candidate))
            ->assertOk()
            ->assertSee('name="highlights[2]"', false);

        $this->actingAs($admin)->post(route('admin.products.store'), [
            'candidate_id' => $candidate->id,
            'title' => 'Rubber Case',
            'category_id' => $this->category()->id,
            'price' => 25.88,
            'variants' => [
                ['list' => '1', 'sku' => 'CASE-1', 'vendor_sku' => '15524', 'option_label' => 'Black', 'color' => 'Black', 'cost_price' => 10.35],
            ],
            ...self::COPY,
        ])->assertRedirect(route('admin.products'));

        $this->assertCopySaved(Product::where('title', 'Rubber Case')->firstOrFail());
    }
}
