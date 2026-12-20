<?php

namespace App\Services\GoogleSheets;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VendorProductCandidate;
use App\Services\Images\DescriptionImageCleaner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The reverse of ProductCatalogSheetImporter: finds the products that a
 * catalog sheet's rows created, by AliExpress or CJ item ID, and deletes
 * them. Only products the sheet import itself created are ever matched —
 * an item also imported through the Chrome extension or published from
 * CJ Research is left alone.
 *
 * Candidates are kept (marked discarded), so running the import again
 * brings the same rows back as fresh drafts.
 */
class ProductCatalogSheetDeleter
{
    /** Keeps whereIn lists well under database bound-parameter limits. */
    private const ID_CHUNK_SIZE = 500;

    public function __construct(
        private readonly ProductCatalogSheetImporter $importer,
        private readonly GoogleSheetsService $sheets,
        private readonly DescriptionImageCleaner $descriptionImages,
    ) {}

    /**
     * @return array{inactive: array<int, int>, active: array<int, int>} matching product IDs, split by status
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function matches(string $urlOrId): array
    {
        $matches = ['inactive' => [], 'active' => []];

        foreach ($this->importer->vendorItemIds($urlOrId) as $vendor => $vendorItemIds) {
            foreach (array_chunk($vendorItemIds, self::ID_CHUNK_SIZE) as $itemIds) {
                Product::query()
                    ->where('source_vendor', $vendor)
                    ->whereHas('vendorProductCandidate', fn ($query) => $query
                        ->where('vendor', $vendor)
                        ->whereIn('vendor_external_id', $itemIds)
                        ->where('raw_payload->source', 'google_sheet')
                    )
                    ->get(['id', 'is_active'])
                    ->each(function (Product $product) use (&$matches) {
                        $matches[$product->is_active ? 'active' : 'inactive'][] = $product->id;
                    });
            }
        }

        return $matches;
    }

    /**
     * Deleted with plain queries rather than one model at a time: the
     * per-row Sheet sync observer would otherwise make one API call per
     * product and blow Google's quota. Variants, wishlists, reviews and
     * cart items go with each product via their foreign keys; order
     * history keeps its rows (its variant link is just cleared).
     *
     * @param  array<int, int>  $productIds
     */
    public function delete(array $productIds): int
    {
        if ($productIds === []) {
            return 0;
        }

        $variantIds = [];
        $imagePaths = [];
        foreach (array_chunk($productIds, self::ID_CHUNK_SIZE) as $chunk) {
            array_push($variantIds, ...ProductVariant::whereIn('product_id', $chunk)->pluck('id')->all());

            // No model events here, so ProductDescriptionImageObserver won't run.
            $products = Product::whereIn('id', $chunk)
                ->whereAny(['description', 'page_sections'], 'like', '%'.DescriptionImageCleaner::DIRECTORY.'%')
                ->get(['description', 'page_sections']);
            array_push($imagePaths, ...$this->descriptionImages->pathsIn($products->map(fn (Product $product) => $product->description.$product->page_sections)->implode(' ')));
        }

        $deleted = DB::transaction(function () use ($productIds) {
            $deleted = 0;

            foreach (array_chunk($productIds, self::ID_CHUNK_SIZE) as $chunk) {
                VendorProductCandidate::whereIn('id', Product::whereIn('id', $chunk)->whereNotNull('vendor_product_candidate_id')->select('vendor_product_candidate_id'))
                    ->update(['status' => 'discarded']);

                $deleted += Product::whereIn('id', $chunk)->delete();
            }

            return $deleted;
        });

        $this->descriptionImages->deleteUnused($imagePaths);
        $this->removeFromSyncSheet($productIds, $variantIds);

        return $deleted;
    }

    /**
     * @param  array<int, int>  $productIds
     * @param  array<int, int>  $variantIds
     */
    private function removeFromSyncSheet(array $productIds, array $variantIds): void
    {
        if (! $this->sheets->configured()) {
            return;
        }

        try {
            $this->sheets->bulkDeleteVariants($variantIds);
            $this->sheets->bulkDeleteProducts($productIds);
        } catch (\Throwable $e) {
            Log::error('Google Sheets sync: failed to remove deleted catalog products.', [
                'count' => count($productIds),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
