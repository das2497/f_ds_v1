{{-- One package of $vendorOrder: a new one when $shipment is null. --}}
<form action="{{ $shipment ? route('admin.vendor-shipments.update', $shipment) : route('admin.vendor-orders.shipments.store', $vendorOrder) }}" method="POST" class="mt-2 d-grid gap-2">
    @csrf
    @if ($shipment)
        @method('PUT')
    @endif
    <input type="text" name="tracking_number" class="form-control form-control-sm" placeholder="Tracking number" aria-label="Tracking number" value="{{ $shipment?->tracking_number }}" required maxlength="100">
    <input type="text" name="carrier" class="form-control form-control-sm" placeholder="Carrier (optional), e.g. USPS" aria-label="Carrier" value="{{ $shipment?->carrier }}" maxlength="100">
    <input type="url" name="tracking_url" class="form-control form-control-sm" placeholder="Tracking link (optional) — 17TRACK is used if empty" aria-label="Tracking link" value="{{ $shipment?->tracking_url }}" maxlength="1000">
    @if ($vendorOrder->items->count() > 1)
        <div class="small">
            <div class="text-muted-slate">Items in this package (optional, shown to the customer)</div>
            @foreach ($vendorOrder->items as $item)
                <label class="d-flex gap-2 align-items-start">
                    <input type="checkbox" name="order_item_ids[]" value="{{ $item->order_item_id }}" class="form-check-input flex-shrink-0" @checked(in_array($item->order_item_id, $shipment?->order_item_ids ?? []))>
                    <span>{{ $item->orderItem?->product_title }}</span>
                </label>
            @endforeach
        </div>
    @endif
    <button type="submit" class="btn btn-sm btn-accent">Save tracking</button>
</form>
@if ($shipment && blank($shipment->vendor_tracking_number))
    <form action="{{ route('admin.vendor-shipments.destroy', $shipment) }}" method="POST" class="mt-2" onsubmit="return confirm('Remove this package? The customer may already have been emailed its number.')">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-sm btn-outline-danger w-100">Remove package</button>
    </form>
@endif
