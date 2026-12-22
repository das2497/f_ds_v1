<?php

namespace App\Services\Fulfillment;

use App\Mail\OrderShippedMail;
use App\Mail\OrderTrackingMail;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\VendorOrder;
use App\Models\VendorShipment;
use App\Services\Alerts\AdminAlerts;
use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\CJService;
use App\Services\Vendor\PrintfulService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * 2-hour hold state machine (1_0.txt §4):
 *  - submitReadyOrders() is what the scheduled VendorSyncJob calls every
 *    run — it only touches orders whose release_at has passed, inside a
 *    row lock, so a concurrent cancellation can never slip through.
 *  - submitVendorOrder() never blind-retries: it checks the vendor for an
 *    existing order under our internal_reference first, and never
 *    re-submits a VendorOrder already marked "submitted".
 */
class FulfillmentEngine
{
    public function __construct(
        private readonly VendorRouter $router,
        private readonly PrintfulService $printful,
        private readonly CJService $cj,
        private readonly AliExpressService $aliExpress,
        private readonly AdminAlerts $alerts,
    ) {}

    /**
     * Find every paid order whose hold has expired and route + submit it.
     * Safe to call repeatedly (e.g. every scheduler tick) — already-routed
     * orders are skipped via the vendor_orders existence check.
     */
    public function submitReadyOrders(): int
    {
        $submitted = 0;

        Order::where('status', 'paid')
            ->where('release_at', '<=', now())
            ->doesntHave('vendorOrders')
            ->orderBy('release_at')
            ->chunkById(20, function ($orders) use (&$submitted) {
                foreach ($orders as $order) {
                    try {
                        if ($this->routeAndSubmit($order)) {
                            $submitted++;
                        }
                    } catch (\Throwable $e) {
                        // One bad order (e.g. an unroutable vendor, a DB
                        // constraint violation) must never abort the whole
                        // scheduled run — every other ready order behind it
                        // in this chunk still needs to go out.
                        Log::error('Order routing/submission failed', [
                            'order_id' => $order->id,
                            'message' => $e->getMessage(),
                        ]);
                        $this->alerts->orderRoutingFailed($order, $e->getMessage());
                    }
                }
            });

        return $submitted;
    }

    /**
     * Routes one order's items into VendorOrders and submits each — locked
     * so a cancellation racing against this exact moment always wins.
     */
    public function routeAndSubmit(Order $order): bool
    {
        $vendorOrders = DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'paid' || $locked->cancelled_at) {
                return null;
            }

            if (! $locked->release_at || $locked->release_at->isFuture()) {
                return null;
            }

