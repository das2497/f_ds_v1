<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductListingFilterTest extends TestCase
{
    use RefreshDatabase;

    private ?Category $category = null;

    private function product(array $attributes): Product
    {
        $this->category ??= Category::create(['name' => 'Electronics', 'slug' => 'electronics']);

        return Product::create(array_merge([
            'category_id' => $this->category->id,
            'images' => [],
            'is_active' => true,
        ], $attributes));
    }

    public function test_price_range_filters_out_products_outside_the_range(): void
    {
        $cheap = $this->product(['title' => 'Cheap Widget', 'slug' => 'cheap-widget', 'price' => 10]);
        $mid = $this->product(['title' => 'Mid Widget', 'slug' => 'mid-widget', 'price' => 50]);
        $expensive = $this->product(['title' => 'Expensive Widget', 'slug' => 'expensive-widget', 'price' => 200]);

        $response = $this->get(route('products.index', ['min_price' => 20, 'max_price' => 100]));

        $response->assertOk();
        $response->assertSee($mid->title);
        $response->assertDontSee($cheap->title);
        $response->assertDontSee($expensive->title);
    }

    public function test_on_sale_filter_only_shows_discounted_products(): void
    {
        $onSale = $this->product(['title' => 'Discounted Widget', 'slug' => 'discounted-widget', 'price' => 10, 'compare_at_price' => 20]);
        $fullPrice = $this->product(['title' => 'Full Price Widget', 'slug' => 'full-price-widget', 'price' => 10]);

        $response = $this->get(route('products.index', ['on_sale' => 1]));

        $response->assertOk();
        $response->assertSee($onSale->title);
        $response->assertDontSee($fullPrice->title);
    }

    public function test_deals_link_only_shows_discounted_products(): void
    {
        $onSale = $this->product(['title' => 'Discounted Widget', 'slug' => 'discounted-widget', 'price' => 10, 'compare_at_price' => 20]);
        $fullPrice = $this->product(['title' => 'Full Price Widget', 'slug' => 'full-price-widget', 'price' => 10]);

        $response = $this->get(route('products.index', ['deals' => 1]));

        $response->assertOk();
        $response->assertSee($onSale->title);
        $response->assertDontSee($fullPrice->title);
    }

    public function test_in_stock_only_filter_excludes_products_with_no_available_variants(): void
    {
        $inStockProduct = $this->product(['title' => 'Available Widget', 'slug' => 'available-widget', 'price' => 10]);
        $inStockProduct->variants()->create([
            'sku' => 'SHB-A', 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $outOfStockProduct = $this->product(['title' => 'Sold Out Widget', 'slug' => 'sold-out-widget', 'price' => 10]);
        $outOfStockProduct->variants()->create([
            'sku' => 'SHB-B', 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'out_of_stock', 'is_active' => true,
        ]);

        $response = $this->get(route('products.index', ['in_stock' => 1]));

        $response->assertOk();
        $response->assertSee($inStockProduct->title);
        $response->assertDontSee($outOfStockProduct->title);
    }

    public function test_sort_by_price_ascending_orders_cheapest_first(): void
    {
        $this->product(['title' => 'Expensive Widget', 'slug' => 'expensive-widget', 'price' => 200]);
        $this->product(['title' => 'Cheap Widget', 'slug' => 'cheap-widget', 'price' => 10]);

        $response = $this->get(route('products.index', ['sort' => 'price_asc']));

        $response->assertOk();
        $content = $response->getContent();
        $this->assertTrue(strpos($content, 'Cheap Widget') < strpos($content, 'Expensive Widget'));
    }

    public function test_an_unknown_sort_value_falls_back_to_newest_instead_of_erroring(): void
    {
        $this->product(['title' => 'Some Widget', 'slug' => 'some-widget', 'price' => 10]);

        $response = $this->get(route('products.index', ['sort' => 'not-a-real-sort']));

        $response->assertOk();
    }

    public function test_trending_sort_ranks_recent_best_sellers_first_then_newest(): void
    {
        $bestSeller = $this->productCreatedDaysAgo('Best Seller Widget', 20);
        $newest = $this->productCreatedDaysAgo('Newest Widget', 1);
        $cancelledSale = $this->productCreatedDaysAgo('Cancelled Sale Widget', 5);
        $oldSale = $this->productCreatedDaysAgo('Old Sale Widget', 10);

        $this->sell($bestSeller, quantity: 3, status: 'paid', daysAgo: 2);
        $this->sell($cancelledSale, quantity: 10, status: 'cancelled', daysAgo: 2);
        $this->sell($oldSale, quantity: 20, status: 'paid', daysAgo: 45);

        $response = $this->get(route('products.index', ['sort' => 'trending']));

        $response->assertOk();
        $response->assertSeeInOrder([$bestSeller->title, $newest->title, $cancelledSale->title, $oldSale->title]);
    }

    private function productCreatedDaysAgo(string $title, int $daysAgo): Product
    {
        $product = $this->product(['title' => $title, 'slug' => str($title)->slug()->toString(), 'price' => 10]);
        $product->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $product;
    }

    private function sell(Product $product, int $quantity, string $status, int $daysAgo): void
    {
        $variant = $product->variants()->create([
            'sku' => 'SHB-'.$product->id, 'option_label' => 'Default', 'cost_price' => 5,
            'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $order = Order::create([
            'order_number' => 'SHB-'.random_int(10000, 99999),
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 10 * $quantity,
            'shipping_total' => 0,
            'tax_total' => 0,
            'total' => 10 * $quantity,
            'currency' => 'USD',
            'status' => $status,
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        $order->items()->create([
            'product_variant_id' => $variant->id,
            'product_title' => $product->title,
            'sku' => $variant->sku,
            'unit_price' => 10,
            'unit_cost' => 5,
            'quantity' => $quantity,
            'line_total' => 10 * $quantity,
        ]);
    }
}
