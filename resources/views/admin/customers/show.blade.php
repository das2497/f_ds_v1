<x-admin-layout :title="$customer->name">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
        <div>
            <h4 class="mb-1">
                {{ $customer->name }}
                @if ($customer->isSuspended())
                    <span class="badge rounded-pill" style="background:#FEE2E2;color:#991B1B">Suspended</span>
                @else
                    <span class="badge rounded-pill" style="background:#DCFCE7;color:#166534">Active</span>
                @endif
            </h4>
            <div class="text-muted-slate small">{{ $customer->email }}</div>
            <div class="text-muted-slate small">Joined {{ $customer->created_at->format('M j, Y') }}</div>
        </div>
        <div class="d-flex align-items-center gap-2">
            @if ($customer->isSuspended())
                <form action="{{ route('admin.customers.reactivate', $customer) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-play-circle"></i> Reactivate</button>
                </form>
            @else
                <form action="{{ route('admin.customers.suspend', $customer) }}" method="POST" data-confirm="Suspend {{ $customer->name }}'s account? They won't be able to sign in." onsubmit="return confirm(this.dataset.confirm)">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pause-circle"></i> Suspend</button>
                </form>
            @endif
            <button type="button" class="btn btn-sm btn-outline-danger"
                    data-delete-customer data-url="{{ route('admin.customers.destroy', $customer) }}"
                    data-name="{{ $customer->name }}" data-email="{{ $customer->email }}" data-orders="{{ $customer->orders->count() }}">
                <i class="bi bi-trash3"></i> Delete
            </button>
            <a href="{{ route('admin.customers') }}" class="small text-accent text-decoration-none ms-2"><i class="bi bi-arrow-left"></i> Back to Customers</a>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="table-admin p-3 text-center">
                <div class="text-muted-slate small mb-1">Orders</div>
                <div class="fs-4 fw-semibold">{{ $customer->orders->count() }}</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="table-admin p-3 text-center">
                <div class="text-muted-slate small mb-1">Lifetime Spend</div>
                <div class="fs-4 fw-semibold">${{ number_format($lifetimeSpend, 2) }}</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="table-admin p-3 text-center">
                <div class="text-muted-slate small mb-1">Wishlist Items</div>
                <div class="fs-4 fw-semibold">{{ $customer->wishlists->count() }}</div>
            </div>
        </div>
    </div>

    <h6 class="mb-2">Order History</h6>
    <div class="table-admin p-3">
        <table class="table table-admin align-middle mb-0">
            <thead>
                <tr><th>Order Ref</th><th>Total</th><th>Status</th><th>Date</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($customer->orders as $order)
                    @php $display = $order->displayStatus(); @endphp
                    <tr>
                        <td>{{ $order->order_number }}</td>
                        <td>${{ number_format($order->total, 2) }}</td>
                        <td><span class="{{ $display['class'] }}">{{ $display['label'] }}</span></td>
                        <td>{{ $order->created_at->format('M j, Y') }}</td>
                        <td class="text-end"><a href="{{ route('admin.orders.show', $order) }}" class="small text-accent text-decoration-none">View</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted-slate py-4">No orders yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('admin.customers._delete-modal')
</x-admin-layout>
