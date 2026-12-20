<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\Alerts\StockChanges;
use App\Services\Vendor\ExtraStockChecks;
use App\Services\Vendor\ProductStockMonitor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks a product whose vendor says its stock changed. The vendor's API is
 * asked rather than trusting the message. Several messages about a product
 * that is already waiting lead to one check.
 */
class RecheckProductStock implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const MINUTES_BETWEEN_CHECKS = 15;

    /** ProductStockMonitor already retries, and the scheduled checks follow. */
    public int $tries = 1;

    /** Releases the product should a waiting job ever be lost. */
    public int $uniqueFor = 3600;

    public function __construct(public int $productId) {}

    public static function dispatchFor(Product $product): void
    {
        $earliest = $product->stock_attempted_at?->copy()->addMinutes(self::MINUTES_BETWEEN_CHECKS);

        self::dispatch($product->id)->delay($earliest?->isFuture() ? $earliest : null);
    }

    public function uniqueId(): string
    {
        return (string) $this->productId;
    }

    public function handle(ProductStockMonitor $monitor, StockChanges $changes): void
    {
        $product = Product::find($this->productId);

        if ($product === null || ! $monitor->configured((string) $product->source_vendor)
            || ! ExtraStockChecks::take($product->source_vendor, ExtraStockChecks::WEBHOOKS_UP_TO)) {
            return;
        }

        try {
            $monitor->check($product);
        } finally {
            $changes->send();
        }
    }
}
