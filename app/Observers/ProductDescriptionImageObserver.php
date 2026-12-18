<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\Images\DescriptionImageCleaner;
use Illuminate\Support\Facades\DB;

/**
 * Removes description images from the server when an edit drops them or their
 * product is deleted. Waits for the DB commit, so a save that gets rolled
 * back never loses its images.
 */
class ProductDescriptionImageObserver
{
    public function __construct(private readonly DescriptionImageCleaner $cleaner) {}

    public function updated(Product $product): void
    {
        if ($product->wasChanged('description')) {
            $this->clean(array_diff(
                $this->cleaner->pathsIn($product->getOriginal('description')),
                $this->cleaner->pathsIn($product->description),
            ));
        }
    }

    public function deleted(Product $product): void
    {
        $this->clean($this->cleaner->pathsIn($product->getOriginal('description')));
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function clean(array $paths): void
    {
        if ($paths !== []) {
            DB::afterCommit(fn () => $this->cleaner->deleteUnused($paths));
        }
    }
}
