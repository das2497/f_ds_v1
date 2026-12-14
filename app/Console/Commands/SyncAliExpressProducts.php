<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Vendor\AliExpressService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily refresh of every AliExpress product's cost and stock (and its
 * SKU links) from the API, so a variant that sold out on AliExpress stops
 * being sold here before a customer pays for it. Selling prices follow
 * cost (cost + the Pricing Settings margin); changes are logged.
 */
#[Signature('app:sync-aliexpress-products')]
#[Description('Refresh cost, price (cost + margin), stock and SKU links of AliExpress products from the AliExpress API.')]
class SyncAliExpressProducts extends Command
{
    public function handle(AliExpressService $aliExpress): int
    {
        if (! $aliExpress->configured()) {
            $this->warn('AliExpress is not connected — nothing synced.');

            return self::SUCCESS;
        }

        $synced = 0;
        $failed = 0;

        Product::where('source_vendor', 'aliexpress')
            ->has('variants')
            ->with('variants', 'vendorProductCandidate')
            ->chunkById(20, function ($products) use ($aliExpress, &$synced, &$failed) {
                foreach ($products as $product) {
                    try {
                        $summary = $aliExpress->syncProductVariants($product);
                        $synced++;

                        if ($summary['price_changes'] !== [] || $summary['unmatched'] !== []) {
                            Log::info('AliExpress product sync needs review', [
                                'product_id' => $product->id,
                                'cost_changes' => $summary['cost_changes'],
                                'price_changes' => $summary['price_changes'],
                                'unmatched' => $summary['unmatched'],
                            ]);
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::warning('AliExpress product sync failed', ['product_id' => $product->id, 'message' => $e->getMessage()]);
                    }

                    // Stay well under AliExpress's per-app call rate.
                    usleep(500_000);
                }
            });

        $this->info("Synced {$synced} AliExpress product(s); {$failed} failed.");

        return self::SUCCESS;
    }
}
