<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * One package of a vendor order, with its own tracking number.
 */
#[Fillable([
    'vendor_order_id', 'vendor_external_order_id', 'tracking_number', 'vendor_tracking_number', 'carrier',
    'tracking_url', 'order_item_ids', 'edited_by_admin', 'shipped_at', 'notified_at',
])]
class VendorShipment extends Model
{
    protected function casts(): array
    {
        return [
            'order_item_ids' => 'array',
            'edited_by_admin' => 'boolean',
            'shipped_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<VendorOrder, $this>
     */
    public function vendorOrder(): BelongsTo
    {
        return $this->belongsTo(VendorOrder::class);
    }

    /**
     * What is in this package. Empty when that isn't known.
     *
     * @return Collection<int, OrderItem>
     */
    public function orderItems(): Collection
    {
        $items = $this->vendorOrder->items->map->orderItem->filter()->values();

        if (filled($this->order_item_ids)) {
            return $items->whereIn('id', $this->order_item_ids)->values();
        }

        return $items->count() === 1 || $this->vendorOrder->expectedPackageCount() === 1 ? $items : collect();
    }

    /**
     * Where the customer's "Track Package" button goes: the carrier link
     * the vendor gave us, or a universal 17TRACK lookup by number.
     */
    public function trackingLink(): string
    {
        if (filled($this->tracking_url) && str_starts_with($this->tracking_url, 'https://')) {
            return $this->tracking_url;
        }

        return 'https://t.17track.net/en#nums='.rawurlencode($this->tracking_number);
    }
}