            return $this->router->routeOrder($locked);
        });

        if ($vendorOrders !== null) {
            $manualItems = $order->items->reject(fn ($item) => in_array($item->source_vendor, VendorRouter::ROUTABLE_VENDORS, true));

            if ($manualItems->isNotEmpty()) {
                $this->alerts->manualFulfillmentNeeded($order, $manualItems);
            }
        }

        // Null: order is no longer eligible (cancelled, hold not yet up).
        // Empty collection: every item's source_vendor has no automated
        // integration, so there is nothing to submit — not an error, but
        // not a submission either.
        if (! $vendorOrders || $vendorOrders->isEmpty()) {
            return false;
        }

        foreach ($vendorOrders as $vendorOrder) {
            $this->submitVendorOrder($vendorOrder);
        }

        $this->notifyIfFullySubmitted($order);

        return true;
    }

    /**
     * Fires the "shipped" lifecycle email exactly once, the first time
     * every vendor order for this order has been accepted — safe to call
     * after any retry (including from the admin Force Retry action), since
     * the DB-guarded update only lets one caller ever win the send.
     */
    public function notifyIfFullySubmitted(Order $order): void
    {
        $order->loadMissing('vendorOrders');

        $fullySubmitted = $order->vendorOrders->isNotEmpty()
            && $order->vendorOrders->every(fn ($vo) => $vo->status === 'submitted');

        if (! $fullySubmitted) {
            return;
        }

        $won = Order::where('id', $order->id)->whereNull('shipped_notified_at')->update(['shipped_notified_at' => now()]);

        if ($won) {
            Mail::to($order->email)->queue(new OrderShippedMail($order));
        }
    }

    /**
     * Vendor states after which nothing about the shipment changes any
     * more, so the order stops being polled.
     */
    private const FINAL_VENDOR_STATUSES = ['DELIVERED', 'CANCELLED', 'CANCELED', 'FULFILLED', 'ARCHIVED', 'FINISH'];

    /**
     * Polls the vendor for status + tracking on recently submitted orders
     * that haven't reached a final state. Bounded per run (CJ allows one
     * request a second) and each order is re-checked at most hourly.
     */
    public function syncTracking(int $limit = 20): int
    {
        $updated = 0;

        VendorOrder::where('status', 'submitted')
            ->where('submitted_at', '>=', now()->subDays(60))
            ->where(fn ($query) => $query->whereNull('vendor_status')->orWhereNotIn('vendor_status', self::FINAL_VENDOR_STATUSES))
            ->where(fn ($query) => $query->whereNull('tracking_synced_at')->orWhere('tracking_synced_at', '<=', now()->subHour()))
            ->orderByRaw('tracking_synced_at is not null, tracking_synced_at')
            ->limit($limit)
            ->get()
            ->each(function (VendorOrder $vendorOrder) use (&$updated) {
                if ($this->refreshVendorOrder($vendorOrder)) {
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * Asks the vendor for one order's status and tracking.
     *
     * @return bool whether anything changed
     */
    public function refreshVendorOrder(VendorOrder $vendorOrder): bool
    {
        $service = match ($vendorOrder->vendor) {
            'printful' => $this->printful,
            'cj' => $this->cj,
            'aliexpress' => $this->aliExpress,
            default => null,
        };

        $vendorOrder->update(['tracking_synced_at' => now()]);

        if (! $service || ! $service->configured()) {
            return false;
        }

        try {
            $tracking = $service->getTracking($vendorOrder->internal_reference, $vendorOrder->vendor_external_order_id);
        } catch (\Throwable $e) {
            Log::warning('Tracking sync failed', ['vendor_order_id' => $vendorOrder->id, 'message' => $e->getMessage()]);

            return false;
        }

        return $tracking !== null && $this->recordTracking($vendorOrder, $tracking);
    }

    /**
     * Saves what the vendor reported: its order status, and one shipment per
     * package. A package seen for the first time emails the customer.
     *
     * @param  array{vendor_status?: ?string, packages?: list<array{external_order_id: ?string, tracking_number: string, carrier: ?string, tracking_url: ?string, product_ids?: list<string>}>}  $tracking
     * @return bool whether anything changed
     */
    public function recordTracking(VendorOrder $vendorOrder, array $tracking): bool
    {
        $hasNewStatus = false;

        $changed = DB::transaction(function () use ($vendorOrder, $tracking, &$hasNewStatus) {
            $this->lockVendorOrder($vendorOrder);

            $changed = $this->savePackages($vendorOrder, $tracking['packages'] ?? []);

            if (filled($tracking['vendor_status'] ?? null)) {
                $vendorOrder->vendor_status = trim((string) $tracking['vendor_status']);
            }

            $hasNewStatus = $vendorOrder->isDirty('vendor_status');

            return $this->saveTrackingSummary($vendorOrder) || $changed;
        });

        if ($hasNewStatus && $vendorOrder->isCancelledByVendor()) {
            $this->alerts->vendorOrderCancelled($vendorOrder);
        }

        $this->notifyNewShipments($vendorOrder);

        return $changed;
    }

    /**
     * Saves a package an admin typed in, or corrected. The sync only fills in
     * its blanks from then on.
     *
     * @param  array{tracking_number: string, carrier?: ?string, tracking_url?: ?string, order_item_ids?: ?list<int>}  $details
     */
    public function saveManualShipment(VendorOrder $vendorOrder, array $details, ?VendorShipment $shipment = null): void
    {
        DB::transaction(function () use ($vendorOrder, $details, $shipment) {
            $this->lockVendorOrder($vendorOrder);

            $shipment ??= $vendorOrder->shipments()->make(['shipped_at' => now()]);
            $shipment->fill([...$details, 'edited_by_admin' => true])->save();

            $this->saveTrackingSummary($vendorOrder);
        });

        $this->notifyNewShipments($vendorOrder);
    }

    public function removeShipment(VendorShipment $shipment): void
    {
        DB::transaction(function () use ($shipment) {
            $vendorOrder = $shipment->vendorOrder;
            $this->lockVendorOrder($vendorOrder);
            $shipment->delete();
            $this->saveTrackingSummary($vendorOrder);
        });
    }

    /**
     * The hourly sync, a vendor webhook and an admin can all save tracking at
     * the same moment.
     */
    private function lockVendorOrder(VendorOrder $vendorOrder): void
    {
        VendorOrder::whereKey($vendorOrder->id)->lockForUpdate()->first();
    }

    /**
     * @param  list<array{external_order_id: ?string, tracking_number: string, carrier: ?string, tracking_url: ?string, product_ids?: list<string>}>  $packages
     */
    private function savePackages(VendorOrder $vendorOrder, array $packages): bool
    {
        $packages = collect($packages)->unique('tracking_number');
        $shipments = $vendorOrder->shipments()->get();
        $changed = false;

        $find = fn (string $number) => $shipments->firstWhere('vendor_tracking_number', $number)
            ?? $shipments->firstWhere('tracking_number', $number);

        foreach ($packages as $package) {
            $number = $package['tracking_number'];
            $shipment = $find($number);

            // The vendor swapped the number of a package it reported before.
            $shipment ??= $shipments->first(fn (VendorShipment $known) => ! $known->edited_by_admin
                && $known->vendor_external_order_id === $package['external_order_id']
                && ! $packages->contains('tracking_number', $known->vendor_tracking_number ?? $known->tracking_number));

            if ($shipment === null) {
                $shipment = $vendorOrder->shipments()->make(['shipped_at' => now()]);
                $shipments->push($shipment);
            }

            $reported = [
                'tracking_number' => $number,
                'carrier' => $package['carrier'],
                'tracking_url' => $package['tracking_url'],
                'order_item_ids' => $this->orderItemIdsFor($vendorOrder, $package['product_ids'] ?? []),
            ];

            foreach ($reported as $field => $value) {
                if (filled($value) && (! $shipment->edited_by_admin || blank($shipment->{$field}))) {
                    $shipment->{$field} = $value;
                }
            }

            $shipment->vendor_tracking_number = $number;
            $shipment->vendor_external_order_id = $package['external_order_id'];

            if ($shipment->isDirty()) {
                $shipment->save();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * The order items bought from these AliExpress listings.
     *
     * @param  list<string>  $productIds
     * @return list<int>|null
     */
    private function orderItemIdsFor(VendorOrder $vendorOrder, array $productIds): ?array
    {
        if ($productIds === [] || $vendorOrder->vendor !== 'aliexpress') {
            return null;
        }

        $ids = $vendorOrder->items()->with('orderItem.variant')->get()
            ->filter(fn ($item) => collect(AliExpressService::orderOptionsFor($item->orderItem?->variant))
                ->pluck('product_id')
                ->intersect($productIds)
                ->isNotEmpty())
            ->pluck('order_item_id')
            ->all();

        return $ids === [] ? null : $ids;
    }

    private function saveTrackingSummary(VendorOrder $vendorOrder): bool
    {
        $shipments = $vendorOrder->shipments()->orderBy('id')->get();
        $vendorOrder->setRelation('shipments', $shipments);

        $vendorOrder->tracking_number = $shipments->isEmpty() ? null : mb_substr($shipments->implode('tracking_number', ','), 0, 255);
        $vendorOrder->shipped_at = $shipments->min('shipped_at');

        $changed = $vendorOrder->isDirty();
        $vendorOrder->save();

        return $changed;
    }

    /**
     * One email per package, and never a second one for the same package.
     */
    private function notifyNewShipments(VendorOrder $vendorOrder): void
    {
        foreach ($vendorOrder->shipments()->whereNull('notified_at')->orderBy('id')->get() as $shipment) {
            $won = VendorShipment::whereKey($shipment->id)->whereNull('notified_at')->update(['notified_at' => now()]);

            if ($won) {
                Mail::to($vendorOrder->order->email)->queue(new OrderTrackingMail($vendorOrder->order, $shipment->refresh()));
            }
        }
    }

    public function submitVendorOrder(VendorOrder $vendorOrder): void
    {
        // Never re-submit — this is the duplicate-order guard.
        if ($vendorOrder->status === 'submitted') {
            return;
        }

        $this->attemptSubmission($vendorOrder);

        if ($vendorOrder->status === 'submitted') {
            $this->alerts->vendorPaymentDue($vendorOrder);
        } else {
            $this->alerts->vendorOrderFailed($vendorOrder, $vendorOrder->attempts()->latest('id')->value('error_message'));
        }
    }

    private function attemptSubmission(VendorOrder $vendorOrder): void
    {
        $attemptNumber = $vendorOrder->attempts()->count() + 1;

        // Defensive: VendorRouter only ever creates 'printful'/'cj' rows, but
        // this guards against ever silently sending some future vendor's
        // order to CJ's API by accident if that ever changes.
        $service = match ($vendorOrder->vendor) {
            'printful' => $this->printful,
            'cj' => $this->cj,
            'aliexpress' => $this->aliExpress,
            default => null,
        };

        if (! $service) {
            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'skipped',
                'error_message' => "No automated vendor integration for \"{$vendorOrder->vendor}\" — needs manual fulfillment.",
            ]);

            return;
        }

        // A variant can go out of stock any time during the 2-hour hold.
        // Caught here, before ever calling the vendor API, so the failure
        // reason is unambiguous rather than whatever the vendor happens to
        // return — surfaces in the admin Retry Console for manual refund.
        $outOfStockItem = $vendorOrder->items()->with('orderItem.variant')->get()
            ->first(fn ($item) => $item->orderItem->variant && $item->orderItem->variant->stock_status === 'out_of_stock');

        if ($outOfStockItem) {
            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'failed',
                'error_message' => "\"{$outOfStockItem->orderItem->product_title}\" ({$outOfStockItem->orderItem->sku}) is now out of stock — needs manual refund or substitution.",
            ]);

            $vendorOrder->update(['status' => 'failed']);

            return;
        }

        // Printful rejects any line without a print file — say exactly which
        // item needs a design instead of sending a request bound to fail.
        $missingDesignItem = $vendorOrder->vendor === 'printful'
            ? $vendorOrder->items()->with('orderItem.variant')->get()->first(
                fn ($item) => ! ProductVariant::designHasPrintFile($item->orderItem->design_data ?? $item->orderItem->variant?->design_data)
            )
            : null;

        if ($missingDesignItem) {
            $label = trim("{$missingDesignItem->orderItem->product_title} / {$missingDesignItem->orderItem->variant_option_label}", ' /');

            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'failed',
                'error_message' => "No design for \"{$label}\" — Printful needs a print file. Add a design to this variant on the product's edit page, then Force Retry.",
            ]);

            $vendorOrder->update(['status' => 'failed']);

            return;
        }

        if (! $service->configured()) {
            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'skipped',
                'error_message' => ucfirst($vendorOrder->vendor).' API credentials are not configured yet.',
            ]);

            return;
        }

        try {
            // Idempotent re-check: a prior attempt may have timed out after
            // the vendor actually accepted the order, so check by our own
            // internal_reference before ever creating a new one.
            $existing = $service->findOrderByExternalId($vendorOrder->internal_reference);

            $result = $existing ?? $service->createOrder(
                $vendorOrder->internal_reference,
                $this->vendorItemsPayload($vendorOrder),
                $this->shippingAddressPayload($vendorOrder->order, $vendorOrder->vendor),
            );

            $vendorOrder->update([
                'vendor_external_order_id' => (string) ($result['id'] ?? $result['orderId'] ?? $result['external_id'] ?? ''),
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => $existing ? 'recovered' : 'success',
                'response_payload' => $result,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Vendor order submission failed', [
                'vendor_order_id' => $vendorOrder->id,
                'vendor' => $vendorOrder->vendor,
                'message' => $e->getMessage(),
            ]);

            $vendorOrder->attempts()->create([
                'attempt_number' => $attemptNumber,
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            $vendorOrder->update(['status' => 'failed']);
        }
    }

    /**
     * @return array<int, array{vendor_sku: ?string, quantity: int, files?: array<int, array{type: string, url: string}>, product_id?: ?string, label?: string, options?: array<int, array{product_id: string, vendor_sku: string}>}>
     */
    private function vendorItemsPayload(VendorOrder $vendorOrder): array
    {
        return $vendorOrder->items()
            ->with('orderItem.variant.product.vendorProductCandidate')
            ->get()
            ->map(function ($item) use ($vendorOrder) {
                $payload = [
                    // The vendor's own variant identifier (CJ's `vid`,
                    // Printful's catalog `variant_id`) — not our internal
                    // SKU, which the vendor has never heard of. Falls back
                    // to the internal SKU only if a variant was somehow
                    // never linked, matching this method's prior behavior.
                    'vendor_sku' => $item->orderItem->variant?->vendor_sku ?? $item->orderItem->sku,
                    'quantity' => $item->quantity,
                ];

                // A customer-customized line carries its own design on the
                // order item (distinct per order, since different buyers of
                // the same variant can submit different artwork); an
                // admin-curated catalog item has no order-item design at
                // all and falls back to the one saved on the variant.
                $designData = $item->orderItem->design_data ?? $item->orderItem->variant?->design_data;

                if ($vendorOrder->vendor === 'printful' && $designData) {
                    $payload['files'] = $this->printful->buildOrderFiles($designData);
                }

                if ($vendorOrder->vendor === 'aliexpress') {
                    // vendor_sku is the AliExpress sku_id (set by "Sync from
                    // AliExpress API"); never fall back to our internal SKU.
                    $payload['vendor_sku'] = $item->orderItem->variant?->vendor_sku;
                    $payload['product_id'] = AliExpressService::productIdForVariant($item->orderItem->variant);
                    // Its SKU on every listing of the product, best first,
                    // so a sold-out primary falls back to a backup.
                    $payload['options'] = AliExpressService::orderOptionsFor($item->orderItem->variant);
                    $payload['label'] = trim("{$item->orderItem->product_title} / {$item->orderItem->variant_option_label}", ' /');
                }

                return $payload;
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingAddressPayload(Order $order, string $vendor): array
    {
        $address = [
            'name' => $order->shipping_name,
            'address1' => $order->shipping_address_line1,
            'address2' => $order->shipping_address_line2,
            'city' => $order->shipping_city,
            'state_code' => $order->shipping_state,
            'zip' => $order->shipping_zip,
            'country_code' => $order->shipping_country,
        ];

        // AliExpress's address check wants a phone, and its delivery option
        // depends on the speed paid for; the others are sent the exact
        // shape they always were.
        if ($vendor === 'aliexpress') {
            $address['phone'] = $order->phone;
            // An express order ships with AliExpress's fastest option, as quoted.
            $address['shipping_method'] = $order->shipping_method;
        }

        return $address;
    }
}
