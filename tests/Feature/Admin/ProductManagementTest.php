<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function makeProduct(string $title = 'Test Product', bool $isActive = true): Product
    {
        return Product::create([
            'source_vendor' => 'printful',
            'title' => $title,
            'slug' => Str::slug($title).'-'.random_int(1000, 9999),
            'price' => 20,
            'is_active' => $isActive,
        ]);
    }

    public function test_an_admin_can_deactivate_and_reactivate_a_product(): void
    {
        $actor = $this->admin();
        $product = $this->makeProduct(isActive: true);
        $product->variants()->create(['sku' => 'TEST-1', 'option_label' => 'Default', 'cost_price' => 10, 'stock_status' => 'in_stock', 'is_active' => true]);

        $this->actingAs($actor)->put(route('admin.products.toggle-status', $product))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertFalse($product->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Product Deactivated']);

        $this->actingAs($actor)->put(route('admin.products.toggle-status', $product))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertTrue($product->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Product Activated']);
    }

    public function test_an_admin_can_delete_a_product(): void
    {
        $actor = $this->admin();
        $product = $this->makeProduct();
        $variant = $product->variants()->create([
            'sku' => 'SKU-'.random_int(1000, 9999),
            'option_label' => 'Default',
            'cost_price' => 5,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $response = $this->actingAs($actor)->delete(route('admin.products.destroy', $product));

        $response->assertRedirect(route('admin.products'));
        $response->assertSessionHas('status');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $variant->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Product Deleted']);
    }

    public function test_a_non_admin_cannot_toggle_or_delete_a_product(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $product = $this->makeProduct();

        $this->actingAs($user)->put(route('admin.products.toggle-status', $product))->assertForbidden();
        $this->actingAs($user)->delete(route('admin.products.destroy', $product))->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_a_guest_is_redirected_away_from_product_management_actions(): void
    {
        $product = $this->makeProduct();

        $this->put(route('admin.products.toggle-status', $product))->assertRedirect(route('login'));
        $this->delete(route('admin.products.destroy', $product))->assertRedirect(route('login'));
    }

    public function test_the_product_list_can_be_sorted_by_title_ascending(): void
    {
        $actor = $this->admin();
        $this->makeProduct('Zebra Widget');
        $this->makeProduct('Apple Widget');

        $response = $this->actingAs($actor)->get(route('admin.products', ['sort' => 'title_asc']));

        $response->assertOk();
        $content = $response->getContent();
        $this->assertTrue(strpos($content, 'Apple Widget') < strpos($content, 'Zebra Widget'));
    }

    public function test_the_product_list_can_be_sorted_by_price_descending(): void
    {
        $actor = $this->admin();
        $cheap = $this->makeProduct('Cheap Widget');
        $cheap->update(['price' => 10]);
        $expensive = $this->makeProduct('Expensive Widget');
        $expensive->update(['price' => 200]);

        $response = $this->actingAs($actor)->get(route('admin.products', ['sort' => 'price_desc']));

        $response->assertOk();
        $content = $response->getContent();
        $this->assertTrue(strpos($content, 'Expensive Widget') < strpos($content, 'Cheap Widget'));
    }

    public function test_an_unknown_sort_value_falls_back_to_newest_instead_of_erroring(): void
    {
        $actor = $this->admin();
        $this->makeProduct();

        $response = $this->actingAs($actor)->get(route('admin.products', ['sort' => 'not-a-real-sort']));

        $response->assertOk();
    }

    public function test_a_product_without_an_active_variant_cannot_be_activated_from_the_list(): void
    {
        $actor = $this->admin();
        $draft = $this->makeProduct('Variantless Draft', isActive: false);
        $allPaused = $this->makeProduct('All Variants Paused', isActive: false);
        $allPaused->variants()->create(['sku' => 'PAUSED-1', 'option_label' => 'Default', 'cost_price' => 10, 'stock_status' => 'in_stock', 'is_active' => false]);

        foreach ([$draft, $allPaused] as $product) {
            $this->actingAs($actor)->put(route('admin.products.toggle-status', $product))
                ->assertRedirect()
                ->assertSessionHasErrors('is_active');

            $this->assertFalse($product->fresh()->is_active);
        }
    }

    public function test_an_active_product_without_variants_can_still_be_deactivated(): void
    {
        $actor = $this->admin();
        $product = $this->makeProduct('Legacy Active', isActive: true);

        $this->actingAs($actor)->put(route('admin.products.toggle-status', $product))
            ->assertSessionHasNoErrors();

        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_saving_a_variantless_product_as_active_is_rejected(): void
    {
        $actor = $this->admin();
        $category = Category::create(['name' => 'Pet', 'slug' => 'pet']);
        $product = $this->makeProduct('Plush Dog Bed', isActive: false);

        $this->actingAs($actor)->put(route('admin.products.update', $product), [
            'title' => 'Plush Dog Bed',
            'category_id' => $category->id,
            'price' => 30,
            'is_active' => '1',
        ])->assertSessionHasErrors('is_active');

        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_a_draft_can_be_activated_in_the_same_save_that_adds_its_first_variant(): void
    {
        $actor = $this->admin();
        $category = Category::create(['name' => 'Pet', 'slug' => 'pet']);
        $product = $this->makeProduct('Plush Dog Bed', isActive: false);

        $this->actingAs($actor)->put(route('admin.products.update', $product), [
            'title' => 'Plush Dog Bed',
            'category_id' => $category->id,
            'price' => 30,
            'is_active' => '1',
            'new_variants' => [
                1000 => ['add' => '1', 'option_label' => 'Grey / M', 'sku' => 'ALI-3256811621494051-1', 'cost_price' => '12.50'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($product->fresh()->is_active);
        $this->assertSame(1, $product->variants()->count());
    }

    public function test_unticking_the_last_active_variant_of_an_active_product_is_rejected(): void
    {
        $actor = $this->admin();
        $category = Category::create(['name' => 'Pet', 'slug' => 'pet']);
        $product = $this->makeProduct('Plush Dog Bed', isActive: true);
        $variant = $product->variants()->create(['sku' => 'BED-1', 'option_label' => 'Default', 'cost_price' => 10, 'stock_status' => 'in_stock', 'is_active' => true]);

        $this->actingAs($actor)->put(route('admin.products.update', $product), [
            'title' => 'Plush Dog Bed',
            'category_id' => $category->id,
            'price' => 30,
            'is_active' => '1',
            'existing_variants' => [
                $variant->id => ['option_label' => 'Default', 'sku' => 'BED-1'],
            ],
        ])->assertSessionHasErrors('is_active');

        $this->assertTrue($variant->fresh()->is_active);
    }
}
