<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'order_id', 'vendor', 'internal_reference', 'vendor_external_order_id', 'status', 'submitted_at',
    'vendor_status', 'tracking_number', 'carrier', 'tracking_url', 'shipped_at', 'tracking_synced_at', 'tracking_notified_at',
])]
class VendorOrder extends Model
{
    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'shipped_at' => 'datetime',
            'tracking_synced_at' => 'datetime',
            'tracking_notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<VendorOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(VendorOrderItem::class);
    }

    /**
     * @return HasMany<FulfillmentAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(FulfillmentAttempt::class);
    }

    /**
     * Where the customer's "Track Package" button goes: the carrier link
     * the vendor gave us, or a universal 17TRACK lookup by number.
     */
    public function trackingLink(): ?string
    {
        if (blank($this->tracking_number)) {
            return null;
        }

        if (filled($this->tracking_url) && str_starts_with($this->tracking_url, 'https://')) {
            return $this->tracking_url;
        }

        return 'https://t.17track.net/en#nums='.rawurlencode($this->tracking_number);
    }
}
