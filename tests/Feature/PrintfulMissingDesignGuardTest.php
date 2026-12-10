<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VendorOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A Printful variant without a print file used to be sellable, then fail at
 * Printful after payment ("Item can't be submitted without any print
 * files"). It's now stopped at every step before that.
 */
class PrintfulMissingDesignGuardTest extends TestCase
{
    use RefreshDatabase;

    private const DESIGN = ['front' => ['print_file_url' => 'https://example.com/art.png']];

    private function printfulVariant(?array $design = null, bool $productActive = true, bool $customizable = false): ProductVariant
    {
        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Rubber Case for AirPods',
            'slug' => 'rubber-case-'.uniqid(),
            'price' => 11.39,
            'is_active' => $productActive,
            'is_customizable' => $customizable,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'PF-'.uniqid(),
            'vendor_sku' => '10985',
            'option_label' => 'Red / AirPods',
            'design_data' => $design,
            'cost_price' => 10.35,
            'price' => 11.39,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);
    }

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_a_variant_without_a_design_cannot_be_added_to_the_cart(): void
    {
        $variant = $this->printfulVariant();

        $this->from('/products/x')
            ->post(route('cart.store'), ['product_variant_id' => $variant->id])
            ->assertSessionHasErrors('product_variant_id');

        $this->assertSame(0, CartItem::count());
    }

    public function test_a_variant_with_a_saved_design_can_be_added_to_the_cart(): void
    {
        $variant = $this->printfulVariant(self::DESIGN);

        $this->post(route('cart.store'), ['product_variant_id' => $variant->id])->assertSessionHasNoErrors();

        $this->assertSame(1, CartItem::count());
    }

    public function test_checkout_rejects_a_design_less_item_already_in_the_cart(): void
    {
        $variant = $this->printfulVariant();
        $cart = Cart::create(['session_id' => 'guard-session']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        $this->withCookie('cart_token', 'guard-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '500 Market Street',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            'shipping_method' => 'standard',
        ])->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_fulfillment_fails_with_a_clear_message_and_never_calls_printful(): void
    {
        Http::fake();
        config(['services.printful.api_key' => 'test-key']);
        $variant = $this->printfulVariant();

        $order = Order::create([
            'order_number' => 'SHB-32817',
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '500 Market Street',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 11.39,
            'shipping_total' => 8.5,
            'tax_total' => 0.83,
            'total' => 20.72,
            'currency' => 'USD',
            'status' => 'paid',
        ]);
        $orderItem = $order->items()->create([
            'product_variant_id' => $variant->id,
            'product_title' => 'Rubber Case for AirPods',
            'variant_option_label' => 'Red / AirPods',
            'sku' => $variant->sku,
            'source_vendor' => 'printful',
            'unit_price' => 11.39,
            'unit_cost' => 10.35,
            'quantity' => 1,
            'line_total' => 11.39,
        ]);
        $vendorOrder = VendorOrder::create(['order_id' => $order->id, 'vendor' => 'printful', 'internal_reference' => 'SHB-32817-printful']);
        $vendorOrder->items()->create(['order_item_id' => $orderItem->id, 'quantity' => 1]);

        app(FulfillmentEngine::class)->submitVendorOrder($vendorOrder);

        $this->assertSame('failed', $vendorOrder->refresh()->status);
        $this->assertStringContainsString('No design for "Rubber Case for AirPods / Red / AirPods"', $vendorOrder->attempts()->first()->error_message);
        Http::assertNothingSent();
    }

    public function test_a_product_with_design_less_variants_cannot_be_activated(): void
    {
        $variant = $this->printfulVariant(productActive: false);

        $this->actingAs($this->admin())
            ->put(route('admin.products.toggle-status', $variant->product))
            ->assertSessionHasErrors('is_active');

        $this->assertFalse($variant->product->refresh()->is_active);
    }

    public function test_a_customizable_product_can_be_activated_without_a_saved_design(): void
    {
        Mail::fake();
        $variant = $this->printfulVariant(productActive: false, customizable: true);

        $this->actingAs($this->admin())
            ->put(route('admin.products.toggle-status', $variant->product))
            ->assertSessionHasNoErrors();

        $this->assertTrue($variant->product->refresh()->is_active);
    }

    public function test_the_admin_product_list_flags_missing_designs(): void
    {
        $this->printfulVariant();

        $this->actingAs($this->admin())
            ->get(route('admin.products'))
            ->assertOk()
            ->assertSee('No design');
    }
}
