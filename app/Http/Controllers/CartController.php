<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Analytics\EventTracker;
use App\Services\Analytics\Ga4BrowserEvents;
use App\Services\Cart\CartResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class CartController extends Controller
{
    public function __construct(
        private readonly CartResolver $cartResolver,
        private readonly EventTracker $tracker,
        private readonly Ga4BrowserEvents $ga4Events,
    ) {}

    public function index(Request $request): View
    {
        $cart = $this->cartResolver->resolve($request);
        $cart->load('items.variant.product');

        $subtotal = round($cart->items->sum(fn ($item) => $item->lineTotal()), 2);
        $savings = round($cart->items->sum(fn ($item) => $item->lineSavings()), 2);
        $recommendedProducts = $this->recommendedProducts($cart);

        return view('store.cart', compact('cart', 'subtotal', 'savings', 'recommendedProducts'));
    }

    /**
     * A few in-stock products that aren't already in the cart — from the
     * cart's own categories first, topped up with the newest products, so an
     * empty cart still gets suggestions.
     *
     * @return Collection<int, Product>
     */
    private function recommendedProducts(Cart $cart, int $limit = 4): Collection
    {
        $productIdsInCart = $cart->items->map(fn ($item) => $item->variant->product_id)->unique();
        $categoryIds = $cart->items->map(fn ($item) => $item->variant->product->category_id)->filter()->unique();

        $candidates = fn () => Product::with('variants')
            ->where('is_active', true)
            ->where('is_customizable', false)
            ->whereNotIn('id', $productIdsInCart)
            ->whereHas('variants', fn ($q) => $q->where('is_active', true)->where('stock_status', '!=', 'out_of_stock'))
            ->latest();

        $fromSameCategories = $categoryIds->isEmpty()
            ? new Collection
            : $candidates()->whereIn('category_id', $categoryIds)->limit($limit)->get();

        if ($fromSameCategories->count() >= $limit) {
            return $fromSameCategories;
        }

        return $fromSameCategories->concat(
            $candidates()->whereNotIn('id', $fromSameCategories->modelKeys())->limit($limit - $fromSameCategories->count())->get()
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_variant_id' => ['required', 'exists:product_variants,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
            'redirect_to' => ['nullable', 'in:checkout'],
            // Posted as a JSON string by the customer design canvas (mirrors
            // how canvas_json itself travels as a string) — not a nested
            // array, since the placement keys are dynamic.
            'design_data' => ['nullable', 'string'],
        ], [
            'product_variant_id.required' => 'Please choose an option before adding this item to your cart.',
        ]);

        $variant = ProductVariant::findOrFail($validated['product_variant_id']);
        abort_if($variant->stock_status === 'out_of_stock' || ! $variant->is_active, 422, 'This item is out of stock.');

        if (! $variant->shipsToUs()) {
            return back()->withErrors(['product_variant_id' => 'Sorry, this option can\'t be shipped to the US.']);
        }

        $designData = $this->decodeDesignData($validated['design_data'] ?? null, $variant);

        if (! $variant->canBeFulfilledWith($designData)) {
            return back()->withErrors(['product_variant_id' => $variant->product->is_customizable
                ? 'Please add your design before adding this item to your cart.'
                : 'This item is not available to order right now.']);
        }

        $cart = $this->cartResolver->resolve($request);
        $quantity = $validated['quantity'] ?? 1;

        // A customized design is unique to this add-to-cart action, not to
        // the variant, so it always becomes its own line — only a plain
        // (uncustomized) add merges into an existing line for that variant.
        $item = $designData === null
            ? $cart->items()->where('product_variant_id', $variant->id)->whereNull('design_data')->first()
            : null;

        if ($item) {
            $item->increment('quantity', $quantity);
        } else {
            $cart->items()->create([
                'product_variant_id' => $variant->id,
                'quantity' => $quantity,
                'design_data' => $designData,
            ]);
        }

        $this->tracker->track($request, 'add_to_cart', [
            'product_id' => $variant->product_id,
            'value' => $variant->price,
            'currency' => 'USD',
        ]);
        $this->ga4Events->addToCart($variant->loadMissing('product.category'), $quantity);

        // The product page's "Buy Now" button submits this same form with an
        // extra `redirect_to=checkout` field (set via the submit button's own
        // name/value, so it's only sent when that button — not "Add to
        // Cart" — was the one clicked) to skip the cart page entirely.
        if (($validated['redirect_to'] ?? null) === 'checkout') {
            return redirect()->route('checkout.show');
        }

        return back()->with('status', 'Added to cart.');
    }

    public function update(Request $request, CartItem $cartItem): RedirectResponse|JsonResponse
    {
        $this->authorizeCartItem($request, $cartItem);

        $validated = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:20']]);

        $cartItem->update(['quantity' => $validated['quantity']]);

        if ($request->wantsJson()) {
            return response()->json(array_merge([
                'item' => [
                    'id' => $cartItem->id,
                    'quantity' => $cartItem->quantity,
                    'line_total' => number_format($cartItem->lineTotal(), 2),
                    'unit_price' => number_format($cartItem->unitPrice(), 2),
                ],
            ], $this->cartSummary($this->cartResolver->resolve($request))));
        }

        return back();
    }

    public function destroy(Request $request, CartItem $cartItem): RedirectResponse|JsonResponse
    {
        $this->authorizeCartItem($request, $cartItem);

        $cartItem->delete();

        if ($request->wantsJson()) {
            return response()->json($this->cartSummary($this->cartResolver->resolve($request)));
        }

        return back()->with('status', 'Item removed.');
    }

    private function authorizeCartItem(Request $request, CartItem $cartItem): void
    {
        $cart = $this->cartResolver->resolve($request);

        abort_unless($cartItem->cart_id === $cart->id, 403);
    }

    /**
     * Decodes and validates the customer design canvas's JSON payload. A
     * design can only ever land on a variant of a product the admin flagged
     * `is_customizable` — anything else means it was tampered with (the
     * storefront never shows the canvas on a non-customizable product) or
     * stale, so it's rejected rather than silently dropped or persisted.
     *
     * @return array<string, array{print_file_url: string, canvas_json: mixed, width: int, height: int}>|null
     */
    private function decodeDesignData(?string $raw, ProductVariant $variant): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        abort_unless($variant->product->is_customizable, 422, 'This product cannot be customized.');

        $decoded = json_decode($raw, true);

        abort_if(! is_array($decoded) || $decoded === [], 422, 'The submitted design could not be read — try saving it again.');

        $validator = Validator::make($decoded, [
            '*.print_file_url' => ['required', 'string'],
            '*.canvas_json' => ['required'],
            '*.width' => ['required', 'integer', 'min:1'],
            '*.height' => ['required', 'integer', 'min:1'],
        ]);

        abort_if($validator->fails(), 422, 'The submitted design could not be read — try saving it again.');

        return $decoded;
    }

    /**
     * @return array{subtotal: string, savings: string, cart_count: int, has_unavailable_items: bool}
     */
    private function cartSummary(Cart $cart): array
    {
        $items = $cart->items()->with('variant.product')->get();

        return [
            'subtotal' => number_format(round($items->sum(fn ($item) => $item->lineTotal()), 2), 2),
            'savings' => number_format(round($items->sum(fn ($item) => $item->lineSavings()), 2), 2),
            'cart_count' => (int) $items->sum('quantity'),
            'has_unavailable_items' => $items->contains(
                fn ($item) => $item->variant->stock_status === 'out_of_stock' || ! $item->variant->is_active
                    || ! $item->variant->canBeFulfilledWith($item->design_data)
            ),
        ];
    }
}
