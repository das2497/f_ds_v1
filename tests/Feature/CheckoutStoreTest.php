<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmedMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckoutStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_submitting_checkout_creates_an_order_with_its_items_and_moves_to_payment(): void
    {
        Mail::fake();

        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Checkout Test Tee',
            'slug' => 'checkout-test-tee',
            'price' => 20,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CHECKOUT-TEST-SKU',
            'option_label' => 'M / Black',
            'design_data' => ['front' => ['print_file_url' => 'https://example.com/art.png']],
            'cost_price' => 8,
            'price' => 20,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $cart = Cart::create(['session_id' => 'checkout-test-session']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 2]);

        $response = $this->withCookie('cart_token', 'checkout-test-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_method' => 'standard',
        ]);

        $order = Order::firstOrFail();

        $response->assertRedirect(route('checkout.pay', $order));
        $this->assertSame('pending_payment', $order->status);
        $this->assertSame('customer@example.com', $order->email);
        $this->assertCount(1, $order->items);
        $this->assertSame(2, $order->items->first()->quantity);
        $this->assertSame('CHECKOUT-TEST-SKU', $order->items->first()->sku);
        Mail::assertQueued(OrderConfirmedMail::class);
    }

    public function test_a_cart_items_design_data_carries_through_to_its_order_item(): void
    {
        Mail::fake();

        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Custom Checkout Test Tee',
            'slug' => 'custom-checkout-test-tee',
            'price' => 25,
            'is_customizable' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CUSTOM-CHECKOUT-SKU',
            'option_label' => 'M / Black',
            'cost_price' => 8,
            'price' => 25,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $designData = ['front' => ['print_file_url' => '/storage/products/designs/front-test.png', 'canvas_json' => ['objects' => []], 'width' => 1800, 'height' => 2400]];

        $cart = Cart::create(['session_id' => 'custom-checkout-test-session']);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'design_data' => $designData,
        ]);

        $this->withCookie('cart_token', 'custom-checkout-test-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_zip' => '78701',
            'shipping_method' => 'standard',
        ]);

        $order = Order::firstOrFail();

        $this->assertSame($designData, $order->items->first()->design_data);
    }

    /**
     * CJ rejects street addresses under 5 characters (e.g. "No 8") after
     * the customer has already paid, so checkout must stop them first.
     */
    public function test_a_street_address_shorter_than_five_characters_is_rejected(): void
    {
        $cart = Cart::create(['session_id' => 'short-address-session']);

        $this->withCookie('cart_token', 'short-address-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => 'No 8',
            'shipping_city' => 'New York',
            'shipping_state' => 'NY',
            'shipping_zip' => '10001',
            'shipping_method' => 'standard',
        ])->assertSessionHasErrors('shipping_address_line1');

        $this->assertSame(0, Order::count());
        $this->assertNotNull($cart);
    }

    /**
     * AliExpress rejects a one-word recipient name after the customer has
     * already paid.
     */
    public function test_a_name_without_a_last_name_is_rejected(): void
    {
        Cart::create(['session_id' => 'one-name-session']);

        $this->withCookie('cart_token', 'one-name-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => 'John',
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'New York',
            'shipping_state' => 'NY',
            'shipping_zip' => '10001',
            'shipping_method' => 'standard',
        ])->assertSessionHasErrors('shipping_name')->assertSessionDoesntHaveErrors('phone');

        $this->assertSame(0, Order::count());
    }

    /**
     * AliExpress wants 2 - 32 characters, so an initial for a last name or
     * an overlong name fails after payment too.
     */
    #[DataProvider('namesAliExpressRejects')]
    public function test_an_initial_or_overlong_name_is_rejected(string $name): void
    {
        Cart::create(['session_id' => 'short-name-session']);

        $this->withCookie('cart_token', 'short-name-session')->post(route('checkout.store'), [
            'email' => 'customer@example.com',
            'shipping_name' => $name,
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'New York',
            'shipping_state' => 'NY',
            'shipping_zip' => '10001',
            'shipping_method' => 'standard',
        ])->assertSessionHasErrors('shipping_name');

        $this->assertSame(0, Order::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namesAliExpressRejects(): array
    {
        return [
            'last name initial' => ['Nimal T'],
            'first name initial' => ['N Thissa'],
            'over 32 characters' => ['Bartholomew Maximilian Montgomery-Smythe'],
        ];
    }
}
