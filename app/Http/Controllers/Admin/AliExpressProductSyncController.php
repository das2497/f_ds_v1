<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\Vendor\AliExpressService;
use Illuminate\Http\RedirectResponse;

/**
 * Links an AliExpress product's variants to their AliExpress SKUs (needed
 * before its orders can be placed through the API) and refreshes cost and
 * stock from the live listing.
 */
class AliExpressProductSyncController extends Controller
{
    public function __invoke(Product $product, AliExpressService $aliExpress): RedirectResponse
    {
        if (! $aliExpress->configured()) {
            return back()->withErrors(['aliexpress' => 'AliExpress isn\'t connected — connect it on the Gateway Settings page first.']);
        }

        try {
            $summary = $aliExpress->syncProductVariants($product->load('variants', 'vendorProductCandidate'));
        } catch (\Throwable $e) {
            return back()->withErrors(['aliexpress' => 'AliExpress sync failed: '.$e->getMessage()]);
        }

        $message = "Synced {$summary['matched']} of {$product->variants->count()} variant(s) with AliExpress.";

        if ($summary['cost_changes'] !== []) {
            $message .= ' Cost changed — '.implode('; ', $summary['cost_changes']).'.';
        }

        if ($summary['price_changes'] !== []) {
            $message .= ' Price set to cost + '.PricingSettingsController::profitMarginPercent().'% margin — '.implode('; ', $summary['price_changes']).'.';
        }

        if ($summary['shipping'] !== []) {
            $message .= ' US shipping for 1 unit (charged at checkout) — '.implode('; ', $summary['shipping']).'.';
        }

        if ($summary['out_of_stock'] !== []) {
            $message .= ' Out of stock: '.implode(', ', $summary['out_of_stock']).'.';
        }

        AuditLog::record('Product Synced from AliExpress', "\"{$product->title}\" (#{$product->id}): {$message}");

        $redirect = back()->with('status', $message);

        if ($summary['unmatched'] !== []) {
            $available = $summary['available'] !== []
                ? ' AliExpress options: '.implode(', ', array_slice($summary['available'], 0, 30)).(count($summary['available']) > 30 ? ', …' : '').'.'
                : '';

            $redirect->withErrors(['aliexpress' => 'No matching AliExpress SKU for: '.implode(', ', $summary['unmatched']).'. These can\'t be ordered automatically — rename their color/size to one of AliExpress\'s options, or remove them.'.$available]);
        }

        return $redirect;
    }
}
