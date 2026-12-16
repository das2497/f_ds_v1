<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Vendor\ProductStockMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Checks each vendor product's stock about once a day, in small batches so
 * a run never holds up the other scheduled tasks for long. AliExpress
 * products also get their cost, price and SKU links refreshed. Failed
 * checks are tried again after an hour.
 */
#[Signature('app:sync-product-stock {--all : Check every due product now instead of one batch}')]
#[Description('Refresh stock of Printful, CJ and AliExpress products, and deactivate unavailable ones if that is turned on.')]
class SyncProductStock extends Command
{
    private const MAX_SECONDS_PER_VENDOR = 20;

    private const REFRESH_AFTER_HOURS = 23;

    public function handle(ProductStockMonitor $monitor): int
    {
        foreach (ProductStockMonitor::VENDORS as $vendor => $label) {
            if (! $monitor->configured($vendor)) {
                // Worked before, so it was disconnected or has expired. A
                // source that was never set up is simply skipped.
                if (Product::where('source_vendor', $vendor)->whereNotNull('stock_checked_at')->exists()) {
                    $monitor->recordOutage($vendor, "{$label} is not connected — check the Gateway Settings page.");
                    $monitor->enforceOutage($vendor);
                }

                continue;
            }

            $results = $this->checkVendor($monitor, $vendor);
            $deactivated = $monitor->enforceOutage($vendor);

            $this->info("{$label}: ".($results === [] ? 'nothing due' : collect($results)->map(fn (int $count, string $result) => "{$count} {$result}")->implode(', '))
                .($deactivated > 0 ? "; {$deactivated} deactivated after a long outage" : '').'.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, int> result => number of products
     */
    private function checkVendor(ProductStockMonitor $monitor, string $vendor): array
    {
        $startedAt = microtime(true);
        $results = [];

        $dueIds = Product::where('source_vendor', $vendor)
            ->has('variants')
            ->where(fn (Builder $query) => $query->whereNull('stock_checked_at')->orWhere('stock_checked_at', '<', now()->subHours(self::REFRESH_AFTER_HOURS)))
            ->where(fn (Builder $query) => $query->whereNull('stock_attempted_at')->orWhere('stock_attempted_at', '<', now()->subHour()))
            ->orderBy('stock_attempted_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($dueIds as $id) {
            if (! $this->option('all') && microtime(true) - $startedAt > self::MAX_SECONDS_PER_VENDOR) {
                break;
            }

            if (! $product = Product::find($id)) {
                continue;
            }

            $result = $monitor->check($product);
            $results[$result] = ($results[$result] ?? 0) + 1;

            // No point asking a source that is down about the rest.
            if ($result === 'outage') {
                break;
            }

            if ($vendor !== 'cj') {
                // Stay well under the API's call rate; CJ calls are
                // already spaced out by CJService.
                usleep(500_000);
            }
        }

        return $results;
    }
}
