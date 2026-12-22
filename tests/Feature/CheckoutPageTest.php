<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutPageTest extends TestCase
{
    use RefreshDatabase;

    private function signedInWithCart(): void
    {
        $category = Category::create(['name' => 'Electronics', 'slug' => 'electronics']);
        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'Checkout Widget',
            'slug' => 'checkout-widget',
            'price' => 10,
            'compare_at_price' => 15,
            'images' => [],
            'is_active' => true,
        ]);
        $variant = $product->variants()->create([
            'sku' => 'SHB-CW', 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $user = User::factory()->create();
        Cart::create(['user_id' => $user->id])->items()->create(['product_variant_id' => $variant->id, 'quantity' => 2]);
        $this->actingAs($user);
    }

    public function test_checkout_shows_the_items_savings_and_full_state_names(): void
    {
        $this->signedInWithCart();

        $response = $this->get(route('checkout.show'));

        $response->assertOk();
        $response->assertSee('Checkout Widget');
        $response->assertSee('You save');
        $response->assertSee('<option value="CA" >California</option>', false);
        $response->assertSee('Continue to Payment');
    }

    public function test_checkout_progress_marks_the_cart_step_complete(): void
    {
        $this->signedInWithCart();

        $response = $this->get(route('checkout.show'));

        $response->assertSee('<li class="checkout-steps__item  is-complete "', false);
        $response->assertSee('href="'.route('cart.index').'" class="checkout-steps__label">Cart</a>', false);
    }
}
