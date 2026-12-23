@php $display = $order->displayStatus(); @endphp
<x-admin-layout :title="'Order #'.$order->order_number">
    <div class="d-flex align-items-center gap-2 mb-3">
        <a href="{{ route('admin.orders') }}" class="text-dark"><i class="bi bi-arrow-left"></i></a>
        <h5 class="mb-0">Order #{{ $order->order_number }}</h5>
        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="copy-order-ref" data-ref="{{ $order->order_number }}" title="Copy order ref">
            <i class="bi bi-clipboard"></i>
        </button>
        @if (config('store.order_deletion') && auth()->user()->hasRole('super-admin'))
            <button type="button" class="btn btn-sm btn-outline-danger ms-auto"
                    data-delete-order data-url="{{ route('admin.orders.destroy', $order) }}"
                    data-order-number="{{ $order->order_number }}"
                    data-paid="{{ $order->status === 'paid' ? 1 : 0 }}"
                    data-sent-to-vendor="{{ $order->vendorOrders->contains(fn ($vo) => $vo->status === 'submitted' && filled($vo->vendor_external_order_id)) ? 1 : 0 }}">
                <i class="bi bi-trash3 me-1"></i>Delete order
            </button>
        @endif
    </div>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div class="small text-muted-slate">
            Placed {{ $order->created_at->format('M j, Y \a\t g:i A') }}
            @if ($order->release_at)
                &middot; release_at: {{ $order->release_at->format('M j, Y \a\t g:i A') }}
            @endif
        </div>
        <span class="{{ $display['class'] }} fs-6">{{ $display['label'] }}</span>
    </div>

    @if (in_array($order->status, ['cancelled', 'refunded'], true))
        <div class="table-admin p-3 mb-4 d-flex align-items-center gap-2" style="border-left:4px solid var(--color-danger)">
            <i class="bi bi-exclamation-circle text-danger fs-5"></i>
            <div class="small">
                @if ($order->status === 'cancelled')
                    <strong>Order cancelled</strong>@if ($order->cancelled_at) on {{ $order->cancelled_at->format('M j, Y \a\t g:i A') }}@endif.
                @else
                    <strong>Order refunded</strong> &mdash; ${{ number_format($order->totalRefunded(), 2) }} returned to the customer.
                @endif
            </div>
        </div>
    @else
        @php
            $steps = ['Order Placed', 'Payment Confirmed', 'Processing', 'Vendor Submitted'];
            $stepIndex = match (true) {
                $order->status === 'pending_payment' => 0,
                $display['label'] === 'Vendor Submitted' => 3,
                $display['label'] === 'Failed Retry' => 3,
                default => 2,
            };
            $hasFailure = $display['label'] === 'Failed Retry';
        @endphp
        <div class="table-admin p-3 mb-4">
            <div class="d-flex align-items-center">
                @foreach ($steps as $i => $step)
                    @php
                        $done = $i < $stepIndex || ($i === $stepIndex && $i === 3);
                        $current = $i === $stepIndex;
                    @endphp
                    <div class="d-flex flex-column align-items-center" style="flex:1;min-width:0">
                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                             style="width:28px;height:28px;font-size:0.75rem;font-weight:700;
                                    background:{{ $hasFailure && $current ? 'var(--color-danger)' : ($done || $current ? 'var(--color-accent)' : 'var(--color-border)') }};
                                    color:{{ $done || $current ? '#fff' : 'var(--color-text-muted)' }}">
                            @if ($done && ! $current)
                                <i class="bi bi-check-lg"></i>
                            @elseif ($hasFailure && $current)
                                <i class="bi bi-x-lg"></i>
                            @else
                                {{ $i + 1 }}
                            @endif
                        </div>
                        <div class="small text-center mt-1 {{ $current ? 'fw-semibold' : 'text-muted-slate' }}">{{ $step }}</div>
                        @if ($current && $step === 'Processing' && $order->release_at && $order->release_at->isFuture())
                            <div class="small text-muted-slate" id="hold-countdown" data-release="{{ $order->release_at->toIso8601String() }}">calculating…</div>
                            @role('super-admin')
                                @if ($order->status === 'paid' && ! $order->cancelled_at && $order->vendorOrders->isEmpty())
                                    <form method="POST" action="{{ route('admin.orders.release-now', $order) }}" class="mt-2"
                                          onsubmit="return confirm('Skip the rest of the 2-hour hold and send this order to the vendor now? The customer will no longer be able to cancel it.');">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="bi bi-lightning-charge"></i> Release now
                                        </button>
                                    </form>
                                @endif
                            @endrole
                        @endif
                    </div>
                    @if (! $loop->last)
                        <div style="flex:2;height:2px;background:{{ $i < $stepIndex ? 'var(--color-accent)' : 'var(--color-border)' }};margin-bottom:22px"></div>
                    @endif
                @endforeach
            </div>
        </div>
    @endif

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="table-admin p-4 mb-3">
                <h6 class="mb-3">Items &amp; Vendor Split</h6>
                <table class="table table-admin align-middle mb-3">
                    <thead><tr><th>Item</th><th>Qty</th><th>Unit Price</th><th>Supplier Cost</th><th>Vendor</th><th>Design</th></tr></thead>
                    <tbody>
                        @foreach ($order->items as $item)
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <img src="{{ $item->variant?->image ?? 'https://placehold.co/40x40/F8FAFC/64748B?text=%20' }}" alt="{{ $item->product_title }}" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--color-border);flex-shrink:0">
                                        <div>
                                            {{ $item->product_title }}
                                            @if ($item->variant_option_label)<br><span class="small text-muted-slate">{{ $item->variant_option_label }}</span>@endif
                                            @if ($item->source_vendor === 'aliexpress' && $item->variant?->design_uncertain_since)
                                                <div class="small mt-1" style="color:#92400E"><i class="bi bi-images"></i> Check that the AliExpress order has this design before paying — several there share its name.</div>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td>{{ $item->quantity }}</td>
                                <td>${{ number_format($item->unit_price, 2) }}</td>
                                <td>${{ number_format($item->unit_cost, 2) }}</td>
                                <td>
                                    @if ($item->source_vendor === 'printful')
                                        <span class="badge rounded-pill" style="background:#EDE9FE;color:#6D28D9">Printful</span>
                                    @elseif ($item->source_vendor === 'cj')
                                        <span class="badge rounded-pill" style="background:#DBEAFE;color:#1E40AF">CJDropshipping</span>
                                    @elseif ($item->source_vendor === 'aliexpress')
                                        <span class="badge rounded-pill" style="background:#FFEDD5;color:#C2410C">AliExpress</span>
                                    @else
                                        <span class="text-muted-slate small">—</span>
                                    @endif
                                </td>
                                <td>
                                    {{-- A customer-customized line carries its own design_data (see
                                         CheckoutController::buildOrder()); this is the artwork the
                                         customer actually drew, not whatever (if anything) is saved
                                         on the variant itself. --}}
                                    @if ($item->design_data)
                                        <div class="d-flex gap-1">
                                            @foreach ($item->design_data as $placement => $design)
                                                <a href="{{ $design['print_file_url'] }}" target="_blank" rel="noopener" title="{{ ucfirst($placement) }} — open full size">
                                                    <img src="{{ $design['print_file_url'] }}" alt="Customer design — {{ $placement }}" style="width:40px;height:40px;object-fit:contain;border:1px solid var(--color-border);border-radius:6px">
                                                </a>
                                            @endforeach
                                        </div>
                                    @else
                                        <span class="text-muted-slate small">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @if ($errors->getBag('tracking')->isNotEmpty())
                    <div class="alert alert-danger small">Tracking was not saved: {{ $errors->getBag('tracking')->first() }}</div>
                @endif
                @if ($order->vendorOrders->isNotEmpty())
                    <div class="row g-3">
                        @foreach ($order->vendorOrders as $vendorOrder)
                            <div class="col-md-6">
                                <div class="border rounded-3 p-3" style="border-color:var(--color-border)!important">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-semibold small">Vendor Order #{{ $vendorOrder->id }}</span>
                                        @if ($vendorOrder->vendor === 'printful')
                                            <span class="badge rounded-pill" style="background:#EDE9FE;color:#6D28D9">Printful</span>
                                        @elseif ($vendorOrder->vendor === 'aliexpress')
                                            <span class="badge rounded-pill" style="background:#FFEDD5;color:#C2410C">AliExpress</span>
                                        @else
                                            <span class="badge rounded-pill" style="background:#DBEAFE;color:#1E40AF">CJDropshipping</span>
                                        @endif
                                    </div>
                                    <div class="small text-muted-slate">Internal Ref: {{ $vendorOrder->internal_reference }} &middot; External Ref: {{ $vendorOrder->vendor_external_order_id ?: '—' }}</div>
                                    @if ($vendorOrder->vendor === 'aliexpress' && $vendorOrder->status === 'submitted' && blank($vendorOrder->tracking_number))
                                        <div class="small mt-1" style="color:#C2410C"><i class="bi bi-exclamation-circle"></i> Placed unpaid — pay it under My Orders on aliexpress.com, or it won't ship.</div>
                                    @endif
                                    <div class="mt-1">
                                        @if ($vendorOrder->status === 'submitted')
                                            <span class="badge-status-submitted">Submitted</span>
                                        @elseif ($vendorOrder->status === 'failed')
                                            <span class="badge-status-failed">Failed</span>
                                        @else
                                            <span class="badge-status-hold">Awaiting Hold Expiry</span>
                                        @endif
                                        @if ($vendorOrder->status === 'failed')
                                            <form action="{{ route('admin.vendor-orders.retry', $vendorOrder) }}" method="POST" class="d-inline ms-2" onsubmit="return confirm('Resubmit this order to the vendor now?')">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-accent">Force Retry</button>
                                            </form>
                                        @elseif ($vendorOrder->status === 'submitted' && blank($vendorOrder->vendor_external_order_id))
                                            {{-- Marked submitted but the vendor never gave us an order ID — no proof it reached the vendor. The duplicate check runs again before anything is created. --}}
                                            <form action="{{ route('admin.vendor-orders.retry', $vendorOrder) }}" method="POST" class="d-inline ms-2" onsubmit="return confirm('No vendor order ID was recorded for this order. Check the vendor dashboard first. Resubmit it now?')">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Resubmit (no vendor order ID)</button>
                                            </form>
                                        @endif
                                    </div>
                                    @if ($vendorOrder->status === 'submitted')
                                        <div class="small mt-2">
                                            <span class="text-muted-slate">Vendor status:</span> {{ $vendorOrder->vendor_status ?? '—' }}
                                            @if ($vendorOrder->tracking_synced_at)
                                                <span class="text-muted-slate">&middot; checked {{ $vendorOrder->tracking_synced_at->diffForHumans() }}</span>
                                            @endif
                                        </div>
                                        @forelse ($vendorOrder->shipments as $shipment)
                                            <div class="small mt-2 pt-2 border-top">
                                                <span class="text-muted-slate">{{ $vendorOrder->expectedPackageCount() > 1 ? 'Package '.$loop->iteration : 'Tracking' }}:</span>
                                                <a href="{{ $shipment->trackingLink() }}" target="_blank" rel="noopener">{{ $shipment->tracking_number }}</a>
                                                @if ($shipment->carrier) ({{ $shipment->carrier }}) @endif
                                                @if ($shipment->vendor_external_order_id && count($vendorOrder->externalOrderIds()) > 1)
                                                    <div class="text-muted-slate">Vendor order {{ $shipment->vendor_external_order_id }}</div>
                                                @endif
                                                @foreach ($shipment->orderItems() as $item)
                                                    <div class="text-muted-slate">{{ $item->product_title }} &times; {{ $item->quantity }}</div>
                                                @endforeach
                                                <details class="mt-1">
                                                    <summary class="text-accent" style="cursor:pointer">Edit tracking</summary>
                                                    @include('admin.orders._shipment-form', ['shipment' => $shipment])
                                                </details>
                                            </div>
                                        @empty
                                            <div class="small">
                                                <span class="text-muted-slate">Tracking:</span>
                                                — <span class="text-muted-slate">(fetched from the vendor automatically once it ships)</span>
                                            </div>
                                        @endforelse
                                        @if ($vendorOrder->shipments->isNotEmpty() && $vendorOrder->missingPackageCount() > 0)
                                            <div class="small mt-2" style="color:#C2410C"><i class="bi bi-exclamation-circle"></i> {{ $vendorOrder->missingPackageCount() }} more {{ Str::plural('package', $vendorOrder->missingPackageCount()) }} expected — no tracking yet.</div>
                                        @endif
                                        <details class="mt-2">
                                            <summary class="small text-accent" style="cursor:pointer">{{ $vendorOrder->shipments->isEmpty() ? 'Add tracking manually' : 'Add another package' }}</summary>
                                            @include('admin.orders._shipment-form', ['shipment' => null])
                                        </details>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="small text-muted-slate">No vendor orders yet — awaiting 2-hour hold expiry (release_at).</div>
                @endif
            </div>

            <div class="table-admin p-4">
                <h6 class="mb-3">Fulfillment Attempts</h6>
                <table class="table table-admin align-middle mb-0">
                    <thead><tr><th>Timestamp</th><th>Vendor</th><th>Attempt</th><th>Result</th></tr></thead>
                    <tbody>
                        @forelse ($order->vendorOrders->flatMap->attempts->sortByDesc('created_at') as $attempt)
                            <tr>
                                <td>{{ $attempt->created_at->format('M j, Y g:i A') }}</td>
                                <td class="text-capitalize">{{ $attempt->vendorOrder->vendor }}</td>
                                <td>#{{ $attempt->attempt_number }}</td>
                                <td>
                                    @if ($attempt->status === 'success' || $attempt->status === 'recovered')
                                        <span class="badge-status-paid">{{ ucfirst($attempt->status) }}</span>
                                    @elseif ($attempt->status === 'skipped')
                                        <span class="badge-status-hold">Skipped</span>
                                    @else
                                        <span class="badge-status-failed">Failed</span>
                                    @endif
                                    @if ($attempt->error_message)
                                        <div class="small text-muted-slate">{{ $attempt->error_message }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td class="text-muted-slate" colspan="4">No vendor submission attempts yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="table-admin p-4 mt-3">
                <h6 class="mb-3">Internal Notes <span class="small text-muted-slate fw-normal">(staff only — never shown to the customer)</span></h6>

                <form action="{{ route('admin.orders.notes.store', $order) }}" method="POST" class="d-flex gap-2 align-items-start mb-3">
                    @csrf
                    <textarea name="body" class="form-control form-control-sm" rows="2" placeholder="Add a note for other staff..." required maxlength="2000"></textarea>
                    <button type="submit" class="btn btn-sm btn-accent flex-shrink-0">Add</button>
                </form>

                @forelse ($order->notes as $note)
                    <div class="d-flex justify-content-between align-items-start small mb-1 {{ ! $loop->last ? 'border-bottom pb-2 mb-2' : '' }}" style="border-color:var(--color-border)!important">
                        <div>{{ $note->body }}</div>
                        <div class="text-muted-slate text-end flex-shrink-0 ms-3">
                            {{ $note->user?->name ?? 'Unknown' }}<br>
                            {{ $note->created_at->format('M j, g:i A') }}
                        </div>
                    </div>
                @empty
                    <div class="small text-muted-slate">No internal notes yet.</div>
                @endforelse
            </div>
        </div>

        <div class="col-lg-4">
            <div class="table-admin p-4 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="mb-0">Customer</h6>
                    @if ($order->canEditShippingDetails())
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-bs-toggle="modal" data-bs-target="#editShippingModal">
                            <i class="bi bi-pencil"></i> Edit
                        </button>
                    @endif
                </div>
                <div class="small">
                    <div class="fw-semibold">{{ $order->shipping_name }}</div>
                    <div class="text-muted-slate"><a href="mailto:{{ $order->email }}" class="text-muted-slate">{{ $order->email }}</a></div>
                    @if ($order->phone)
                        <div class="text-muted-slate"><a href="tel:{{ $order->phone }}" class="text-muted-slate">{{ $order->phone }}</a></div>
                    @endif
                </div>
            </div>

            <div class="table-admin p-4 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="mb-0">Shipping Address</h6>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="copy-address" title="Copy address">
                        <i class="bi bi-clipboard"></i>
                    </button>
                </div>
                @php
                    $addressLines = array_filter([
                        $order->shipping_address_line1,
                        $order->shipping_address_line2,
                        "{$order->shipping_city}, {$order->shipping_state} {$order->shipping_zip}",
                        'United States',
                    ]);
                    $addressText = implode(', ', $addressLines);
                @endphp
                <div class="small text-muted-slate" id="shipping-address-text" data-address="{{ $addressText }}">
                    {{ $order->shipping_address_line1 }}<br>
                    @if ($order->shipping_address_line2)
                        {{ $order->shipping_address_line2 }}<br>
                    @endif
                    {{ $order->shipping_city }}, {{ $order->shipping_state }} {{ $order->shipping_zip }}<br>
                    United States
                </div>
                <a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($addressText) }}" target="_blank" rel="noopener" class="small text-accent text-decoration-none d-inline-block mt-2">
                    <i class="bi bi-geo-alt"></i> View on map
                </a>
            </div>

            <div class="table-admin p-4">
                <h6 class="mb-3">Order Totals</h6>
                <div class="row-line"><span class="text-muted-slate">Subtotal</span><span>${{ number_format($order->subtotal, 2) }}</span></div>
                <div class="row-line"><span class="text-muted-slate">Shipping</span><span>${{ number_format($order->shipping_total, 2) }}</span></div>
                <div class="row-line"><span class="text-muted-slate">Tax</span><span>${{ number_format($order->tax_total, 2) }}</span></div>
                <div class="row-line total"><span>Total</span><span>${{ number_format($order->total, 2) }}</span></div>
                <div class="row-line mb-0 mt-2"><span class="text-muted-slate">Total Supplier Cost</span><span>${{ number_format($order->totalSupplierCost(), 2) }}</span></div>
                @if ($order->totalRefunded() > 0)
                    <div class="row-line mb-0"><span class="text-muted-slate">Refunded</span><span class="text-danger">-${{ number_format($order->totalRefunded(), 2) }}</span></div>
                @endif
                <div class="row-line mb-0"><span class="text-muted-slate fw-semibold">Net Profit</span><span class="fw-semibold {{ $order->netProfit() >= 0 ? 'text-success' : 'text-danger' }}">${{ number_format($order->netProfit(), 2) }}</span></div>

                <a href="{{ route('admin.refunds') }}" class="btn btn-outline-secondary w-100 mt-3 btn-sm">Issue Refund</a>
            </div>
        </div>
    </div>

    @if ($order->canEditShippingDetails())
        @php
            $shippingErrors = $errors->getBag('shipping');
            $phoneRequired = $order->items->contains('source_vendor', 'aliexpress');
        @endphp
        <div class="modal fade" id="editShippingModal" tabindex="-1" aria-labelledby="editShippingTitle" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="POST" action="{{ route('admin.orders.shipping.update', $order) }}">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <h6 class="modal-title" id="editShippingTitle">Edit Shipping Details</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @if ($shippingErrors->any())
                            <div class="alert alert-danger small">
                                <ul class="mb-0">
                                    @foreach ($shippingErrors->all() as $message)
                                        <li>{{ $message }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        @if ($order->vendorOrders->contains('status', 'submitted'))
                            <div class="alert alert-warning small">Part of this order was already sent to a vendor. Changes here don't reach that vendor.</div>
                        @endif
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small" for="edit-shipping-name">Full Name (first and last)</label>
                                <input type="text" id="edit-shipping-name" name="shipping_name" class="form-control" value="{{ old('shipping_name', $order->shipping_name) }}" maxlength="32" pattern="\s*\S{2,}(\s+\S+)*\s+\S{2,}\s*" title="Please enter a first and a last name, at least 2 characters each (32 max)." required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small" for="edit-phone">Phone @unless ($phoneRequired)(optional)@endunless</label>
                                <input type="tel" id="edit-phone" name="phone" class="form-control" value="{{ old('phone', $order->phone) }}" maxlength="30" @required($phoneRequired)>
                            </div>
                            <div class="col-12">
                                <label class="form-label small" for="edit-line1">Address Line 1</label>
                                <input type="text" id="edit-line1" name="shipping_address_line1" class="form-control" value="{{ old('shipping_address_line1', $order->shipping_address_line1) }}" minlength="5" maxlength="255" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label small" for="edit-line2">Address Line 2 (optional)</label>
                                <input type="text" id="edit-line2" name="shipping_address_line2" class="form-control" value="{{ old('shipping_address_line2', $order->shipping_address_line2) }}" maxlength="255">
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small" for="edit-city">City</label>
                                <input type="text" id="edit-city" name="shipping_city" class="form-control" value="{{ old('shipping_city', $order->shipping_city) }}" maxlength="100" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small" for="edit-state">State</label>
                                <select id="edit-state" name="shipping_state" class="form-select" required>
                                    @foreach (\App\Models\Order::US_STATES as $state)
                                        <option value="{{ $state }}" @selected(old('shipping_state', $order->shipping_state) === $state)>{{ $state }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small" for="edit-zip">ZIP Code</label>
                                <input type="text" id="edit-zip" name="shipping_zip" class="form-control" value="{{ old('shipping_zip', $order->shipping_zip) }}" maxlength="10" required>
                            </div>
                        </div>
                        <div class="small text-muted-slate mt-3">Shipping and tax already paid are not recalculated.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-accent btn-sm">Save</button>
                    </div>
                </form>
            </div>
        </div>
        @if ($shippingErrors->any())
            <script>
                window.addEventListener('load', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('editShippingModal')).show());
            </script>
        @endif
    @endif

    <script>
        (function () {
            function flashIcon(btn) {
                var icon = btn.querySelector('i');
                var original = icon.className;
                icon.className = 'bi bi-check-lg text-success';
                setTimeout(function () { icon.className = original; }, 1500);
            }

            var copyRefBtn = document.getElementById('copy-order-ref');
            if (copyRefBtn) {
                copyRefBtn.addEventListener('click', function () {
                    navigator.clipboard.writeText(copyRefBtn.dataset.ref).then(function () { flashIcon(copyRefBtn); });
                });
            }

            var copyAddressBtn = document.getElementById('copy-address');
            if (copyAddressBtn) {
                copyAddressBtn.addEventListener('click', function () {
                    var address = document.getElementById('shipping-address-text').dataset.address;
                    navigator.clipboard.writeText(address).then(function () { flashIcon(copyAddressBtn); });
                });
            }

            var countdownEl = document.getElementById('hold-countdown');
            if (countdownEl) {
                var releaseAt = new Date(countdownEl.dataset.release).getTime();
                function tick() {
                    var diff = releaseAt - Date.now();
                    if (diff <= 0) {
                        countdownEl.textContent = 'Releasing…';
                        clearInterval(timer);
                        return;
                    }
                    var h = Math.floor(diff / 3600000);
                    var m = Math.floor((diff % 3600000) / 60000);
                    var s = Math.floor((diff % 60000) / 1000);
                    countdownEl.textContent = 'Releases in ' + (h > 0 ? h + 'h ' : '') + m + 'm ' + s + 's';
                }
                tick();
                var timer = setInterval(tick, 1000);
            }
        })();
    </script>
    @if (config('store.order_deletion') && auth()->user()->hasRole('super-admin'))
        @include('admin.orders._delete-modal')
    @endif
</x-admin-layout>
