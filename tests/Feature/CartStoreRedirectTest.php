<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartStoreRedirectTest extends TestCase
{
    use RefreshDatabase;

    private function variant(): ProductVariant
    {
        $category = Category::create(['slug' => 'fashion', 'name' => 'Fashion']);
        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'Widget',
            'slug' => 'widget',
            'price' => 10.0,
            'images' => [],
            'is_active' => true,
        ]);

        return $product->variants()->create([
            'sku' => 'SHB-WIDGET', 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);
    }

    public function test_buy_now_redirects_straight_to_checkout(): void
    {
        $response = $this->post(route('cart.store'), [
            'product_variant_id' => $this->variant()->id,
            'redirect_to' => 'checkout',
        ]);

        $response->assertRedirect(route('checkout.show'));
    }

    public function test_regular_add_to_cart_redirects_back_instead_of_to_checkout(): void
    {
        $response = $this->from(route('home'))->post(route('cart.store'), [
            'product_variant_id' => $this->variant()->id,
        ]);

        $response->assertRedirect(route('home'));
    }
}
