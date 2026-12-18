<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomPrintControllerTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes): Product
    {
        return Product::create(array_merge([
            'source_vendor' => 'printful',
            'images' => [],
            'is_active' => true,
        ], $attributes));
    }

    public function test_the_custom_prints_tab_only_lists_customizable_products(): void
    {
        $customizable = $this->product(['title' => 'Design Your Tee', 'slug' => 'design-your-tee', 'price' => 20, 'is_customizable' => true]);
        $regular = $this->product(['title' => 'Plain Tee', 'slug' => 'plain-tee', 'price' => 20]);

        $response = $this->get(route('custom-prints.index'));

        $response->assertOk();
        $response->assertSee($customizable->title);
        $response->assertDontSee($regular->title);
    }

    public function test_the_main_catalog_never_lists_a_customizable_product(): void
    {
        $customizable = $this->product(['title' => 'Design Your Mug', 'slug' => 'design-your-mug', 'price' => 15, 'is_customizable' => true]);
        $regular = $this->product(['title' => 'Plain Mug', 'slug' => 'plain-mug', 'price' => 15]);

        $response = $this->get(route('products.index'));

        $response->assertOk();
        $response->assertSee($regular->title);
        $response->assertDontSee($customizable->title);
    }

    public function test_visiting_the_regular_product_page_for_a_customizable_product_redirects_to_its_custom_print_page(): void
    {
        $product = $this->product(['title' => 'Design Your Hoodie', 'slug' => 'design-your-hoodie', 'price' => 40, 'is_customizable' => true]);

        $response = $this->get(route('products.show', $product));

        $response->assertRedirect(route('custom-prints.show', $product));
    }

    public function test_the_custom_print_detail_page_renders_the_design_canvas(): void
    {
        $product = $this->product(['title' => 'Design Your Cap', 'slug' => 'design-your-cap', 'price' => 18, 'is_customizable' => true]);
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CAP-TEST-SKU',
            'option_label' => 'One Size',
            'cost_price' => 6,
            'price' => 18,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $response = $this->get(route('custom-prints.show', $product));

        $response->assertOk();
        $response->assertSee('js-customer-design-app', false);
        $response->assertSee(route('custom-prints.design-save', $product), false);
    }

    public function test_cart_store_rejects_design_data_for_a_non_customizable_product(): void
    {
        $product = $this->product(['title' => 'Plain Cap', 'slug' => 'plain-cap', 'price' => 18]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'PLAIN-CAP-SKU',
            'option_label' => 'One Size',
            'cost_price' => 6,
            'price' => 18,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $response = $this->post(route('cart.store'), [
            'product_variant_id' => $variant->id,
            'design_data' => json_encode(['front' => ['print_file_url' => '/storage/x.png', 'canvas_json' => [], 'width' => 100, 'height' => 100]]),
        ]);

        $response->assertStatus(422);
    }

    public function test_cart_store_accepts_design_data_for_a_customizable_product_as_its_own_line(): void
    {
        $product = $this->product(['title' => 'Custom Cap', 'slug' => 'custom-cap', 'price' => 18, 'is_customizable' => true]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CUSTOM-CAP-SKU',
            'option_label' => 'One Size',
            'cost_price' => 6,
            'price' => 18,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $designData = ['front' => ['print_file_url' => '/storage/x.png', 'canvas_json' => ['objects' => []], 'width' => 100, 'height' => 100]];

        // Two separate "Add to Cart" submissions for the exact same variant,
        // each with its own design — they must land as two distinct cart
        // lines, not be merged into one with an incremented quantity.
        $this->withCookie('cart_token', 'custom-cap-test-session')->post(route('cart.store'), [
            'product_variant_id' => $variant->id,
            'design_data' => json_encode($designData),
        ])->assertRedirect();

        $this->withCookie('cart_token', 'custom-cap-test-session')->post(route('cart.store'), [
            'product_variant_id' => $variant->id,
            'design_data' => json_encode($designData),
        ])->assertRedirect();

        $cart = Cart::first();
        $this->assertCount(2, $cart->items);
        $this->assertSame($designData, $cart->items->first()->design_data);
        $this->assertSame(1, $cart->items->first()->quantity);
    }

    public function test_show_lists_every_product_photo_in_the_gallery(): void
    {
        $product = $this->product([
            'title' => 'Custom Tee',
            'slug' => 'custom-tee-gallery',
            'price' => 18,
            'is_customizable' => true,
            'images' => ['https://cdn.example.com/front.jpg', 'https://cdn.example.com/back.jpg'],
        ]);

        $this->get(route('custom-prints.show', $product))
            ->assertOk()
            ->assertSee('data-image="https://cdn.example.com/front.jpg"', false)
            ->assertSee('data-image="https://cdn.example.com/back.jpg"', false)
            ->assertSee('data-gallery-step="1"', false)
            ->assertDontSee('pdp-return-badge', false);
    }
}
