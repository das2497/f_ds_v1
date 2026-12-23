<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\VendorOrder;
use App\Models\VendorShipment;
use App\Rules\FullName;
use App\Rules\UsPhoneNumber;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\OrderQueuePreferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OrderController extends Controller
{
    /**
     * Queue states the status filter offers beyond the raw order statuses,
     * matching the badges Order::displayStatus() shows.
     *
     * @var array<string, string>
     */
    public const STATUS_FILTERS = [
        'pending_payment' => 'Pending Payment',
        'paid' => 'Paid (all)',
        'hold' => 'Hold',
        'processing' => 'Processing',
        'failed' => 'Failed Retry',
        'submitted' => 'Vendor Submitted',
        'cancelled' => 'Cancelled',
        'refunded' => 'Refunded',
    ];

    /**
     * @var array<string, string>
     */
    public const VENDOR_FILTERS = [
        'cj' => 'CJDropshipping',
        'aliexpress' => 'AliExpress',
        'printful' => 'Printful',
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUS_FILTERS))],
            'vendor' => ['nullable', Rule::in(array_keys(self::VENDOR_FILTERS))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'total_min' => ['nullable', 'numeric', 'min:0'],
            'total_max' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', Rule::in(array_keys(OrderQueuePreferences::COLUMNS))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in(OrderQueuePreferences::PAGE_SIZES)],
        ]);

        $preferences = new OrderQueuePreferences($request->user());
        $sortColumn = OrderQueuePreferences::COLUMNS[$filters['sort'] ?? '']['sort'] ?? null;
        $direction = $filters['direction'] ?? 'desc';

        $orders = Order::query()
            ->with('vendorOrders', 'items', 'refunds')
            ->when($filters['q'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $inner) => $inner
                ->where('order_number', 'like', "%{$search}%")
                ->orWhere('shipping_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
            ))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $this->filterByQueueStatus($query, $status))
            ->when($filters['vendor'] ?? null, fn (Builder $query, string $vendor) => $query->whereHas('items', fn (Builder $items) => $items->where('source_vendor', $vendor)))
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when(filled($filters['total_min'] ?? null), fn (Builder $query) => $query->where('total', '>=', $filters['total_min']))
            ->when(filled($filters['total_max'] ?? null), fn (Builder $query) => $query->where('total', '<=', $filters['total_max']))
            ->when($sortColumn, fn (Builder $query) => $query->orderBy($sortColumn, $direction))
            ->orderBy('id', $sortColumn ? $direction : 'desc')
            ->paginate((int) ($filters['per_page'] ?? $preferences->pageSize()))
            ->withQueryString();

        return view('admin.orders.index', [
            'orders' => $orders,
            'columns' => $preferences->columns(),
            'allColumns' => $preferences->orderedAllColumns(),
            'pageSize' => $preferences->pageSize(),
            'sort' => $sortColumn ? $filters['sort'] : null,
            'direction' => $direction,
            'activeFilterCount' => collect(['vendor', 'date_from', 'date_to', 'total_min', 'total_max'])
                ->filter(fn (string $key) => filled($filters[$key] ?? null))->count(),
        ]);
    }

    /**
     * Saves which Order Queue columns this admin sees, their order and the
     * page size, or puts them back to the defaults.
     */
    public function updateQueuePreferences(Request $request): RedirectResponse
    {
        $preferences = new OrderQueuePreferences($request->user());

        if ($request->boolean('reset')) {
            $preferences->reset();

            return back()->with('status', 'Order Queue layout reset to the default.');
        }

        $validated = $request->validate([
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['string', Rule::in(array_keys(OrderQueuePreferences::COLUMNS))],
            'per_page' => ['required', 'integer', Rule::in(OrderQueuePreferences::PAGE_SIZES)],
        ]);

        $preferences->save($validated['columns'], (int) $validated['per_page']);

        return back()->with('status', 'Order Queue layout saved.');
    }

    /**
     * Removes the order and everything stored with it (items, payment
     * record, vendor orders, shipments, refunds, notes). Nothing is undone
     * outside this store: a vendor that already has the order still ships
     * it, and Stripe keeps the payment.
     */
    public function destroy(Request $request, Order $order): RedirectResponse
    {
        abort_unless(config('store.order_deletion'), 403, 'Order deletion is turned off.');

        $request->validate([
            'confirm_order_number' => ['required', 'string', Rule::in([$order->order_number])],
        ], [
            'confirm_order_number.in' => 'Type the order number exactly to delete it.',
            'confirm_order_number.required' => 'Type the order number to delete it.',
        ]);

        $summary = sprintf(
            'Order #%s — %s, $%s, %s, %s',
            $order->order_number,
            $order->shipping_name,
            number_format((float) $order->total, 2),
            $order->displayStatus()['label'],
            $order->created_at->format('Y-m-d'),
        );

        $order->delete();

        AuditLog::record('Order Deleted', $summary);

        return redirect()->route('admin.orders')->with('status', "Order #{$order->order_number} deleted.");
    }

    /**
     * Deletes the selected orders the same way destroy() does one, after
     * the admin types DELETE.
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        abort_unless(config('store.order_deletion'), 403, 'Order deletion is turned off.');

        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:'.max(OrderQueuePreferences::PAGE_SIZES)],
            'ids.*' => ['integer'],
            'confirm_text' => ['required', 'string', Rule::in(['DELETE'])],
        ], [
            'ids.required' => 'Select at least one order to delete.',
            'confirm_text.required' => 'Type DELETE to delete the selected orders.',
            'confirm_text.in' => 'Type DELETE, in capitals, to delete the selected orders.',
        ]);

        $orders = Order::with('vendorOrders')->whereIn('id', $validated['ids'])->get();

        if ($orders->isEmpty()) {
            return back()->withErrors(['ids' => 'None of the selected orders exist any more.']);
        }

        $summary = $orders->map(fn (Order $order) => sprintf(
            '#%s (%s, $%s, %s)',
            $order->order_number,
            $order->shipping_name,
            number_format((float) $order->total, 2),
            $order->displayStatus()['label'],
        ))->implode('; ');

        DB::transaction(fn () => Order::whereIn('id', $orders->modelKeys())->get()->each->delete());

        $count = $orders->count();
        AuditLog::record('Order Deleted', "{$count} deleted in bulk: {$summary}");

        return redirect()->route('admin.orders', $request->only(['q', 'status', 'vendor', 'date_from', 'date_to', 'total_min', 'total_max', 'sort', 'direction', 'per_page']))
            ->with('status', "{$count} ".Str::plural('order', $count).' deleted.');
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterByQueueStatus(Builder $query, string $status): void
    {
        $released = fn (Builder $q) => $q->whereNull('release_at')->orWhere('release_at', '<=', now());

        match ($status) {
            'hold' => $query->where('status', 'paid')->where('release_at', '>', now()),
            'failed' => $query->where('status', 'paid')->where($released)
                ->whereHas('vendorOrders', fn (Builder $vo) => $vo->where('status', 'failed')),
            'submitted' => $query->where('status', 'paid')->where($released)
                ->whereHas('vendorOrders')
                ->whereDoesntHave('vendorOrders', fn (Builder $vo) => $vo->where('status', '!=', 'submitted')),
            'processing' => $query->where('status', 'paid')->where($released)
                ->whereDoesntHave('vendorOrders', fn (Builder $vo) => $vo->where('status', 'failed'))
                ->where(fn (Builder $q) => $q->whereDoesntHave('vendorOrders')
                    ->orWhereHas('vendorOrders', fn (Builder $vo) => $vo->where('status', '!=', 'submitted'))),
            default => $query->where('status', $status),
        };
    }

    public function show(Order $order): View
    {
        $order->load(['items.variant', 'vendorOrders.items.orderItem', 'vendorOrders.shipments', 'vendorOrders.attempts', 'payment', 'refunds', 'user', 'notes.user']);

        return view('admin.orders.show', compact('order'));
    }

    public function storeNote(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $order->notes()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['body'],
        ]);

        AuditLog::record('Order Note Added', "Order #{$order->order_number}");

        return back()->with('status', 'Note added.');
    }

    /**
     * Corrects the recipient details a vendor rejected, so the order can be
     * retried. Totals are left alone: the customer has already paid them.
     */
    public function updateShipping(Request $request, Order $order): RedirectResponse
    {
        if (! $order->canEditShippingDetails()) {
            return back()->with('error', 'The shipping details of this order can no longer be changed.');
        }

        $needsPhone = $order->items()->where('source_vendor', 'aliexpress')->exists();

        $validated = $request->validateWithBag('shipping', [
            'shipping_name' => ['required', 'string', 'max:255', new FullName],
            'phone' => $needsPhone
                ? ['required', 'string', 'max:30', new UsPhoneNumber]
                : ['nullable', 'string', 'max:30'],
            'shipping_address_line1' => ['required', 'string', 'min:5', 'max:255'],
            'shipping_address_line2' => ['nullable', 'string', 'max:255'],
            'shipping_city' => ['required', 'string', 'max:100'],
            'shipping_state' => ['required', Rule::in(Order::US_STATES)],
            'shipping_zip' => ['required', 'string', 'max:10'],
        ]);

        $order->update($validated);

        AuditLog::record('Order Shipping Details Updated', "Order #{$order->order_number}");

        return back()->with('status', $order->vendorOrders->contains('status', 'failed')
            ? 'Shipping details saved — click Force Retry to send the order again.'
            : 'Shipping details saved.');
    }

    public function retryVendorOrder(VendorOrder $vendorOrder, FulfillmentEngine $engine): RedirectResponse
    {
        $vendorOrder->update(['status' => 'pending']);
        $engine->submitVendorOrder($vendorOrder);
        $engine->notifyIfFullySubmitted($vendorOrder->order);

        return back()->with('status', 'Retry attempted — check the fulfillment log below.');
    }

    /**
     * Manual tracking entry, for when the vendor sync can't fetch it (or
     * got it wrong). One package at a time: each emails the customer once.
     */
    public function storeShipment(Request $request, VendorOrder $vendorOrder, FulfillmentEngine $engine): RedirectResponse
    {
        return $this->saveShipment($request, $vendorOrder, $engine);
    }

    public function updateShipment(Request $request, VendorShipment $shipment, FulfillmentEngine $engine): RedirectResponse
    {
        return $this->saveShipment($request, $shipment->vendorOrder, $engine, $shipment);
    }

    public function destroyShipment(VendorShipment $shipment, FulfillmentEngine $engine): RedirectResponse
    {
        if (filled($shipment->vendor_tracking_number)) {
            return back()->with('error', 'The vendor reported this package, so it would come back. Edit its number instead.');
        }

        $engine->removeShipment($shipment);

        AuditLog::record('Tracking Removed', "Order #{$shipment->vendorOrder->order->order_number} · {$shipment->tracking_number}");

        return back()->with('status', 'Package removed.');
    }

    private function saveShipment(Request $request, VendorOrder $vendorOrder, FulfillmentEngine $engine, ?VendorShipment $shipment = null): RedirectResponse
    {
        $validated = $request->validateWithBag('tracking', [
            'tracking_number' => [
                'required', 'string', 'max:100', 'not_regex:/[,;]/',
                Rule::unique('vendor_shipments')->where('vendor_order_id', $vendorOrder->id)->ignore($shipment),
            ],
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_url' => ['nullable', 'url:https', 'max:1000'],
            'order_item_ids' => ['nullable', 'array'],
            'order_item_ids.*' => ['integer', Rule::exists('vendor_order_items', 'order_item_id')->where('vendor_order_id', $vendorOrder->id)],
        ], [
            'tracking_number.not_regex' => 'Enter one tracking number per package.',
            'tracking_number.unique' => 'This order already has a package with that tracking number.',
        ]);

        $engine->saveManualShipment($vendorOrder, [
            'tracking_number' => $validated['tracking_number'],
            'carrier' => $validated['carrier'] ?? null,
            'tracking_url' => $validated['tracking_url'] ?? null,
            'order_item_ids' => array_map(intval(...), $validated['order_item_ids'] ?? []) ?: null,
        ], $shipment);

        AuditLog::record('Tracking Updated', "Order #{$vendorOrder->order->order_number} · {$vendorOrder->internal_reference}");

        return back()->with('status', 'Tracking saved.');
    }

    /**
     * Super-admin override for the 2-hour cancellation hold: ends the hold
     * now and submits to the vendor straight away instead of waiting for
     * the scheduled run. The release is done under a row lock with the
     * same eligibility rules routeAndSubmit() enforces, so a customer
     * cancellation landing at the same moment still wins.
     */
    public function releaseNow(Order $order, FulfillmentEngine $engine): RedirectResponse
    {
        $released = DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'paid' || $locked->cancelled_at
                || ! $locked->release_at || ! $locked->release_at->isFuture()
                || $locked->vendorOrders()->exists()) {
                return false;
            }

            $locked->update(['release_at' => now()]);

            return true;
        });

        if (! $released) {
            return back()->with('error', 'This order is not on hold any more, so there is nothing to release.');
        }

        AuditLog::record('Order Hold Released Early', "Order #{$order->order_number}");

        $submitted = $engine->routeAndSubmit($order->refresh());

        return back()->with('status', $submitted
            ? 'Hold released — the order was sent to the vendor. Check the fulfillment log below.'
            : 'Hold released, but nothing was sent to a vendor — these items have no automated vendor, so they need to be ordered by hand.');
    }

    public function retryQueue(): View
    {
        $failed = VendorOrder::with(['order', 'attempts'])
            ->withCount('attempts')
            ->where('status', 'failed')
            ->latest()
            ->get();

        return view('admin.orders.retry', compact('failed'));
    }
}
