<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductDetailDesignTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $product = Product::create([
            'category_id' => $category->id,
            'title' => 'Bamboo Board',
            'slug' => 'bamboo-board',
            'source_vendor' => 'cj',
            'price' => 40,
            'images' => [],
            'is_active' => true,
            ...$attributes,
        ]);
        $product->variants()->create(['sku' => 'BOARD-1', 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    public function test_rating_summary_only_shows_when_the_product_has_reviews(): void
    {
        $product = $this->product();

        $this->get(route('products.show', $product))->assertOk()->assertDontSee('class="pdp-rating"', false);

        foreach ([5, 4] as $rating) {
            Review::create(['product_id' => $product->id, 'user_id' => User::factory()->create()->id, 'rating' => $rating, 'body' => 'Nice.']);
        }

        $this->get(route('products.show', $product))
            ->assertSee('class="pdp-rating"', false)
            ->assertSee('<strong>4.5/5</strong> from <strong>2</strong> reviews', false);
    }

    public function test_discounted_product_shows_the_saving(): void
    {
        $this->get(route('products.show', $this->product(['compare_at_price' => 50])))
            ->assertOk()
            ->assertSee('SAVE 20%');
    }

    public function test_return_badge_is_shown_for_returnable_products(): void
    {
        config(['store.return_window_days' => 30]);

        $this->get(route('products.show', $this->product()))
            ->assertSee('pdp-return-badge', false)
            ->assertSee('30-Day Returns');
    }

    public function test_made_to_order_products_state_they_are_not_returnable(): void
    {
        $this->get(route('products.show', $this->product(['source_vendor' => 'printful'])))
            ->assertDontSee('pdp-return-badge', false)
            ->assertDontSee('-Day Returns')
            ->assertSee('This item is made to order');
    }
}
