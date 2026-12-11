<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Regression (SHB-54768): a Printful product sold only in Japan was listed
 * and bought by a US customer, and Printful rejected the paid order.
 */
class PrintfulUsShippingGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.printful.api_key' => 'test-key']);
        Mail::fake();
    }

    /** @param array<int, array<string, string>> $regionsByVariantId */
    private function fakeCatalog(array $regionsByVariantId): void
    {
        Http::fake(['api.printful.com/products/485' => Http::response(['result' => [
            'product' => ['id' => 485, 'title' => 'Unisex Quality Tee'],
            'variants' => collect($regionsByVariantId)->map(fn ($regions, $id) => [
                'id' => $id, 'price' => '10.50', 'color' => 'Black', 'size' => "S{$id}",
                // Printful's empty region list is a JSON array, not an object.
                'availability_regions' => $regions,
            ])->values()->all(),
        ]])]);
    }

    private function variant(string $vendorSku = '1', bool $active = true): ProductVariant
    {
        $candidate = VendorProductCandidate::firstOrCreate(
            ['vendor' => 'printful', 'vendor_external_id' => '485'],
            ['raw_payload' => [], 'title' => 'Unisex Quality Tee', 'base_cost' => 10.5, 'status' => 'listed'],
        );
        $product = Product::create([
            'vendor_product_candidate_id' => $candidate->id, 'source_vendor' => 'printful', 'title' => 'Unisex Quality Tee',
            'slug' => 'tee-'.uniqid(), 'price' => 11.55, 'is_active' => $active,
        ]);

        return $product->variants()->create([
            'sku' => 'PF-'.uniqid(), 'vendor_sku' => $vendorSku, 'option_label' => 'Black / L',
            'design_data' => ['front' => ['print_file_url' => 'https://example.com/art.png']],
            'cost_price' => 10.5, 'price' => 11.55, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);
    }

    private function checkout(ProductVariant $variant)
    {
        $cart = Cart::create(['session_id' => 'us-session']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        return $this->withCookie('cart_token', 'us-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '500 Market Street',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            'shipping_method' => 'standard',
        ]);
    }

    private function actingAsAdmin(): static
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    public function test_a_japan_only_variant_cannot_be_added_to_the_cart(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);

        $this->post(route('cart.store'), ['product_variant_id' => $this->variant()->id])
            ->assertSessionHasErrors('product_variant_id');

        $this->assertSame(0, CartItem::count());
    }

    public function test_a_variant_available_nowhere_cannot_be_added_to_the_cart(): void
    {
        $this->fakeCatalog([1 => [], 2 => ['US' => 'USA']]);

        $this->post(route('cart.store'), ['product_variant_id' => $this->variant()->id])
            ->assertSessionHasErrors('product_variant_id');
    }

    public function test_checkout_rejects_a_japan_only_item_already_in_the_cart(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);

        $this->checkout($this->variant())->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_checkout_accepts_a_us_item(): void
    {
        $this->fakeCatalog([1 => ['US' => 'USA', 'EU' => 'Europe']]);

        $this->checkout($this->variant())->assertRedirect();

        $this->assertSame(1, Order::count());
    }

    public function test_checkout_still_works_when_printful_is_down(): void
    {
        Http::fake(['api.printful.com/*' => Http::response([], 500)]);

        $this->checkout($this->variant())->assertRedirect();

        $this->assertSame(1, Order::count());
    }

    public function test_a_japan_only_product_cannot_be_selected_for_import(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);

        $this->actingAsAdmin()
            ->post(route('admin.products-research-printful.select', '485'))
            ->assertSessionHas('error');

        $this->assertSame(0, VendorProductCandidate::count());
    }

    public function test_the_research_page_disables_a_japan_only_product(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);

        $this->actingAsAdmin()
            ->get(route('admin.products-research-printful.show', '485'))
            ->assertOk()
            ->assertSee("so it can't be added to your store", false);
    }

    public function test_only_us_variants_are_imported(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan'], 2 => ['US' => 'USA']]);

        $this->actingAsAdmin()->post(route('admin.products-research-printful.select', '485'))->assertSessionHas('status');

        $this->assertSame(['2'], array_column(VendorProductCandidate::sole()->raw_payload['variants'], 'vendor_sku'));
    }

    public function test_a_japan_only_product_cannot_be_activated(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);
        $product = $this->variant(active: false)->product;

        $this->actingAsAdmin()
            ->put(route('admin.products.toggle-status', $product))
            ->assertSessionHasErrors('is_active');

        $this->assertFalse($product->refresh()->is_active);
    }

    public function test_an_active_japan_only_product_can_still_be_deactivated(): void
    {
        $this->fakeCatalog([1 => ['JP' => 'Japan']]);
        $product = $this->variant()->product;

        $this->actingAsAdmin()->put(route('admin.products.toggle-status', $product))->assertSessionHasNoErrors();

        $this->assertFalse($product->refresh()->is_active);
    }
}
