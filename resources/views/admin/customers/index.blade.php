@use('App\Http\Controllers\Admin\CustomerController')
@use('App\Services\CustomerListPreferences')
@use('Illuminate\Support\Str')
<x-admin-layout title="Customers">
    @php
        $columnMeta = CustomerListPreferences::COLUMNS;
        $numericColumns = ['orders', 'lifetime_spend', 'average_order', 'wishlist'];
        $filterKeys = ['q', 'status', 'sign_in', 'orders', 'joined_from', 'joined_to', 'spend_min', 'spend_max'];
        $sortUrl = function (string $column) use ($sort, $direction) {
            $next = $sort === $column && $direction === 'asc' ? 'desc' : 'asc';

            return request()->fullUrlWithQuery(['sort' => $column, 'direction' => $next, 'page' => null]);
        };
    @endphp

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any() && ! $errors->has('confirm_email'))
        <div class="alert alert-danger small">{{ $errors->first() }}</div>
    @endif

    <form method="GET" class="mb-3">
        @if ($sort)
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="direction" value="{{ $direction }}">
        @endif
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Search name, email..." style="width:240px" aria-label="Search customers">
            <select name="status" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Status">
                <option value="">All Statuses</option>
                @foreach (CustomerController::STATUS_FILTERS as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-outline-secondary" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#moreFilters" aria-expanded="{{ $activeFilterCount ? 'true' : 'false' }}" aria-controls="moreFilters">
                <i class="bi bi-funnel me-1"></i>More filters
                @if ($activeFilterCount)
                    <span class="badge rounded-pill bg-primary ms-1">{{ $activeFilterCount }}</span>
                @endif
            </button>
            @if (request()->hasAny([...$filterKeys, 'sort']))
                <a href="{{ route('admin.customers') }}" class="btn btn-sm btn-link text-decoration-none">Clear all</a>
            @endif

            <div class="ms-auto d-flex gap-2 align-items-center">
                <label for="perPage" class="small text-muted-slate text-nowrap">Rows</label>
                <select name="per_page" id="perPage" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                    @foreach (CustomerListPreferences::PAGE_SIZES as $size)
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
                        <label class="form-label small mb-1" for="signIn">Sign-in</label>
                        <select name="sign_in" id="signIn" class="form-select form-select-sm">
                            <option value="">Any</option>
                            @foreach (CustomerController::SIGN_IN_FILTERS as $value => $label)
                                <option value="{{ $value }}" @selected(request('sign_in') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="ordersFilter">Orders</label>
                        <select name="orders" id="ordersFilter" class="form-select form-select-sm">
                            <option value="">Any</option>
                            @foreach (CustomerController::ORDER_FILTERS as $value => $label)
                                <option value="{{ $value }}" @selected(request('orders') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="joinedFrom">Joined from</label>
                        <input type="date" name="joined_from" id="joinedFrom" value="{{ request('joined_from') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="joinedTo">Joined to</label>
                        <input type="date" name="joined_to" id="joinedTo" value="{{ request('joined_to') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <label class="form-label small mb-1" for="spendMin">Min spend</label>
                        <input type="number" step="0.01" min="0" name="spend_min" id="spendMin" value="{{ request('spend_min') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <label class="form-label small mb-1" for="spendMax">Max spend</label>
                        <input type="number" step="0.01" min="0" name="spend_max" id="spendMax" value="{{ request('spend_max') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-12 col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-accent">Apply</button>
                        <a href="{{ request()->fullUrlWithQuery(['sign_in' => null, 'orders' => null, 'joined_from' => null, 'joined_to' => null, 'spend_min' => null, 'spend_max' => null, 'page' => null]) }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <div class="small text-muted-slate mb-2">
        {{ $customers->total() }} {{ Str::plural('customer', $customers->total()) }}
        @if ($customers->total())
            · showing {{ $customers->firstItem() }}–{{ $customers->lastItem() }}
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
                    @forelse ($customers as $customer)
                        <tr>
                            @foreach ($columns as $column)
                                <td class="{{ in_array($column, $numericColumns, true) ? 'text-end' : '' }}">
                                    @switch($column)
                                        @case('name')
                                            <a href="{{ route('admin.customers.show', $customer) }}" class="text-reset text-decoration-none">{{ $customer->name }}</a>
                                            @break
                                        @case('email')
                                            <span class="small">{{ $customer->email }}</span>
                                            @break
                                        @case('joined')
                                            <span class="text-nowrap" title="{{ $customer->created_at->format('M j, Y g:i A') }}">{{ $customer->created_at->format('M j, Y') }}</span>
                                            @break
                                        @case('orders')
                                            {{ $customer->orders_count }}
                                            @break
                                        @case('lifetime_spend')
                                            ${{ number_format($customer->lifetime_spend ?? 0, 2) }}
                                            @break
                                        @case('average_order')
                                            @if ($customer->paid_orders_count)
                                                ${{ number_format(($customer->lifetime_spend ?? 0) / $customer->paid_orders_count, 2) }}
                                            @else
                                                <span class="text-muted-slate">—</span>
                                            @endif
                                            @break
                                        @case('last_order')
                                            @if ($customer->orders_max_created_at)
                                                <span class="text-nowrap" title="{{ \Illuminate\Support\Carbon::parse($customer->orders_max_created_at)->format('M j, Y g:i A') }}">{{ \Illuminate\Support\Carbon::parse($customer->orders_max_created_at)->format('M j, Y') }}</span>
                                            @else
                                                <span class="text-muted-slate">—</span>
                                            @endif
                                            @break
                                        @case('wishlist')
                                            {{ $customer->wishlists_count }}
                                            @break
                                        @case('sign_in')
                                            @if ($customer->google_id)
                                                <span class="small text-nowrap"><i class="bi bi-google me-1" aria-hidden="true"></i>Google</span>
                                            @else
                                                <span class="small text-nowrap"><i class="bi bi-envelope me-1" aria-hidden="true"></i>Email</span>
                                            @endif
                                            @break
                                        @case('verified')
                                            @if ($customer->email_verified_at)
                                                <span class="small text-nowrap text-success"><i class="bi bi-patch-check me-1" aria-hidden="true"></i>Verified</span>
                                            @else
                                                <span class="small text-muted-slate">Not verified</span>
                                            @endif
                                            @break
                                        @case('status')
                                            @if ($customer->isSuspended())
                                                <span class="badge rounded-pill" style="background:#FEE2E2;color:#991B1B">Suspended</span>
                                            @else
                                                <span class="badge rounded-pill" style="background:#DCFCE7;color:#166534">Active</span>
                                            @endif
                                            @break
                                    @endswitch
                                </td>
                            @endforeach
                            <td class="text-end">
                                <div class="table-actions justify-content-end">
                                    <a href="{{ route('admin.customers.show', $customer) }}" class="btn-icon btn-icon-accent" title="View"><i class="bi bi-eye"></i></a>
                                    @if ($customer->isSuspended())
                                        <form action="{{ route('admin.customers.reactivate', $customer) }}" method="POST">
                                            @csrf
                                            <button type="submit" class="btn-icon btn-icon-positive" title="Reactivate"><i class="bi bi-play-circle"></i></button>
                                        </form>
                                    @else
                                        <form action="{{ route('admin.customers.suspend', $customer) }}" method="POST" data-confirm="Suspend {{ $customer->name }}'s account? They won't be able to sign in." onsubmit="return confirm(this.dataset.confirm)">
                                            @csrf
                                            <button type="submit" class="btn-icon" title="Suspend"><i class="bi bi-pause-circle"></i></button>
                                        </form>
                                    @endif
                                    <button type="button" class="btn-icon btn-icon-danger" title="Delete"
                                            aria-label="Delete {{ $customer->name }}'s account"
                                            data-delete-customer data-url="{{ route('admin.customers.destroy', $customer) }}"
                                            data-name="{{ $customer->name }}" data-email="{{ $customer->email }}" data-orders="{{ $customer->orders_count }}">
                                        <i class="bi bi-trash3"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) + 1 }}" class="text-center text-muted-slate py-4">
                                {{ request()->hasAny($filterKeys) ? 'No customers match these filters.' : 'No customers yet.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $customers->links() }}</div>

    @include('admin.partials.table-customize-modal', [
        'title' => 'Customize Customers',
        'action' => route('admin.customers.list-preferences'),
        'preferences' => CustomerListPreferences::class,
        'columns' => $columns,
        'allColumns' => $allColumns,
        'pageSize' => $pageSize,
    ])

    @include('admin.customers._delete-modal')
</x-admin-layout>
