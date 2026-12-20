<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductDetailSwatchTest extends TestCase
{
    use RefreshDatabase;

    private function category(): Category
    {
        return Category::create(['name' => 'Electronics', 'slug' => 'electronics']);
    }

    public function test_a_color_without_a_variant_image_renders_as_a_text_pill(): void
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Tough Case',
            'slug' => 'tough-case',
            'price' => 35.58,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-GLOSSY', 'option_label' => 'Glossy', 'color' => 'Glossy', 'size' => null,
            'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-RED', 'option_label' => 'Red', 'color' => 'Red', 'size' => null,
            'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // Neither variant has its own photo, so both fall back to a
        // readable text pill rather than a colored dot or a broken image.
        $response->assertSee('swatch-color--label', false);
        $response->assertSee('>Glossy<', false);
        $response->assertSee('>Red<', false);
    }

    public function test_a_color_with_a_variant_image_renders_as_an_image_swatch(): void
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Photographed Widget',
            'slug' => 'photographed-widget',
            'price' => 19.99,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-BLUE', 'option_label' => 'Blue', 'color' => 'Blue', 'size' => null,
            'image' => 'https://example.com/blue.jpg',
            'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // The color swatch is the variant's own photo, not a dot or a pill…
        $response->assertSee('swatch-color-image', false);
        $response->assertSee('src="https://example.com/blue.jpg"', false);
        // …and there is no picker for the size it doesn't have.
        $response->assertSee('Color: <span data-selected-color>Blue</span>', false);
        $response->assertDontSee('data-selected-size>', false);
    }

    public function test_the_selected_label_shows_the_variants_size_alongside_its_color(): void
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Rubber Case',
            'slug' => 'rubber-case',
            'price' => 25.88,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-BLACK-PRO', 'option_label' => 'Black / AirPods Pro', 'color' => 'Black', 'size' => 'AirPods Pro',
            'image' => 'https://example.com/black-pro.jpg',
            'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // Color and size are each shown, so the size picked is visible
        // up front.
        $response->assertSee('Color: <span data-selected-color>Black</span>', false);
        $response->assertSee('Size: <span data-selected-size>AirPods Pro</span>', false);
    }

    public function test_the_selected_label_uses_the_size_field_even_when_option_label_is_stale(): void
    {
        // Mirrors the admin "Edit Product" form, where color and size are
        // edited in their own columns but option_label (the "Variant"
        // column) isn't regenerated — it can be left holding just the
        // color after an admin sets/changes the size separately.
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Rug With Stale Label',
            'slug' => 'rug-stale-label',
            'price' => 76.43,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-0000152', 'option_label' => 'Blue', 'color' => 'Blue', 'size' => '10*30 cm',
            'image' => 'https://example.com/blue.jpg',
            'cost_price' => 69.48, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // The size is read from its own field, so it is shown even though
        // option_label itself never caught up.
        $response->assertSee('Color: <span data-selected-color>Blue</span>', false);
        $response->assertSee('Size: <span data-selected-size>10*30 cm</span>', false);
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     */
    private function productWithVariants(array $variants): Product
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Rug',
            'slug' => 'rug',
            'price' => 51.96,
            'images' => [],
            'is_active' => true,
        ]);

        foreach ($variants as $index => $variant) {
            $product->variants()->create([
                'sku' => 'SHB-RUG-'.$index, 'option_label' => 'Rug', 'cost_price' => 5,
                'stock_status' => 'in_stock', 'is_active' => true, ...$variant,
            ]);
        }

        return $product;
    }

    public function test_color_and_size_get_separate_pickers_without_repeating_a_color(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Grey', 'size' => 'Small', 'image' => 'https://example.com/grey.jpg'],
            ['color' => 'Black', 'size' => 'Small', 'image' => 'https://example.com/black.jpg'],
            ['color' => 'Grey', 'size' => 'Large'],
        ]);

        $response = $this->get(route('products.show', $product))->assertOk();
        $html = $response->getContent();

        $this->assertSame(1, substr_count($html, 'data-color-key="grey"'));
        $this->assertSame(1, substr_count($html, 'data-color-key="black"'));
        $this->assertSame(1, substr_count($html, 'data-size-key="small"'));
        $this->assertSame(1, substr_count($html, 'data-size-key="large"'));
        $response->assertSee('Color: <span data-selected-color>Grey</span>', false)
            ->assertSee('Size: <span data-selected-size>Select a size</span>', false)
            ->assertSee('src="https://example.com/grey.jpg"', false);
    }

    public function test_sizes_are_listed_in_wearing_order_and_numbers_sort_naturally(): void
    {
        $product = $this->productWithVariants(array_map(
            fn (string $size) => ['color' => 'Black', 'size' => $size],
            ['XL', '11', 'M', 'S', '9', 'L'],
        ));

        $this->get(route('products.show', $product))->assertSeeInOrder([
            'data-size-key="s"', 'data-size-key="m"', 'data-size-key="l"', 'data-size-key="xl"', 'data-size-key="9"', 'data-size-key="11"',
        ], false);
    }

    public function test_the_separate_pickers_start_on_the_in_stock_variant(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Grey', 'size' => 'Small', 'stock_status' => 'out_of_stock'],
            ['color' => 'Black', 'size' => 'Large'],
        ]);

        $this->get(route('products.show', $product))
            ->assertSee('Color: <span data-selected-color>Black</span>', false)
            ->assertSee('Size: <span data-selected-size>Select a size</span>', false)
            ->assertSee('aria-label="Color: Grey (sold out)"', false);
    }

    public function test_no_variant_is_preselected_when_there_are_several_sizes(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Grey', 'size' => '3XL', 'price' => 20],
            ['color' => 'Grey', 'size' => 'S', 'price' => 15],
            ['color' => 'Black', 'size' => 'S', 'price' => 9],
        ]);

        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('id="selectedVariantId" value=""', false)
            ->assertSee('<span data-buy-prompt >Select a size</span>', false)
            ->assertSee('</span>From $15.00', false);

        $this->post(route('cart.store'), ['product_variant_id' => ''])
            ->assertSessionHasErrors(['product_variant_id' => 'Please choose an option before adding this item to your cart.']);
    }

    public function test_a_lone_size_is_preselected(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Grey', 'size' => 'Adjustable'],
            ['color' => 'Black', 'size' => 'Adjustable'],
        ]);

        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('Size: <span data-selected-size>Adjustable</span>', false)
            ->assertSee('id="selectedVariantId" value="'.$product->variants()->first()->id.'"', false);
    }

    public function test_different_spellings_of_a_size_share_one_button(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Pink', 'size' => 'XXL'],
            ['color' => 'Emerald', 'size' => '2XL'],
            ['color' => 'Pink', 'size' => '35.'],
            ['color' => 'Emerald', 'size' => '35'],
        ]);

        $html = $this->get(route('products.show', $product))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-size-key="'));
        $this->assertStringContainsString('data-size-key="2xl"', $html);
        $this->assertStringContainsString('data-size-key="35"', $html);
    }

    public function test_size_spellings_are_kept_when_one_color_sells_both(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'Yellow', 'size' => 'XXXL'],
            ['color' => 'Yellow', 'size' => '3XL'],
        ]);

        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('data-size-key="xxxl"', false)
            ->assertSee('data-size-key="3xl"', false)
            ->assertDontSee('data-color-key="yellow#2"', false);
    }

    public function test_one_option_per_variant_is_offered_when_color_and_size_cannot_identify_a_variant(): void
    {
        $missingSize = $this->productWithVariants([
            ['color' => 'Grey', 'size' => 'Small', 'image' => 'https://example.com/rug-grey.jpg'],
            ['color' => 'Grey', 'size' => null],
        ]);

        $response = $this->get(route('products.show', $missingSize))->assertOk();

        $response->assertDontSee('data-size-key="', false)
            ->assertSee('Option: <span data-selected-color>Grey / Small</span>', false)
            ->assertSee('data-color-key="grey / small"', false)
            ->assertSee('data-color-key="grey"', false);

        // Same color and size, told apart only by a third option.
        $missingSize->variants()->update(['size' => 'Small']);
        $missingSize->variants()->first()->update(['option_label' => 'Grey / Small / Wool']);

        $this->get(route('products.show', $missingSize))->assertDontSee('data-size-key="', false);
    }

    public function test_a_blank_size_is_read_from_the_variant_name_for_the_size_picker(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'paper cups', 'size' => null, 'option_label' => 'paper cups / 10pcs (Capacity: 10pcs: 10pcs)'],
            ['color' => 'paper cups', 'size' => null, 'option_label' => 'paper cups / 30pcs (Capacity: 10pcs: 30pcs)'],
        ]);

        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('data-size-key="10pcs"', false)
            ->assertSee('data-size-key="30pcs"', false);

        $product->variants()->first()->update(['option_label' => 'paper cups / China (Ships From: China)']);

        $this->get(route('products.show', $product))->assertOk()->assertDontSee('data-size-key="', false);
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     * @param  list<string>  $visible
     */
    #[DataProvider('variantShapes')]
    public function test_the_pickers_follow_how_the_vendor_filled_in_the_variants(array $variants, array $visible, ?string $hiddenAxis): void
    {
        $response = $this->get(route('products.show', $this->productWithVariants($variants)))->assertOk();

        foreach ($visible as $html) {
            $response->assertSee($html, false);
        }

        if ($hiddenAxis) {
            $response->assertDontSee("data-{$hiddenAxis}-key=\"", false);
        }
    }

    /**
     * @return array<string, array{list<array<string, mixed>>, list<string>, ?string}>
     */
    public static function variantShapes(): array
    {
        return [
            'sizes typed into the color field' => [
                [['color' => '24 inch', 'option_label' => '24 inch'], ['color' => '18 inch', 'option_label' => '18 inch']],
                ['Size: <span data-selected-size>Select a size</span>', 'data-size-key="24 inch"', 'data-size-key="18 inch"'], 'color',
            ],
            'size only' => [
                [['size' => '80X120Cm', 'option_label' => '80X120Cm'], ['size' => '100X160Cm', 'option_label' => '100X160Cm']],
                ['Size: <span data-selected-size>Select a size</span>', 'data-size-key="80x120cm"'], 'color',
            ],
            'nothing to name the variants by' => [
                [['option_label' => 'Variant', 'image' => 'https://example.com/a.jpg'], ['option_label' => 'Variant', 'image' => 'https://example.com/a.jpg']],
                ['Option: <span data-selected-color>1</span>', 'data-color-key="2"'], 'size',
            ],
            'names that repeat the product title' => [
                [['option_label' => 'Rug Round'], ['option_label' => 'Rug Square']],
                ['Style: <span data-selected-color>Round</span>'], 'size',
            ],
            'the vendor option title is kept' => [
                [['color' => 'Red', 'option_label' => 'Red / 10pcs (Capacity: 10pcs: 10pcs)'], ['color' => 'Red', 'option_label' => 'Red / 30pcs (Capacity: 10pcs: 30pcs)']],
                ['Capacity: <span data-selected-size>Select a capacity</span>'], null,
            ],
            'the same size twice without a color' => [
                [['size' => 'S', 'option_label' => 'Variant'], ['size' => 'S', 'option_label' => 'Variant']],
                ['data-color-key="s"', 'data-color-key="s#2"'], 'size',
            ],
        ];
    }

    public function test_a_single_unnamed_variant_shows_no_picker(): void
    {
        $this->get(route('products.show', $this->productWithVariants([['option_label' => 'Default']])))
            ->assertOk()
            ->assertDontSee('data-swatch-group=', false);
    }

    public function test_designs_sharing_a_color_name_each_get_a_swatch_beside_the_size_picker(): void
    {
        $product = $this->productWithVariants([
            ['color' => 'paper cups', 'size' => '10pcs', 'option_label' => 'paper cups / 10pcs (Capacity: 10pcs: 10pcs)', 'image' => 'https://example.com/a.jpg'],
            ['color' => 'paper cups', 'size' => '30pcs', 'option_label' => 'paper cups / 30pcs (Capacity: 10pcs: 30pcs)', 'image' => 'https://example.com/a.jpg'],
            ['color' => 'paper cups', 'size' => '10pcs', 'option_label' => 'paper cups / 10pcs (Capacity: 100Pcs: 10pcs)', 'image' => 'https://example.com/b.jpg'],
            ['color' => 'paper cups', 'size' => '30pcs', 'option_label' => 'paper cups / 30pcs (Capacity: 100Pcs: 30pcs)', 'image' => 'https://example.com/b.jpg'],
        ]);

        $html = $this->get(route('products.show', $product))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-color-key="paper cups"'));
        $this->assertSame(1, substr_count($html, 'data-color-key="paper cups#2"'));
        $this->assertSame(2, substr_count($html, 'data-size-key="'));
    }

    public function test_variants_without_a_color_still_show_a_picker_using_their_name(): void
    {
        // Mirrors a bedding set whose variants only differ by pattern name
        // and size — color is left blank in the admin, which used to hide
        // the picker entirely because the grid only included variants with
        // a color set.
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Bedding Set',
            'slug' => 'bedding-set',
            'price' => 120.00,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-0000448', 'option_label' => 'Flower', 'color' => null, 'size' => '68x88in',
            'cost_price' => 60, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-0000449', 'option_label' => 'Blosso', 'color' => null, 'size' => '68x88in',
            'cost_price' => 60, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // The picker renders at all, and each pill shows the variant's name
        // rather than being skipped for lacking a color.
        $response->assertSee('data-color-key="flower"', false);
        $response->assertSee('data-color-key="blosso"', false);
        $response->assertSee('Style: <span data-selected-color>Flower</span>', false);
        $response->assertSee('Size: <span data-selected-size>68x88in</span>', false);
    }

    public function test_the_default_selected_swatch_matches_the_in_stock_variant_even_when_its_not_first(): void
    {
        $product = Product::create([
            'category_id' => $this->category()->id,
            'title' => 'Multi Color Widget',
            'slug' => 'multi-color-widget',
            'price' => 10,
            'images' => [],
            'is_active' => true,
        ]);
        // First-created variant is OUT of stock — the old code picked this
        // as the default-active swatch regardless, which could leave "Add
        // to Cart" disabled on page load even though Blue is available.
        $outOfStock = $product->variants()->create([
            'sku' => 'SHB-RED', 'option_label' => 'Red', 'color' => 'Red', 'size' => null,
            'cost_price' => 5, 'stock_status' => 'out_of_stock', 'is_active' => true,
        ]);
        $inStock = $product->variants()->create([
            'sku' => 'SHB-BLUE', 'option_label' => 'Blue', 'color' => 'Blue', 'size' => null,
            'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk();
        // Scoped to the hidden variant-id input specifically — a bare
        // value="N" search would also match the unrelated quantity input,
        // which always renders value="1".
        $response->assertSee('id="selectedVariantId" value="'.$inStock->id.'"', false);
        $response->assertDontSee('id="selectedVariantId" value="'.$outOfStock->id.'"', false);
    }
}
