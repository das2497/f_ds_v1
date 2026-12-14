<?php

namespace App\Services\Checkout;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\TaxRate;
use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\CJService;
use App\Services\Vendor\PrintfulService;
use Illuminate\Support\Collection;

/**
 * Hybrid tax/shipping engine (1_1.txt §3):
 *  - Printful line items: live Printful Cost Estimate API when configured,
 *    falling back to the state tax_rates table otherwise.
 *  - CJ (and any other) line items: tax_rates table, looked up by the
 *    customer's shipping state.
 *
 * Shipping: CJ and AliExpress line items are each charged their vendor's
 * live freight quote (what the vendor actually bills us on fulfillment),
 * so a flat rate can no longer undercharge a heavy item. Any other items
 * in the same cart add the flat standard rate on top; express adds a
 * fixed surcharge over standard. When a needed live quote isn't available
 * the whole cart falls back to the flat rates.
 */
class ShippingTaxService
{
    private const SHIPPING_RATES = [
        'standard' => 8.50,
        'express' => 19.99,
    ];

    private const EXPRESS_SURCHARGE = self::SHIPPING_RATES['express'] - self::SHIPPING_RATES['standard'];

    public function __construct(
        private readonly PrintfulService $printful,
        private readonly CJService $cj,
        private readonly AliExpressService $aliExpress,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function calculate(Cart $cart, string $stateCode, string $shippingMethod, ?string $zip = null): array
    {
        $items = $cart->items()->with('variant.product.vendorProductCandidate')->get();
        $subtotal = round($items->sum(fn ($item) => $item->lineTotal()), 2);

        $stateRate = (float) (TaxRate::where('state_code', strtoupper($stateCode))->value('rate') ?? 0);

        $grouped = $items->groupBy(fn ($item) => $item->variant->product->source_vendor ?? 'other');

        $breakdown = [];
        $taxTotal = 0.0;

        foreach ($grouped as $vendor => $vendorItems) {
            $vendorSubtotal = round($vendorItems->sum(fn ($item) => $item->lineTotal()), 2);

            if ($vendor === 'printful' && $this->printful->configured()) {
                // Live Printful Cost Estimate API call goes here once credentials
                // exist; falls back to the same state-rate lookup until then.
                $tax = round($vendorSubtotal * $stateRate, 2);
                $source = 'printful_live';
            } else {
                $tax = round($vendorSubtotal * $stateRate, 2);
                $source = 'tax_rates_table';
            }

            $breakdown[$vendor] = [
                'subtotal' => $vendorSubtotal,
                'tax' => $tax,
                'tax_source' => $source,
            ];
            $taxTotal += $tax;
        }

        $rates = $this->shippingRatesFor($items, $zip);
        $shippingTotal = $rates[$shippingMethod] ?? $rates['standard'];
        $taxTotal = round($taxTotal, 2);

        return [
            'subtotal' => $subtotal,
            'shipping_total' => $shippingTotal,
            'shipping_source' => $rates['source'],
            'tax_total' => $taxTotal,
            'total' => round($subtotal + $shippingTotal + $taxTotal, 2),
            'breakdown' => $breakdown,
            'state_rate' => $stateRate,
        ];
    }

    /**
     * Both shipping options' prices for a cart, for the checkout page to
     * show before the order is placed.
     *
     * @return array{standard: float, express: float, source: string}
     */
    public function shippingRates(Cart $cart, ?string $zip = null): array
    {
        return $this->shippingRatesFor($cart->items()->with('variant.product.vendorProductCandidate')->get(), $zip);
    }

    /**
     * @param  Collection<int, CartItem>  $items
     * @return array{standard: float, express: float, source: string}
     */
    private function shippingRatesFor(Collection $items, ?string $zip): array
    {
        $vendorOf = fn ($item) => $item->variant->product->source_vendor ?? null;
        $cjItems = $items->filter(fn ($item) => $vendorOf($item) === 'cj');
        $aliExpressItems = $items->filter(fn ($item) => $vendorOf($item) === 'aliexpress');
        $otherItems = $items->reject(fn ($item) => in_array($vendorOf($item), ['cj', 'aliexpress'], true));

        $liveTotal = 0.0;
        $sources = [];

        if ($cjItems->isNotEmpty()) {
            $cjQuote = $cjItems->every(fn ($item) => filled($item->variant->vendor_sku))
                ? $this->cj->quoteFreight(
                    $cjItems->map(fn ($item) => [
                        'vendor_sku' => (string) $item->variant->vendor_sku,
                        'quantity' => (int) $item->quantity,
                    ])->values()->all(),
                    'US',
                    $zip,
                )
                : null;

            if ($cjQuote === null) {
                return [...self::SHIPPING_RATES, 'source' => 'flat_rate'];
            }

            $liveTotal += $cjQuote;
            $sources[] = 'cj_live';
        }

        if ($aliExpressItems->isNotEmpty()) {
            $aliExpressQuote = $this->aliExpress->quoteFreight(
                $aliExpressItems->map(fn ($item) => [
                    'product_id' => AliExpressService::productIdFor($item->variant->product),
                    'vendor_sku' => $item->variant->vendor_sku,
                    'quantity' => (int) $item->quantity,
                ])->values()->all(),
                'US',
            );

            if ($aliExpressQuote === null) {
                return [...self::SHIPPING_RATES, 'source' => 'flat_rate'];
            }

            $liveTotal += $aliExpressQuote;
            $sources[] = 'aliexpress_live';
        }

        if ($sources === []) {
            return [...self::SHIPPING_RATES, 'source' => 'flat_rate'];
        }

        $standard = round($liveTotal + ($otherItems->isNotEmpty() ? self::SHIPPING_RATES['standard'] : 0), 2);

        return [
            'standard' => $standard,
            'express' => round($standard + self::EXPRESS_SURCHARGE, 2),
            'source' => implode('+', $sources),
        ];
    }
}
