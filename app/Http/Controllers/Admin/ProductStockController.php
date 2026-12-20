<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\Alerts\StockChanges;
use App\Services\Vendor\ProductStockMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ProductStockController extends Controller
{
    /**
     * Checks one product at its source right away.
     */
    public function check(Product $product, ProductStockMonitor $monitor, StockChanges $changes): RedirectResponse
    {
        $source = ProductStockMonitor::VENDORS[$product->source_vendor] ?? null;

        if ($source === null) {
            return back()->withErrors(['stock_check' => 'This product has no source to check — set its stock on the edit page.']);
        }

        $wasActive = $product->is_active;
        $result = $monitor->check($product);
        $changes->send();
        $deactivated = $wasActive && ! $product->is_active;
        $name = "\"{$product->title}\"";

        $message = match ($result) {
            'in_stock' => "{$name} is available at {$source}.".($product->isReadyToReactivate() ? ' You can activate it now.' : ''),
            'out_of_stock' => "{$name} is out of stock at {$source}.",
            'missing' => "{$source} no longer offers {$name}.".($product->is_active ? ' It will be deactivated if tomorrow\'s check says the same.' : ''),
            'error' => "{$source} couldn't check {$name}: {$product->stock_check_error}",
            'internal' => "{$name} couldn't be checked. {$product->stock_check_error}",
            'outage' => "{$source} can't be reached right now: ".($monitor->outage($product->source_vendor)['message'] ?? 'unknown error'),
            default => "{$name}: {$product->stock_check_error}",
        };

        if ($deactivated) {
            $message .= ' It is now inactive.';
        }

        return $result === 'in_stock'
            ? back()->with('status', $message)
            : back()->withErrors(['stock_check' => $message]);
    }

    public function updateLowStockThreshold(Request $request): RedirectResponse
    {
        $validated = $request->validate(['threshold' => ['required', 'integer', 'min:0', 'max:1000']]);
        $threshold = (int) $validated['threshold'];

        StockChanges::setLowStockThreshold($threshold);
        AuditLog::record('Low Stock Alert Level', $threshold > 0 ? "Set to {$threshold}" : 'Turned off');

        return back()->with('status', $threshold > 0
            ? "Low stock alerts are sent at {$threshold} or fewer left."
            : 'Low stock alerts are off.');
    }

    public function updateAutoDeactivate(Request $request): RedirectResponse
    {
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = (bool) $validated['enabled'];

        ProductStockMonitor::setEnabled($enabled);
        AuditLog::record('Auto-Deactivate Products', $enabled ? 'Turned on' : 'Turned off');

        return back()->with('status', $enabled
            ? 'Auto-deactivate is on. Products that can\'t be supplied are taken off sale as they are checked, over the next day.'
            : 'Auto-deactivate is off. Stock is still updated, but no product is taken off sale automatically.');
    }
}
