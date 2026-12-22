<?php

namespace App\Services\Analytics;

use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * GA4 recommended ecommerce events (view_item, add_to_cart,
 * begin_checkout, purchase) for the browser gtag.js tag, with `items` in
 * the shape GA4's monetization reports need. Controllers queue an event
 * for the page they render, or flash one when they redirect (add to cart);
 * partials/marketing-pixels.blade.php writes them out after gtag('config')
 * — only for visitors who accepted analytics cookies, like the tag itself.
 *
 * Bound as a scoped singleton, so queued events belong to one request.
 */
class Ga4BrowserEvents
{
    private const SESSION_KEY = 'ga4_browser_events';

    public const CURRENCY = 'USD';

    /** @var list<array{name: string, params: array<string, mixed>}> */
    private array $queued = [];

    /**
     * @param  array<string, mixed>  $params
     */
    public function queue(string $name, array $params): void
    {
        $this->queued[] = ['name' => $name, 'params' => $params];
    }

    /**
     * For an event whose page is reached through a redirect.
     *
     * @param  array<string, mixed>  $params
     */
    public function flash(string $name, array $params): void
    {
        session()->flash(self::SESSION_KEY, [
            ...(array) session(self::SESSION_KEY, []),
            ['name' => $name, 'params' => $params],
        ]);
    }

    /**
     * Events for this page: flashed by the previous request, then queued
     * by this one.
     *
     * @return list<array{name: string, params: array<string, mixed>}>
     */
    public function pending(): array
    {
        return [...array_values((array) session(self::SESSION_KEY, [])), ...$this->queued];
    }

    public function viewItem(Product $product): void
    {
        $price = (float) ($product->price ?? 0);

        $this->queue('view_item', [
            'currency' => self::CURRENCY,
            'value' => $price,
            'items' => [$this->productItem($product, null, 1, $price)],
        ]);
    }

    public function addToCart(ProductVariant $variant, int $quantity): void
    {
        $price = (float) $variant->price;

        $this->flash('add_to_cart', [
            'currency' => self::CURRENCY,
            'value' => round($price * $quantity, 2),
            'items' => [$this->productItem($variant->product, $variant, $quantity, $price)],
        ]);
    }

    /**
     * @param  Collection<int, CartItem>  $cartItems  with variant.product loaded
     */
    public function beginCheckout(Collection $cartItems, float $subtotal): void
    {
        $this->queue('begin_checkout', [
            'currency' => self::CURRENCY,
            'value' => $subtotal,
            'items' => $cartItems
                ->map(fn (CartItem $item) => $this->productItem($item->variant->product, $item->variant, (int) $item->quantity, (float) $item->variant->price))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Same transaction_id as the server-side Measurement Protocol hit, so
     * GA4 counts the order once.
     *
     * @return array<string, mixed>
     */
    public static function purchaseParams(Order $order): array
    {
        return [
            'transaction_id' => $order->order_number,
            'currency' => $order->currency,
            'value' => (float) $order->total,
            'shipping' => (float) $order->shipping_total,
            'tax' => (float) $order->tax_total,
            'items' => self::orderItems($order),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function orderItems(Order $order): array
    {
        return $order->items
            ->map(fn (OrderItem $item) => array_filter([
                'item_id' => $item->sku,
                'item_name' => $item->product_title,
                'item_variant' => $item->variant_option_label,
                'price' => (float) $item->unit_price,
                'quantity' => (int) $item->quantity,
            ], fn ($value) => $value !== null && $value !== ''))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function productItem(Product $product, ?ProductVariant $variant, int $quantity, float $price): array
    {
        return array_filter([
            'item_id' => $variant?->sku ?? (string) $product->id,
            'item_name' => $product->title,
            'item_category' => $product->category?->name,
            'item_variant' => $variant?->optionName(),
            'price' => $price,
            'quantity' => $quantity,
        ], fn ($value) => $value !== null && $value !== '');
    }
}
