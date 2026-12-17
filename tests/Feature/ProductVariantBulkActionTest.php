<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductVariantBulkActionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function product(bool $isActive = true): Product
    {
        $category = Category::create(['name' => 'Apparel', 'slug' => 'apparel']);

        return Product::create([
            'category_id' => $category->id,
            'title' => 'Fleece Jacket',
            'slug' => 'fleece-jacket',
            'price' => 43.66,
            'images' => [],
            'is_active' => $isActive,
        ]);
    }

    private function variant(Product $product, string $size, bool $isActive = true): ProductVariant
    {
        return $product->variants()->create([
            'sku' => "SHB-JACKET-{$size}",
            'option_label' => "Black / {$size}",
            'color' => 'Black',
            'size' => $size,
            'cost_price' => 39.69,
            'stock_status' => 'in_stock',
            'is_active' => $isActive,
        ]);
    }

    public function test_an_admin_can_mark_selected_variants_inactive(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $medium = $this->variant($product, 'M');
        $large = $this->variant($product, 'L');

        $response = $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'deactivate',
            'variant_ids' => [$small->id, $medium->id],
        ]);

        $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', '2 variants marked inactive.');
        $this->assertFalse($small->fresh()->is_active);
        $this->assertFalse($medium->fresh()->is_active);
        $this->assertTrue($large->fresh()->is_active);
    }

    public function test_an_admin_can_mark_selected_variants_active(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S', isActive: false);
        $medium = $this->variant($product, 'M', isActive: false);

        $response = $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'activate',
            'variant_ids' => [$small->id, $medium->id],
        ]);

        $response->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($small->fresh()->is_active);
        $this->assertTrue($medium->fresh()->is_active);
    }

    public function test_deactivating_every_active_variant_of_an_active_product_is_rejected(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $medium = $this->variant($product, 'M');

        $response = $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'deactivate',
            'variant_ids' => [$small->id, $medium->id],
        ]);

        $response->assertSessionHasErrors('variants');
        $this->assertTrue($small->fresh()->is_active);
        $this->assertTrue($medium->fresh()->is_active);
    }

    public function test_every_variant_of_a_draft_product_can_be_deactivated(): void
    {
        $product = $this->product(isActive: false);
        $small = $this->variant($product, 'S');

        $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'deactivate',
            'variant_ids' => [$small->id],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($small->fresh()->is_active);
    }

    public function test_an_admin_can_delete_selected_variants(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $medium = $this->variant($product, 'M');
        $large = $this->variant($product, 'L');

        $response = $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'delete',
            'variant_ids' => [$small->id, $medium->id],
        ]);

        $response->assertRedirect()->assertSessionHas('status', '2 variants deleted.');
        $this->assertDatabaseMissing('product_variants', ['id' => $small->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $medium->id]);
        $this->assertDatabaseHas('product_variants', ['id' => $large->id]);
    }

    public function test_deleting_every_variant_is_rejected(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $medium = $this->variant($product, 'M');

        $response = $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'delete',
            'variant_ids' => [$small->id, $medium->id],
        ]);

        $response->assertSessionHasErrors('variants');
        $this->assertSame(2, $product->variants()->count());
    }

    public function test_deleting_a_variant_on_an_order_keeps_the_order_item_like_a_single_delete(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $this->variant($product, 'M');

        $order = Order::create([
            'order_number' => 'SHB-10001',
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 43.66,
            'shipping_total' => 0,
            'tax_total' => 0,
            'total' => 43.66,
            'currency' => 'USD',
            'status' => 'delivered',
        ]);
        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'product_variant_id' => $small->id,
            'product_title' => $product->title,
            'sku' => $small->sku,
            'unit_price' => 43.66,
            'unit_cost' => 39.69,
            'quantity' => 1,
            'line_total' => 43.66,
        ]);

        $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'delete',
            'variant_ids' => [$small->id],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('product_variants', ['id' => $small->id]);
        $this->assertNull($orderItem->fresh()->product_variant_id);
    }

    public function test_variants_of_another_product_are_left_alone(): void
    {
        $product = $this->product();
        $this->variant($product, 'S');
        $this->variant($product, 'M');
        $other = Product::create([
            'category_id' => $product->category_id,
            'title' => 'Wool Hat',
            'slug' => 'wool-hat',
            'price' => 12,
            'images' => [],
            'is_active' => true,
        ]);
        $otherVariant = $other->variants()->create([
            'sku' => 'SHB-HAT-1', 'option_label' => 'One size', 'cost_price' => 5, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.products.variants.bulk', $product), [
            'action' => 'delete',
            'variant_ids' => [$otherVariant->id],
        ])->assertSessionHasErrors('variants');

        $this->assertDatabaseHas('product_variants', ['id' => $otherVariant->id]);
    }

    public function test_a_non_admin_cannot_use_bulk_variant_actions(): void
    {
        $this->seed(RoleSeeder::class);
        $customer = User::factory()->create();
        $product = $this->product();
        $small = $this->variant($product, 'S');
        $this->variant($product, 'M');

        $this->actingAs($customer)->post(route('admin.products.variants.bulk', $product), [
            'action' => 'delete',
            'variant_ids' => [$small->id],
        ])->assertForbidden();

        $this->assertDatabaseHas('product_variants', ['id' => $small->id]);
    }

    public function test_the_edit_page_renders_the_bulk_variant_controls(): void
    {
        $product = $this->product();
        $small = $this->variant($product, 'S');

        $this->actingAs($this->admin())->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('id="variantBulkSelectAll"', false)
            ->assertSee('name="variant_ids[]" value="'.$small->id.'" form="variantBulkForm"', false)
            ->assertSee(route('admin.products.variants.bulk', $product), false);
    }
}
