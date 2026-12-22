<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartPageTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $title, float $price, ?float $compareAt = null): Product
    {
        $category = Category::firstOrCreate(['slug' => 'electronics'], ['name' => 'Electronics']);

        $product = Product::create([
            'category_id' => $category->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'price' => $price,
            'compare_at_price' => $compareAt,
            'images' => [],
            'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SHB-'.$product->id, 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        return $product;
    }

    private function cartWith(Product $product, int $quantity): Cart
    {
        $user = User::factory()->create();
        $cart = Cart::create(['user_id' => $user->id]);
        $cart->items()->create(['product_variant_id' => $product->variants->first()->id, 'quantity' => $quantity]);
        $this->actingAs($user);

        return $cart;
    }

    public function test_cart_shows_the_savings_from_discounted_items(): void
    {
        $this->cartWith($this->product('Discounted Widget', 10, 15), 2);

        $response = $this->get(route('cart.index'));

        $response->assertOk();
        $response->assertSee('(2 items)', false);
        $response->assertSee('<span id="cartSavings">10.00</span>', false);
    }

    public function test_updating_quantity_returns_the_new_savings(): void
    {
        $cart = $this->cartWith($this->product('Discounted Widget', 10, 15), 1);

        $response = $this->putJson(route('cart.update', $cart->items->first()), ['quantity' => 3]);

        $response->assertOk();
        $response->assertJson(['subtotal' => '30.00', 'savings' => '15.00']);
    }

    public function test_recommendations_skip_products_already_in_the_cart(): void
    {
        $inCart = $this->product('Widget In Cart', 10);
        $other = $this->product('Other Widget', 12);
        $this->cartWith($inCart, 1);

        $response = $this->get(route('cart.index'));

        $response->assertOk();
        $response->assertSee('You might also like');
        $response->assertViewHas('recommendedProducts', fn ($products) => $products->contains($other) && ! $products->contains($inCart));
    }
}
