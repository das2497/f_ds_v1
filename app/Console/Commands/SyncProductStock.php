<?php

namespace App\Console\Commands;

use App\Models\CartItem;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Alerts\StockChanges;
use App\Services\Vendor\ProductStockMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Checks each vendor product's stock at least once a day, in small batches
 * so a run never holds up the other scheduled tasks for long. Products on
 * sale are checked every six hours, or hourly while they are low on stock,
 * selling or in a cart — as far as the daily allowance for such extra
 * checks goes, since vendors limit API use per day and orders need it too
 * (CJ refuses every call once its daily points are used up). AliExpress
 * products also get their cost, price and SKU links refreshed. Failed
 * checks are tried again after an hour.
 */
#[Signature('app:sync-product-stock {--all : Check every due product now instead of one batch}')]
#[Description('Refresh stock of Printful, CJ and AliExpress products, and deactivate unavailable ones if that is turned on.')]
class SyncProductStock extends Command
{
    private const MAX_SECONDS_PER_VENDOR = 20;

    private const REFRESH_AFTER_HOURS = 23;

    private const ON_SALE_REFRESH_HOURS = 6;

    /** Just under an hour, so an hourly check isn't put off to the next run. */
    private const BUSY_REFRESH_MINUTES = 55;

    private const BUSY_DAYS = 7;

    private const EXTRA_CHECKS_PER_DAY = 1000;

    public function handle(ProductStockMonitor $monitor, StockChanges $changes): int
    {
        try {
            $this->checkAll($monitor);
        } finally {
            $changes->send();
        }

        return self::SUCCESS;
    }

    private function checkAll(ProductStockMonitor $monitor): void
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
    }

    /**
     * Products not checked for a day, whether on sale or not.
     *
     * @return Collection<int, int>
     */
    private function overdueIds(string $vendor): Collection
    {
        return Product::where('source_vendor', $vendor)
            ->has('variants')
            ->where(fn (Builder $query) => $query->whereNull('stock_checked_at')->orWhere('stock_checked_at', '<', now()->subHours(self::REFRESH_AFTER_HOURS)))
            ->where(fn (Builder $query) => $query->whereNull('stock_attempted_at')->orWhere('stock_attempted_at', '<', now()->subHour()))
            ->orderBy('stock_attempted_at')
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * Products on sale that are worth checking again today, busy ones first.
     *
     * @return Collection<int, int>
     */
    private function extraIds(string $vendor): Collection
    {
        $onSale = fn () => Product::where('source_vendor', $vendor)->where('is_active', true)->orderBy('stock_attempted_at')->orderBy('id');
        $since = now()->subDays(self::BUSY_DAYS);

        $busy = $onSale()
            ->where('stock_attempted_at', '<', now()->subMinutes(self::BUSY_REFRESH_MINUTES))
            ->whereHas('variants', fn (Builder $variant) => $variant->where('is_active', true)->where(fn (Builder $query) => $query
                ->whereBetween('stock_quantity', [1, StockChanges::lowStockThreshold()])
                ->orWhereIn('id', OrderItem::select('product_variant_id')->where('created_at', '>=', $since)->whereNotNull('product_variant_id'))
                ->orWhereIn('id', CartItem::select('product_variant_id')->where('updated_at', '>=', $since))))
            ->pluck('id');

        return $busy->merge($onSale()->has('variants')->where('stock_attempted_at', '<', now()->subHours(self::ON_SALE_REFRESH_HOURS))->pluck('id'));
    }

    /**
     * @return array<string, int> result => number of products
     */
    private function checkVendor(ProductStockMonitor $monitor, string $vendor): array
    {
        $startedAt = microtime(true);
        $results = [];

        $overdueIds = $this->overdueIds($vendor);
        $extraKey = "stock-extra-checks:{$vendor}:".now()->toDateString();

        foreach ($overdueIds->merge($this->extraIds($vendor))->unique() as $id) {
            if (! $this->option('all') && microtime(true) - $startedAt > self::MAX_SECONDS_PER_VENDOR) {
                break;
            }

            if (! $product = Product::find($id)) {
                continue;
            }

            if (! $overdueIds->contains($id)) {
                Cache::add($extraKey, 0, now()->addDays(2));

                if (Cache::increment($extraKey) > self::EXTRA_CHECKS_PER_DAY) {
                    break;
                }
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
