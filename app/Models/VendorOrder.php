<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'order_id', 'vendor', 'internal_reference', 'vendor_external_order_id', 'status', 'submitted_at',
    'vendor_status', 'tracking_number', 'shipped_at', 'tracking_synced_at',
])]
class VendorOrder extends Model
{
    /** Vendors whose orders are created unpaid, for an admin to pay by hand. */
    public const PAID_BY_HAND = ['cj', 'aliexpress'];

    /** What CJ and AliExpress call an order nobody has paid for yet. */
    private const UNPAID_STATUSES = ['CREATED', 'IN_CART', 'UNPAID', 'PLACE_ORDER_SUCCESS'];

    private const CANCELLED_STATUSES = ['CANCELLED', 'CANCELED', 'TRASH', 'IN_CANCEL'];

    private const FINISHED_STATUSES = ['DELIVERED', 'FULFILLED', 'ARCHIVED', 'FINISH'];

    /** Older orders are history, not something to act on. */
    private const FOLLOW_UP_DAYS = 60;

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'shipped_at' => 'datetime',
            'tracking_synced_at' => 'datetime',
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
     * The packages this order ships in. `tracking_number` lists all their
     * numbers.
     *
     * @return HasMany<VendorShipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(VendorShipment::class);
    }

    /**
     * The vendor's own order IDs: AliExpress makes one per seller.
     *
     * @return list<string>
     */
    public function externalOrderIds(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', (string) $this->vendor_external_order_id))));
    }

    /**
     * At least one per vendor order ID; a seller can still send more.
     */
    public function expectedPackageCount(): int
    {
        return max(1, count($this->externalOrderIds()), $this->shipments->count());
    }

    public function missingPackageCount(): int
    {
        return $this->expectedPackageCount() - $this->shipments->count();
    }

    /**
     * @return HasMany<FulfillmentAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(FulfillmentAttempt::class);
    }

    /**
     * Not known to be paid: the vendor says so, or its status could never
     * be read.
     *
     * @param  Builder<VendorOrder>  $query
     */
    public function scopeAwaitingPayment(Builder $query): void
    {
        $this->scopeUnshipped($query);
        $query->whereIn('vendor', self::PAID_BY_HAND)
            ->where(fn (Builder $query) => $query->whereNull('vendor_status')->orWhereIn('vendor_status', self::UNPAID_STATUSES));
    }

    /**
     * Paid, as far as known, but not shipped yet.
     *
     * @param  Builder<VendorOrder>  $query
     */
    public function scopeAwaitingTracking(Builder $query): void
    {
        $closed = [...self::UNPAID_STATUSES, ...self::CANCELLED_STATUSES, ...self::FINISHED_STATUSES];

        $this->scopeUnshipped($query);
        $query->where(fn (Builder $query) => $query
            ->whereNotIn('vendor_status', [...$closed, ...array_map(strtolower(...), $closed)])
            ->orWhere(fn (Builder $query) => $query->whereNull('vendor_status')->whereNotIn('vendor', self::PAID_BY_HAND)));
    }

    /**
     * @param  Builder<VendorOrder>  $query
     */
    public function scopeUnshipped(Builder $query): void
    {
        $query->where('status', 'submitted')
            ->whereNull('tracking_number')
            ->where('submitted_at', '>=', now()->subDays(self::FOLLOW_UP_DAYS))
            ->whereHas('order', fn (Builder $order) => $order->where('status', 'paid'));
    }

    /**
     * AliExpress also reports an order that was closed unpaid as finished.
     */
    public function isCancelledByVendor(): bool
    {
        $status = strtoupper((string) $this->vendor_status);

        return in_array($status, self::CANCELLED_STATUSES, true)
            || ($this->vendor === 'aliexpress' && $status === 'FINISH' && blank($this->tracking_number));
    }
}
