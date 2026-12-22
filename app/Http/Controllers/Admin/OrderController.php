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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Request $request): View
    {
        $orders = Order::query()
            ->with('vendorOrders', 'items')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($q2) => $q2
                ->where('order_number', 'like', '%'.$request->string('q').'%')
                ->orWhere('shipping_name', 'like', '%'.$request->string('q').'%')
            ))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.orders.index', compact('orders'));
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
