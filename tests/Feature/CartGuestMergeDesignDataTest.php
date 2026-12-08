<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cart\CartResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class CartGuestMergeDesignDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_merging_a_guest_cart_keeps_a_customized_line_separate_from_an_existing_plain_line_for_the_same_variant(): void
    {
        $product = Product::create([
            'source_vendor' => 'printful',
            'title' => 'Merge Test Tee',
            'slug' => 'merge-test-tee',
            'price' => 20,
            'is_customizable' => true,
            'images' => [],
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'MERGE-TEST-SKU',
            'option_label' => 'One Size',
            'cost_price' => 8,
            'price' => 20,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        $userCart = Cart::create(['user_id' => $user->id]);
        CartItem::create(['cart_id' => $userCart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        $designData = ['front' => ['print_file_url' => '/storage/guest-design.png', 'canvas_json' => [], 'width' => 100, 'height' => 100]];
        $guestCart = Cart::create(['session_id' => 'guest-merge-token']);
        CartItem::create(['cart_id' => $guestCart->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'design_data' => $designData]);

        $request = Request::create('/');
        $request->cookies->set('cart_token', 'guest-merge-token');

        app(CartResolver::class)->mergeGuestCartIntoUser($request, $user);

        $userCart->refresh();
        $this->assertCount(2, $userCart->items);
        $this->assertSame(1, $userCart->items->whereNull('design_data')->first()->quantity);
        $this->assertSame($designData, $userCart->items->whereNotNull('design_data')->first()->design_data);
        $this->assertSame(0, Cart::where('session_id', 'guest-merge-token')->count());
    }
}
