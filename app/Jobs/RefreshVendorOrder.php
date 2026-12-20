<?php

namespace App\Jobs;

use App\Models\VendorOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a vendor order's status and tracking again, because the vendor says
 * it changed.
 */
class RefreshVendorOrder implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The hourly sync follows anyway. */
    public int $tries = 1;

    /** Releases the order should a waiting job ever be lost. */
    public int $uniqueFor = 3600;

    public function __construct(public int $vendorOrderId) {}

    public function uniqueId(): string
    {
        return (string) $this->vendorOrderId;
    }

    public function handle(FulfillmentEngine $engine): void
    {
        $vendorOrder = VendorOrder::find($this->vendorOrderId);

        if ($vendorOrder !== null) {
            $engine->refreshVendorOrder($vendorOrder);
        }
    }
}
