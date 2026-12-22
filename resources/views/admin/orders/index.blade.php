@use('App\Http\Controllers\Admin\OrderController')
@use('App\Services\OrderQueuePreferences')
@use('Illuminate\Support\Str')
<x-admin-layout title="Order Queue">
    @php
        $columnMeta = OrderQueuePreferences::COLUMNS;
        $vendorMeta = ['printful' => ['Printful', '#EDE9FE', '#6D28D9'], 'cj' => ['CJDropshipping', '#DBEAFE', '#1E40AF'], 'aliexpress' => ['AliExpress', '#FFEDD5', '#C2410C']];
        $numericColumns = ['items', 'subtotal', 'shipping', 'tax', 'total', 'profit'];
        $canDelete = auth()->user()->hasRole('super-admin');
        $sortUrl = function (string $column) use ($sort, $direction) {
            $next = $sort === $column && $direction === 'asc' ? 'desc' : 'asc';

            return request()->fullUrlWithQuery(['sort' => $column, 'direction' => $next, 'page' => null]);
        };
    @endphp

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any() && ! $errors->has('confirm_order_number'))
        <div class="alert alert-danger small">{{ $errors->first() }}</div>
    @endif

    <form method="GET" id="orderFilters" class="mb-3">
        @if ($sort)
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="direction" value="{{ $direction }}">
        @endif
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Search order ref, customer, email, phone..." style="width:280px" aria-label="Search orders">
            <select name="status" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Status">
                <option value="">All Statuses</option>
                @foreach (OrderController::STATUS_FILTERS as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="vendor" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Vendor">
                <option value="">All Vendors</option>
                @foreach (OrderController::VENDOR_FILTERS as $value => $label)
                    <option value="{{ $value }}" @selected(request('vendor') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-outline-secondary" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#moreFilters" aria-expanded="{{ $activeFilterCount ? 'true' : 'false' }}" aria-controls="moreFilters">
                <i class="bi bi-funnel me-1"></i>More filters
                @if ($activeFilterCount)
                    <span class="badge rounded-pill bg-primary ms-1">{{ $activeFilterCount }}</span>
                @endif
            </button>
            @if (request()->hasAny(['q', 'status', 'vendor', 'date_from', 'date_to', 'total_min', 'total_max', 'sort']))
                <a href="{{ route('admin.orders') }}" class="btn btn-sm btn-link text-decoration-none">Clear all</a>
            @endif

            <div class="ms-auto d-flex gap-2 align-items-center">
                <label for="perPage" class="small text-muted-slate text-nowrap">Rows</label>
                <select name="per_page" id="perPage" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                    @foreach (OrderQueuePreferences::PAGE_SIZES as $size)
                        <option value="{{ $size }}" @selected((int) request('per_page', $pageSize) === $size)>{{ $size }}</option>
                    @endforeach
                </select>
                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" data-bs-toggle="modal" data-bs-target="#customizeQueueModal">
                    <i class="bi bi-layout-three-columns me-1"></i>Customize
                </button>
            </div>
        </div>

        <div class="collapse {{ $activeFilterCount ? 'show' : '' }}" id="moreFilters">
            <div class="card-surface p-3 mt-2">
                <div class="row g-2 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="dateFrom">From date</label>
                        <input type="date" name="date_from" id="dateFrom" value="{{ request('date_from') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="dateTo">To date</label>
                        <input type="date" name="date_to" id="dateTo" value="{{ request('date_to') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="totalMin">Min total ($)</label>
                        <input type="number" step="0.01" min="0" name="total_min" id="totalMin" value="{{ request('total_min') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="totalMax">Max total ($)</label>
                        <input type="number" step="0.01" min="0" name="total_max" id="totalMax" value="{{ request('total_max') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-12 col-md-4 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-accent">Apply filters</button>
                        <a href="{{ request()->fullUrlWithQuery(['date_from' => null, 'date_to' => null, 'total_min' => null, 'total_max' => null, 'page' => null]) }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <div class="small text-muted-slate mb-2">
        {{ $orders->total() }} {{ Str::plural('order', $orders->total()) }}
        @if ($orders->total())
            · showing {{ $orders->firstItem() }}–{{ $orders->lastItem() }}
        @endif
    </div>

    <div class="table-admin p-3">
        <div class="table-responsive">
            <table class="table table-admin align-middle mb-0">
                <thead>
                    <tr>
                        @foreach ($columns as $column)
                            <th class="text-nowrap {{ in_array($column, $numericColumns, true) ? 'text-end' : '' }}">
                                @if ($columnMeta[$column]['sort'])
                                    <a href="{{ $sortUrl($column) }}" class="table-sort-link {{ $sort === $column ? 'is-active' : '' }}">
                                        {{ $columnMeta[$column]['label'] }}
                                        @if ($sort === $column)
                                            <i class="bi bi-caret-{{ $direction === 'asc' ? 'up' : 'down' }}-fill" aria-label="{{ $direction === 'asc' ? 'ascending' : 'descending' }}"></i>
                                        @else
                                            <i class="bi bi-chevron-expand opacity-50" aria-hidden="true"></i>
                                        @endif
                                    </a>
                                @else
                                    {{ $columnMeta[$column]['label'] }}
                                @endif
                            </th>
                        @endforeach
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        @php
                            $display = $order->displayStatus();
                            $detailUrl = route('admin.orders.show', $order);
                        @endphp
                        <tr class="admin-order-row" onclick="window.location='{{ $detailUrl }}'" style="cursor:pointer">
                            @foreach ($columns as $column)
                                <td class="{{ in_array($column, $numericColumns, true) ? 'text-end' : '' }}">
                                    @switch($column)
                                        @case('order_ref')
                                            <span class="text-nowrap">{{ $order->order_number }}</span>
                                            @break
                                        @case('customer')
                                            {{ $order->shipping_name }}
                                            @if (! $order->user_id)
                                                <span class="badge rounded-pill text-bg-light border ms-1 fw-normal">Guest</span>
                                            @endif
                                            @break
                                        @case('email')
                                            <span class="small">{{ $order->email ?: '—' }}</span>
                                            @break
                                        @case('phone')
                                            <span class="small text-nowrap">{{ $order->phone ?: '—' }}</span>
                                            @break
                                        @case('location')
                                            <span class="small text-nowrap">{{ collect([$order->shipping_city, $order->shipping_state])->filter()->implode(', ') ?: '—' }}</span>
                                            @break
                                        @case('items')
                                            {{ $order->items->sum('quantity') }}
                                            @break
                                        @case('subtotal')
                                            ${{ number_format($order->subtotal, 2) }}
                                            @break
                                        @case('shipping')
                                            ${{ number_format($order->shipping_total, 2) }}
                                            @break
                                        @case('tax')
                                            ${{ number_format($order->tax_total, 2) }}
                                            @break
                                        @case('total')
                                            ${{ number_format($order->total, 2) }}
                                            @break
                                        @case('profit')
                                            @php
                                                $profit = (float) $order->subtotal - $order->totalSupplierCost()
                                                    - (float) $order->refunds->where('status', 'succeeded')->sum('amount');
                                            @endphp
                                            <span class="{{ $profit < 0 ? 'text-danger' : '' }}">{{ $profit < 0 ? '-' : '' }}${{ number_format(abs($profit), 2) }}</span>
                                            @break
                                        @case('vendor')
                                            @forelse ($order->items->pluck('source_vendor')->filter()->unique() as $vendor)
                                                @php [$label, $bg, $color] = $vendorMeta[$vendor] ?? [ucfirst($vendor), '#F1F5F9', '#64748B']; @endphp
                                                <span class="badge rounded-pill" style="background:{{ $bg }};color:{{ $color }}">{{ $label }}</span>
                                            @empty
                                                <span class="text-muted-slate small">—</span>
                                            @endforelse
                                            @break
                                        @case('status')
                                            <span class="{{ $display['class'] }} text-nowrap">{{ $display['label'] }}</span>
                                            @if ($display['label'] === 'Hold' && $order->release_at)
                                                <div class="small text-muted-slate mt-1">Releases in {{ $order->release_at->diffForHumans(null, true) }}</div>
                                            @endif
                                            @break
                                        @case('shipping_method')
                                            <span class="small">{{ $order->shipping_method ? Str::headline($order->shipping_method) : '—' }}</span>
                                            @break
                                        @case('date')
                                            <span class="text-nowrap" title="{{ $order->created_at->format('M j, Y g:i A') }}">{{ $order->created_at->format('M j, Y') }}</span>
                                            @break
                                    @endswitch
                                </td>
                            @endforeach
                            <td class="text-end text-nowrap">
                                <a href="{{ $detailUrl }}" onclick="event.stopPropagation()" class="small text-accent text-decoration-none">View</a>
                                @if ($canDelete)
                                    <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-3 align-baseline" title="Delete order"
                                            aria-label="Delete order {{ $order->order_number }}"
                                            data-delete-order data-url="{{ route('admin.orders.destroy', $order) }}"
                                            data-order-number="{{ $order->order_number }}"
                                            data-paid="{{ $order->status === 'paid' ? 1 : 0 }}"
                                            data-sent-to-vendor="{{ $order->vendorOrders->contains(fn ($vo) => $vo->status === 'submitted' && filled($vo->vendor_external_order_id)) ? 1 : 0 }}">
                                        <i class="bi bi-trash3"></i>
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) + 1 }}" class="text-center text-muted-slate py-4">
                                {{ request()->hasAny(['q', 'status', 'vendor', 'date_from', 'date_to', 'total_min', 'total_max']) ? 'No orders match these filters.' : 'No orders yet.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $orders->links() }}</div>

    @include('admin.partials.table-customize-modal', [
        'title' => 'Customize Order Queue',
        'action' => route('admin.orders.queue-preferences'),
        'preferences' => OrderQueuePreferences::class,
        'columns' => $columns,
        'allColumns' => $allColumns,
        'pageSize' => $pageSize,
    ])

    @if ($canDelete)
        @include('admin.orders._delete-modal')
    @endif

    <style>
        .admin-order-row:hover { background-color: var(--color-border, #E2E8F0); }
    </style>

</x-admin-layout>
