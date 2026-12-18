<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorOrder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductListPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    private function product(string $title, array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'source_vendor' => 'cj', 'title' => $title, 'slug' => 'p-'.uniqid(), 'price' => 15,
            'images' => ['https://example.com/a.png'], 'is_active' => true,
        ]);
        $product->variants()->create([
            'sku' => 'SKU-'.$title, 'option_label' => 'Default', 'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        return $product;
    }

    private function orderFor(Product $product): Order
    {
        $order = Order::create([
            'order_number' => 'SHB-'.random_int(10000, 99999), 'email' => 'c@example.com', 'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '500 Market Street', 'shipping_city' => 'San Francisco', 'shipping_state' => 'CA',
            'shipping_zip' => '94105', 'shipping_country' => 'US', 'shipping_method' => 'standard', 'subtotal' => 15,
            'shipping_total' => 5, 'tax_total' => 1, 'total' => 21, 'currency' => 'USD', 'status' => 'paid',
        ]);
        $order->items()->create([
            'product_variant_id' => $product->variants()->first()->id, 'product_title' => $product->title,
            'variant_option_label' => 'Default', 'sku' => 'X', 'source_vendor' => 'cj',
            'unit_price' => 15, 'unit_cost' => 5, 'quantity' => 1, 'line_total' => 15,
        ]);

        return $order;
    }

    /** @return array<int, string> */
    private function titles(array $query = []): array
    {
        return $this->get(route('admin.products', $query))->assertOk()
            ->viewData('products')->pluck('title')->all();
    }

    public function test_designs_the_sync_could_not_tell_apart_are_flagged_until_resolved(): void
    {
        $cups = $this->product('Cups', ['source_vendor' => 'aliexpress']);
        $this->product('Lamp');
        $order = $this->orderFor($cups);
        $order->items()->update(['source_vendor' => 'aliexpress']);
        $pages = [route('admin.products'), route('admin.products.edit', $cups), route('admin.orders.show', $order)];

        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertDontSee('bi-images"></i> Check', false);
        }

        $cups->variants()->toBase()->update(['design_uncertain_since' => now()]);

        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertSee('bi-images"></i> Check', false);
        }
        $this->assertSame(['Cups'], $this->titles(['issue' => 'check_design']));
    }

    public function test_the_list_can_be_filtered(): void
    {
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product('Mug', ['category_id' => $category->id, 'price' => 8]);
        $this->product('Lamp', ['source_vendor' => 'printful', 'price' => 120, 'is_active' => false]);

        $this->assertSame(['Mug'], $this->titles(['q' => 'mu']));
        $this->assertSame(['Lamp'], $this->titles(['q' => 'SKU-Lamp']));
        $this->assertSame(['Mug'], $this->titles(['status' => 'active']));
        $this->assertSame(['Lamp'], $this->titles(['status' => 'inactive']));
        $this->assertSame(['Lamp'], $this->titles(['origin' => 'printful']));
        $this->assertSame(['Mug'], $this->titles(['category' => $category->id]));
        $this->assertSame(['Lamp'], $this->titles(['price' => 'over100']));
        $this->assertSame([], $this->titles(['status' => 'active', 'price' => 'over100']));
        $this->assertCount(2, $this->titles(['status' => 'x', 'origin' => 'x', 'category' => '999', 'price' => 'x', 'issue' => 'x']));
    }

    public function test_products_with_missing_details_can_be_found(): void
    {
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product('Complete', ['category_id' => $category->id]);
        $this->product('No category');
        $this->product('Empty photos', ['category_id' => $category->id, 'images' => []]);
        $this->product('Null photos', ['category_id' => $category->id, 'images' => null]);
        $this->product('No variants', ['category_id' => $category->id])->variants()->update(['is_active' => false]);

        $this->assertSame(['No category'], $this->titles(['issue' => 'no_category']));
        $this->assertEqualsCanonicalizing(['Empty photos', 'Null photos'], $this->titles(['issue' => 'no_photos']));
        $this->assertSame(['No variants'], $this->titles(['issue' => 'no_variants']));
    }

    public function test_bulk_delete_removes_only_the_ticked_products_and_keeps_the_filters(): void
    {
        $ticked = $this->product('Ticked');
        $this->product('Not ticked');
        $list = route('admin.products', ['origin' => 'cj']);

        $this->from($list)->delete(route('admin.products.bulk-destroy'), ['ids' => [$ticked->id]])
            ->assertRedirect($list)
            ->assertSessionHas('status', '1 product deleted.');

        $this->assertSame(['Not ticked'], Product::pluck('title')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Product Deleted']);
    }

    public function test_bulk_delete_keeps_products_with_an_order_not_yet_sent_to_the_supplier(): void
    {
        $waiting = $this->product('Waiting');
        $this->orderFor($waiting);

        $sent = $this->product('Sent');
        $sentOrder = $this->orderFor($sent);
        VendorOrder::create(['order_id' => $sentOrder->id, 'vendor' => 'cj', 'internal_reference' => 'R1', 'status' => 'submitted'])
            ->items()->create(['order_item_id' => $sentOrder->items()->first()->id, 'quantity' => 1]);

        $this->delete(route('admin.products.bulk-destroy'), ['ids' => [$waiting->id, $sent->id]])
            ->assertSessionHas('status', '1 product deleted. 1 kept because it has an order not yet sent to the supplier.');

        $this->assertSame(['Waiting'], Product::pluck('title')->all());
    }

    public function test_bulk_delete_needs_a_selection_and_is_hidden_from_employees(): void
    {
        $product = $this->product('Mug');

        $this->get(route('admin.products'))->assertSee('plBulkForm');
        $this->delete(route('admin.products.bulk-destroy'))->assertSessionHasErrors('ids');

        $this->actingAs(User::factory()->create()->assignRole('employee'));
        $this->get(route('admin.products'))->assertOk()->assertDontSee('plBulkForm');
        $this->delete(route('admin.products.bulk-destroy'), ['ids' => [$product->id]])->assertForbidden();

        $this->assertSame(1, Product::count());
    }
}
