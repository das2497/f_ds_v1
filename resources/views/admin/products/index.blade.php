@php
    use App\Http\Controllers\Admin\ProductController as ProductList;

    $canDelete = auth()->user()->hasAnyRole(['admin', 'super-admin']);

    // Only non-default values, so URLs stay short. Page always resets.
    $params = array_filter($filters + ['sort' => $sort === 'newest' ? null : $sort, 'per_page' => $perPage === 20 ? null : $perPage], 'filled');
    $urlWith = fn (array $changes) => route('admin.products', array_filter(array_merge($params, $changes), 'filled'));

    $chips = array_filter([
        'q' => $filters['q'] !== '' ? "“{$filters['q']}”" : null,
        'status' => $filters['status'] ? ucfirst($filters['status']) : null,
        'origin' => $filters['origin'] ? ProductList::ORIGINS[$filters['origin']] : null,
        'category' => $filters['category'] ? $categories[$filters['category']] : null,
        'price' => $filters['price'] ? 'Price: '.ProductList::PRICES[$filters['price']][0] : null,
        'issue' => $filters['issue'] ? ProductList::ISSUES[$filters['issue']] : null,
        'stock' => $filters['stock'] ? ProductList::STOCK[$filters['stock']] : null,
    ]);
@endphp
<x-admin-layout title="Products">
    <style>
        .pl-tabs { display: flex; gap: .25rem; overflow-x: auto; border-bottom: 1px solid var(--color-border); }
        .pl-tab { display: inline-flex; align-items: center; gap: .5rem; padding: .65rem .9rem; white-space: nowrap; font-size: .9rem; font-weight: 600; color: var(--color-text-muted); text-decoration: none; border-bottom: 2px solid transparent; }
        .pl-tab:hover { color: var(--color-text); }
        .pl-tab.active { color: var(--color-accent); border-bottom-color: var(--color-accent); }
        .pl-tab__count { font-size: .75rem; padding: .1rem .5rem; border-radius: 999px; background: var(--color-surface); border: 1px solid var(--color-border); }
        .pl-filters { display: grid; grid-template-columns: minmax(220px, 1fr) repeat(6, minmax(0, auto)); gap: .5rem; }
        .pl-chip { background: var(--color-surface); }
        .pl-actions .btn { display: inline-flex; align-items: center; gap: .35rem; padding: .3rem .85rem; font-size: .85rem; white-space: nowrap; }
        .pl-bulk { display: flex; align-items: center; flex-wrap: wrap; gap: .75rem; min-height: 31px; margin-bottom: .75rem; }
        .pl-check, #plSelectAll { border-color: var(--color-text-muted); }
        .pl-table { --bs-table-bg: transparent; }
        .pl-row--error { --bs-table-bg: rgba(220, 38, 38, .12); box-shadow: inset 4px 0 0 #DC2626; }
        .pl-row--ready { --bs-table-bg: rgba(22, 163, 74, .12); box-shadow: inset 4px 0 0 #16A34A; }
        .pl-row:has(.pl-check:checked) { --bs-table-bg: rgba(37, 99, 235, .08); }
        .pl-stock-note { max-width: 260px; font-size: .75rem; overflow-wrap: anywhere; }
        .pl-title { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        @media (max-width: 1199.98px) {
            .pl-filters { grid-template-columns: 1fr 1fr; }
            .pl-filters > .input-group { grid-column: 1 / -1; }
        }
        @media (max-width: 767.98px) {
            .pl-table thead { display: none; }
            .pl-table, .pl-table tbody { display: block; }
            .pl-row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; padding: .9rem 0; border-bottom: 1px solid var(--color-border); }
            .pl-table .pl-row td { border: 0; padding: 0; }
            .pl-row td:first-child, .pl-row td:last-child { flex-basis: 100%; }
        }
    </style>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @error('sheet_url')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
    @error('sheet_file')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
    @error('ids')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
    @error('is_active')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
    @error('stock_check')
        <div class="alert alert-warning">{{ $message }}</div>
    @enderror
    @foreach ($stockOutages as $vendor => $outage)
        @php $outageEndsAt = $outage['since']->copy()->addHours(\App\Services\Vendor\ProductStockMonitor::OUTAGE_GRACE_HOURS); @endphp
        <div class="alert alert-danger">
            <div class="fw-semibold"><i class="bi bi-exclamation-octagon-fill me-1"></i> {{ ProductList::ORIGINS[$vendor] }} can't be reached — its stock isn't being updated (since {{ $outage['since']->diffForHumans() }}).</div>
            <div class="small">{{ $outage['message'] }}</div>
            @if ($autoDeactivate)
                <div class="small">{{ $outageEndsAt->isFuture() ? 'If this isn\'t fixed, all active '.ProductList::ORIGINS[$vendor].' products will be deactivated '.$outageEndsAt->diffForHumans().'.' : 'This has lasted over 24 hours, so its products have been deactivated.' }}</div>
            @endif
        </div>
    @endforeach
    @if ($errorCount = $autoDeactivatedCounts['api_error'] ?? 0)
        <div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-exclamation-triangle-fill me-1"></i> <strong>{{ $errorCount }}</strong> {{ Str::plural('product', $errorCount) }} deactivated because of an API error.</span>
            <a href="{{ route('admin.products', ['stock' => 'api_error']) }}" class="btn btn-sm btn-danger">Show</a>
        </div>
    @endif
    @if ($uncertainDesignCount)
        <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-images me-1"></i> <strong>{{ $uncertainDesignCount }}</strong> {{ Str::plural('product', $uncertainDesignCount) }} with designs the AliExpress sync couldn't tell apart — check the design before paying for their orders.</span>
            <a href="{{ route('admin.products', ['issue' => 'check_design']) }}" class="btn btn-sm btn-warning">Show</a>
        </div>
    @endif
    @if ($readyIds->isNotEmpty())
        <div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-check-circle-fill me-1"></i> <strong>{{ $readyIds->count() }}</strong> auto-deactivated {{ Str::plural('product', $readyIds->count()) }} available again — activate when you're ready.</span>
            <a href="{{ route('admin.products', ['stock' => 'ready']) }}" class="btn btn-sm btn-success">Show</a>
        </div>
    @endif
    @if ($sheetImport)
        @php
            $importStatus = app(\App\Services\GoogleSheets\ProductSheetImportStatus::class);
            $importStale = $importStatus->isStale($sheetImport);
            $importActive = $importStatus->isActive($sheetImport) && ! $importStale;
        @endphp
        <div class="alert {{ $importActive ? 'alert-info' : ($sheetImport['status'] === 'completed' ? 'alert-success' : ($importStale ? 'alert-warning' : 'alert-danger')) }} d-flex justify-content-between align-items-start gap-3" id="sheetImportStatus">
            <div>
                @if ($importActive)
                    <div class="fw-semibold"><span class="spinner-border spinner-border-sm me-2" role="status"></span>Importing from Google Sheet…</div>
                    <div class="small">{{ $sheetImport['rows_done'] }} of {{ $sheetImport['total_rows'] }} rows checked, {{ $sheetImport['summary']['created'] }} draft products created so far. It runs in the background in short steps (about one a minute), so you can leave this page — it refreshes itself.</div>
                @elseif ($importStale)
                    <div class="fw-semibold">The Google Sheet import hasn't moved for over {{ $importStatus::STALE_AFTER_MINUTES }} minutes ({{ $sheetImport['rows_done'] }} of {{ $sheetImport['total_rows'] }} rows).</div>
                    <div class="small">Background work runs from the cPanel cron job for <code>php artisan schedule:run</code> (every minute) — check it's set up. The import carries on by itself once it runs, or you can start it again.</div>
                @elseif ($sheetImport['status'] === 'completed')
                    <div class="fw-semibold">Google Sheet import finished.</div>
                    <div class="small">{{ $sheetImport['message'] }}</div>
                @else
                    <div class="fw-semibold">The Google Sheet import stopped.</div>
                    <div class="small">{{ $sheetImport['error'] }}</div>
                @endif
            </div>
            @unless ($importActive)
                <form action="{{ route('admin.products.import-sheet.dismiss') }}" method="POST">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-close" title="Dismiss"></button>
                </form>
            @endunless
        </div>
        @if ($importActive)
            <script>setTimeout(() => window.location.reload(), 20000);</script>
        @endif
    @endif
    @if ($preview = session('sheetDeletePreview'))
        @php
            $deleteCount = $preview['inactive'] + ($preview['include_active'] ? $preview['active'] : 0);
        @endphp
        <div class="alert alert-warning">
            @if ($preview['changed'])
                <div class="fw-semibold mb-1">The sheet changed since the last check — nothing was deleted. Review the new numbers below.</div>
            @endif
            <div>This sheet's import created <strong>{{ $preview['inactive'] }}</strong> inactive and <strong>{{ $preview['active'] }}</strong> active products still in the store.</div>
            @if (! $preview['include_active'] && $preview['active'] > 0)
                <div class="small">The {{ $preview['active'] }} active ones will be kept — tick "Also delete active products" to include them.</div>
            @endif
            @if ($deleteCount > 0)
                <form action="{{ route('admin.products.delete-sheet') }}" method="POST" class="d-flex gap-2 mt-2" onsubmit="return confirm('Permanently delete {{ $deleteCount }} products? This cannot be undone.');">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="sheet_url" value="{{ $preview['sheet_url'] }}">
                    <input type="hidden" name="include_active" value="{{ $preview['include_active'] ? 1 : 0 }}">
                    <input type="hidden" name="expected_count" value="{{ $deleteCount }}">
                    <button type="submit" class="btn btn-danger btn-sm">Delete {{ $deleteCount }} products</button>
                    <a href="{{ route('admin.products') }}" class="btn btn-outline-secondary btn-sm">Cancel</a>
                </form>
            @else
                <div class="small mt-1">Nothing to delete.</div>
            @endif
        </div>
    @endif

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="small text-muted-slate">Everything in your store catalog. Only active products are visible to customers.</div>
        <div class="d-flex flex-wrap gap-2 pl-actions">
            @if (auth()->user()->hasAnyRole(['admin', 'super-admin']))
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadSheetModal"><i class="bi bi-upload"></i> Upload Sheet</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#importSheetModal"><i class="bi bi-file-earmark-spreadsheet"></i> Import from Google Sheet</button>
                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteSheetModal"><i class="bi bi-file-earmark-x"></i> Delete from Google Sheet</button>
            @endif
            <a href="{{ route('admin.products.create-manual') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-pencil-square"></i> Add Manually</a>
            <a href="{{ route('admin.products-selected') }}" class="btn btn-accent btn-sm"><i class="bi bi-plus-lg"></i> Source New Product</a>
        </div>
    </div>

    @if ($canDelete)
        <form action="{{ route('admin.products.auto-deactivate') }}" method="POST" class="card-surface p-3 mb-3 d-flex flex-row align-items-center justify-content-between flex-wrap gap-2">
            @csrf
            <input type="hidden" name="enabled" value="{{ $autoDeactivate ? 0 : 1 }}">
            <div>
                <div class="fw-semibold small">Auto-deactivate unavailable products: <span class="{{ $autoDeactivate ? 'text-success' : 'text-muted-slate' }}">{{ $autoDeactivate ? 'On' : 'Off' }}</span></div>
                <div class="small text-muted-slate">Printful, CJ and AliExpress products on sale are checked every few hours, the rest once a day. When this is on, ones that are out of stock, no longer offered or can't be checked are taken off sale. Only you can put them back.</div>
            </div>
            <button type="submit" class="btn btn-sm {{ $autoDeactivate ? 'btn-outline-secondary' : 'btn-accent' }}">{{ $autoDeactivate ? 'Turn off' : 'Turn on' }}</button>
        </form>

        <form action="{{ route('admin.products.low-stock-threshold') }}" method="POST" class="card-surface p-3 mb-3 d-flex flex-row align-items-center justify-content-between flex-wrap gap-2">
            @csrf
            <div>
                <label for="lowStockThreshold" class="fw-semibold small">Low stock alert level</label>
                <div class="small text-muted-slate">Sends a Telegram alert when a CJ or AliExpress variant drops to this many or fewer. 0 turns these alerts off.</div>
            </div>
            <div class="d-flex gap-2">
                <input type="number" id="lowStockThreshold" name="threshold" value="{{ old('threshold', $lowStockThreshold) }}" min="0" max="1000" required class="form-control form-control-sm" style="width:90px">
                <button type="submit" class="btn btn-sm btn-outline-secondary">Save</button>
            </div>
        </form>
    @endif

    <nav class="pl-tabs mb-3" aria-label="Filter by status">
        @foreach (['' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'] as $key => $label)
            <a href="{{ $urlWith(['status' => $key]) }}" class="pl-tab {{ (string) $filters['status'] === $key ? 'active' : '' }}">{{ $label }} <span class="pl-tab__count">{{ number_format($key === '' ? array_sum($statusCounts) : $statusCounts[$key]) }}</span></a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('admin.products') }}" class="pl-filters mb-3">
            @if ($filters['status'])
                <input type="hidden" name="status" value="{{ $filters['status'] }}">
            @endif
            @if ($perPage !== 20)
                <input type="hidden" name="per_page" value="{{ $perPage }}">
            @endif
            <div class="input-group input-group-sm">
                <input type="search" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="Search by name or SKU…" aria-label="Search products">
                <button class="btn btn-outline-secondary" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
            </div>
            <select name="origin" class="form-select form-select-sm" aria-label="Origin" onchange="this.form.submit()">
                <option value="">All origins</option>
                @foreach (ProductList::ORIGINS as $key => $label)
                    <option value="{{ $key }}" @selected($filters['origin'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="category" class="form-select form-select-sm" aria-label="Category" onchange="this.form.submit()">
                <option value="">All categories</option>
                @foreach ($categories as $key => $label)
                    <option value="{{ $key }}" @selected($filters['category'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="price" class="form-select form-select-sm" aria-label="Price" onchange="this.form.submit()">
                <option value="">Any price</option>
                @foreach (ProductList::PRICES as $key => [$label])
                    <option value="{{ $key }}" @selected($filters['price'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="issue" class="form-select form-select-sm" aria-label="Missing details" onchange="this.form.submit()">
                <option value="">Any details</option>
                @foreach (ProductList::ISSUES as $key => $label)
                    <option value="{{ $key }}" @selected($filters['issue'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="stock" class="form-select form-select-sm" aria-label="Stock check" onchange="this.form.submit()">
                <option value="">Any stock check</option>
                @foreach (ProductList::STOCK as $key => $label)
                    <option value="{{ $key }}" @selected($filters['stock'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="sort" class="form-select form-select-sm" aria-label="Sort by" onchange="this.form.submit()">
                @foreach (ProductList::SORTS as $key => [$label])
                    <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                @endforeach
            </select>
    </form>

    @if ($chips)
        <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
            @foreach ($chips as $key => $label)
                <a href="{{ $urlWith([$key => null]) }}" class="filter-chip pl-chip" aria-label="Remove filter {{ $label }}">{{ $label }} <i class="bi bi-x-lg" aria-hidden="true"></i></a>
            @endforeach
            <a href="{{ route('admin.products') }}" class="small ms-1">Clear all</a>
        </div>
    @endif

    <div class="table-admin p-3">
        @if ($canDelete && $products->isNotEmpty())
            <div class="pl-bulk">
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" id="plSelectAll" autocomplete="off">
                    <label class="form-check-label small" for="plSelectAll">Select all on this page</label>
                </div>
                <div class="d-none align-items-center gap-2" id="plBulkActions">
                    <span class="small fw-semibold" aria-live="polite"><span data-pl-count>0</span> selected</span>
                    <button type="submit" form="plActivateForm" class="btn btn-sm btn-success"><i class="bi bi-play-circle"></i> Activate selected</button>
                    <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#plBulkModal"><i class="bi bi-trash3"></i> Delete selected</button>
                </div>
            </div>
        @endif
        <table class="table table-admin pl-table align-middle mb-0">
            <thead>
                <tr>
                    @php
                        $sortColumns = [
                            'title' => 'Product',
                            'variants' => 'Variants',
                            'origin' => 'Origin',
                            'price' => 'Price',
                            'status' => 'Status',
                        ];
                    @endphp
                    @foreach ($sortColumns as $key => $label)
                        @php
                            $isAsc = $sort === "{$key}_asc";
                            $isDesc = $sort === "{$key}_desc";
                            $nextSort = $isAsc ? "{$key}_desc" : "{$key}_asc";
                        @endphp
                        <th>
                            <a href="{{ request()->fullUrlWithQuery(['sort' => $nextSort, 'page' => null]) }}" class="text-reset text-decoration-none d-inline-flex align-items-center gap-1">
                                {{ $label }}
                                <i class="bi {{ $isAsc ? 'bi-sort-up' : ($isDesc ? 'bi-sort-down' : 'bi-arrow-down-up text-muted-slate') }}" style="font-size:.75rem"></i>
                            </a>
                        </th>
                    @endforeach
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($products as $product)
                    @php
                        $isReady = $readyIds->contains($product->id);
                        $autoReason = $product->is_active ? null : $product->auto_deactivated_reason;
                        $isChecked = isset(\App\Services\Vendor\ProductStockMonitor::VENDORS[$product->source_vendor]);
                    @endphp
                    <tr class="pl-row {{ $isReady ? 'pl-row--ready' : ($autoReason === 'api_error' ? 'pl-row--error' : '') }}">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                @if ($canDelete)
                                    <input class="form-check-input pl-check flex-shrink-0 m-0 me-1" type="checkbox" name="ids[]" value="{{ $product->id }}" form="plBulkForm" autocomplete="off" aria-label="Select {{ $product->title }}" @if ($product->is_active) data-active @endif>
                                @endif
                                <div class="cart-item__image" style="width:40px;height:40px">
                                    <img src="{{ $product->images[0] ?? 'https://placehold.co/80x80/F8FAFC/64748B?text=No+Image' }}" alt="" loading="lazy">
                                </div>
                                <span class="pl-title" title="{{ $product->title }}">{{ $product->title }}</span>
                            </div>
                        </td>
                        <td>{{ $product->variants_count }} <span class="d-md-none small text-muted-slate">{{ Str::plural('variant', $product->variants_count) }}</span>
                            @if ($product->stock_total !== null)
                                <div class="small text-muted-slate text-nowrap" title="Stock of all active variants{{ $product->stock_checked_at ? ', last checked '.$product->stock_checked_at->diffForHumans() : '' }}">{{ number_format($product->stock_total) }} in stock{{ $autoReason === 'api_error' && ! $isReady ? ' (old)' : '' }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($product->source_vendor === 'printful')
                                <span class="badge rounded-pill" style="background:#EDE9FE;color:#6D28D9">Printful</span>
                            @elseif ($product->source_vendor === 'cj')
                                <span class="badge rounded-pill" style="background:#DBEAFE;color:#1E40AF">CJDropshipping</span>
                            @elseif ($product->source_vendor === 'manual')
                                <span class="badge rounded-pill" style="background:#F1F5F9;color:#475569">Manual</span>
                            @elseif ($product->source_vendor === 'aliexpress')
                                <span class="badge rounded-pill" style="background:#FFEDD5;color:#C2410C">AliExpress</span>
                            @else
                                <span class="text-muted-slate small">—</span>
                            @endif
                            @if ($product->is_customizable)
                                <span class="badge rounded-pill" style="background:#FEF3C7;color:#B45309"><i class="bi bi-brush"></i> Custom</span>
                            @endif
                            @if ($product->source_vendor === 'printful' && ($missingDesign = $product->activeVariantsMissingDesign()->count()))
                                <a href="{{ route('admin.products.edit', $product) }}" class="badge rounded-pill text-decoration-none" style="background:#FEE2E2;color:#B91C1C"
                                   title="{{ $missingDesign }} variant(s) have no print file — Printful will reject their orders. Add a design on the edit page.">
                                    <i class="bi bi-exclamation-triangle"></i> No design
                                </a>
                            @endif
                        </td>
                        <td>${{ number_format($product->price, 2) }}</td>
                        <td>
                            @if ($product->is_active)
                                <span class="badge-status-paid">Active</span>
                            @else
                                <span class="badge-status-hold">Inactive</span>
                            @endif
                            @if ($isReady)
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#DCFCE7;color:#166534"><i class="bi bi-check-circle"></i> {{ $autoReason === 'out_of_stock' ? 'Back in stock' : 'Ready to activate' }}</span></div>
                            @elseif ($autoReason === 'api_error')
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#DC2626;color:#fff"><i class="bi bi-exclamation-triangle"></i> Auto: API error</span></div>
                                <div class="pl-stock-note text-danger mt-1">{{ Str::limit($product->stock_check_error, 140) }}</div>
                            @elseif ($autoReason === 'out_of_stock')
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#FEF3C7;color:#92400E">Auto: out of stock</span></div>
                            @elseif ($autoReason === 'not_available')
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#E2E8F0;color:#334155">Auto: not available</span></div>
                            @elseif ($product->source_missing_since)
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#E2E8F0;color:#334155">Not found at source</span></div>
                            @elseif ($product->stock_check_error)
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#FEE2E2;color:#B91C1C" title="{{ $product->stock_check_error }}">Can't check stock</span></div>
                            @endif
                            @if ($product->uncertain_designs_count)
                                <div class="mt-1"><span class="badge rounded-pill" style="background:#FEF3C7;color:#92400E"><i class="bi bi-images"></i> Check design ({{ $product->uncertain_designs_count }})</span></div>
                            @endif
                            @if ($autoReason && ! $isReady && $product->auto_deactivated_at)
                                <div class="pl-stock-note text-muted-slate" title="{{ $product->auto_deactivated_at }}">{{ $product->auto_deactivated_at->diffForHumans() }}</div>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="table-actions justify-content-end">
                                @if ($isChecked && ($autoReason || $product->stock_check_error || $product->source_missing_since))
                                    <form action="{{ route('admin.products.check-stock', $product) }}" method="POST" onsubmit="this.querySelector('button').disabled = true">
                                        @csrf
                                        <button type="submit" class="btn-icon" title="Check again"><i class="bi bi-arrow-repeat"></i></button>
                                    </form>
                                @endif
                                <a href="{{ route('admin.products.edit', $product) }}" class="btn-icon btn-icon-accent" title="Edit"><i class="bi bi-pencil"></i></a>
                                @unless (auth()->user()->hasRole('employee') && ! auth()->user()->hasAnyRole(['admin', 'super-admin']))
                                    <form action="{{ route('admin.products.toggle-status', $product) }}" method="POST">
                                        @csrf
                                        @method('PUT')
                                        @if ($product->is_active)
                                            <button type="submit" class="btn-icon" title="Deactivate"><i class="bi bi-pause-circle"></i></button>
                                        @else
                                            <button type="submit" class="btn-icon btn-icon-positive" title="Activate"><i class="bi bi-play-circle"></i></button>
                                        @endif
                                    </form>
                                    <form action="{{ route('admin.products.destroy', $product) }}" method="POST" data-confirm="Permanently delete &quot;{{ $product->title }}&quot;? This cannot be undone." onsubmit="return confirm(this.dataset.confirm)">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-icon btn-icon-danger" title="Delete"><i class="bi bi-trash3"></i></button>
                                    </form>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted-slate py-4">
                        @if ($chips)
                            <div>No products match these filters.</div>
                            <a href="{{ route('admin.products') }}" class="btn btn-sm btn-outline-secondary mt-2">Clear filters</a>
                        @else
                            No products yet — source one from Printful or CJD, or add one manually.
                        @endif
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($products->total() > 0)
        <div class="d-flex align-items-center flex-wrap gap-3 mt-3">
            <div class="d-flex align-items-center gap-2 small text-muted-slate">
                <label for="plPerPage" class="text-nowrap">Per page</label>
                <select id="plPerPage" class="form-select form-select-sm" style="width:auto" onchange="location.href = this.value">
                    @foreach (ProductList::PER_PAGE as $size)
                        <option value="{{ $urlWith(['per_page' => $size === 20 ? null : $size]) }}" @selected($perPage === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            @if ($products->hasPages())
                <div class="flex-grow-1">{{ $products->links() }}</div>
            @endif
        </div>
    @endif

    @if ($canDelete && $products->isNotEmpty())
        <form action="{{ route('admin.products.bulk-activate') }}" method="POST" id="plActivateForm">
            @csrf
        </form>
        <div class="modal fade" id="plBulkModal" tabindex="-1" aria-labelledby="plBulkTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form action="{{ route('admin.products.bulk-destroy') }}" method="POST" class="modal-content" id="plBulkForm">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h5 class="modal-title" id="plBulkTitle">Delete <span data-pl-count>0</span> selected?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>This permanently deletes the products, with their variants and reviews, from your store. It cannot be undone.</p>
                        <div class="alert alert-danger" id="plActiveNotice"><strong data-pl-active>0</strong> of them are active — customers can buy them right now.</div>
                        <p class="small text-muted-slate mb-0">Products with an order not yet sent to the supplier are kept.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete <span data-pl-count>0</span></button>
                    </div>
                </form>
            </div>
        </div>
        <script>
            (function () {
                var checks = Array.from(document.querySelectorAll('.pl-check'));
                var all = document.getElementById('plSelectAll');
                var actions = document.getElementById('plBulkActions');

                function refresh() {
                    var checked = checks.filter(function (c) { return c.checked; });
                    var active = checked.filter(function (c) { return c.hasAttribute('data-active'); }).length;

                    all.checked = checked.length === checks.length;
                    all.indeterminate = checked.length > 0 && !all.checked;
                    actions.classList.toggle('d-none', checked.length === 0);
                    actions.classList.toggle('d-flex', checked.length > 0);
                    document.querySelectorAll('[data-pl-count]').forEach(function (el) { el.textContent = checked.length; });
                    document.querySelector('[data-pl-active]').textContent = active;
                    document.getElementById('plActiveNotice').classList.toggle('d-none', active === 0);
                }

                // The checkboxes belong to the delete form, so copy them over.
                document.getElementById('plActivateForm').addEventListener('submit', function () {
                    var form = this;
                    form.querySelectorAll('[name="ids[]"]').forEach(function (el) { el.remove(); });
                    checks.filter(function (c) { return c.checked; }).forEach(function (c) {
                        var input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'ids[]';
                        input.value = c.value;
                        form.appendChild(input);
                    });
                });

                all.addEventListener('change', function () {
                    checks.forEach(function (c) { c.checked = all.checked; });
                    refresh();
                });
                checks.forEach(function (c) { c.addEventListener('change', refresh); });
                refresh();
            })();
        </script>
    @endif

    @if (auth()->user()->hasAnyRole(['admin', 'super-admin']))
        <div class="modal fade" id="uploadSheetModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form action="{{ route('admin.products.upload-sheet') }}" method="POST" enctype="multipart/form-data" class="modal-content" onsubmit="this.querySelector('[type=submit]').disabled = true; this.querySelector('[type=submit]').textContent = 'Importing…';">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Upload Sheet</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted-slate">Upload an Excel file (.xlsx) laid out like the store's product sheet: a <strong>Products</strong> tab (ID, Title, Description, Price, Compare At Price, Source Vendor, Category, Subcategory, Source URL) and a <strong>Variants</strong> tab whose "Product ID" matches a product's "ID" (SKU, Option Label, Color, Size, Cost Price, Price, Stock Status, Active).</p>
                        <ul class="small text-muted-slate ps-3">
                            <li>Every product becomes an <strong>inactive draft</strong> with its variants — the file has no photos, so add them (e.g. "Fetch from AliExpress") before activating.</li>
                            <li>Products already in the store (same AliExpress / CJ item or link) are skipped, so it's safe to upload the same file again.</li>
                            <li>Categories and subcategories are matched by name; missing ones are created inactive.</li>
                        </ul>
                        <label class="form-label small" for="uploadSheetFile">Excel file</label>
                        <input type="file" name="sheet_file" id="uploadSheetFile" class="form-control" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-accent">Import</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="modal fade" id="importSheetModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form action="{{ route('admin.products.import-sheet') }}" method="POST" class="modal-content" onsubmit="this.querySelector('[type=submit]').disabled = true; this.querySelector('[type=submit]').textContent = 'Reading the sheet…';">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Import from Google Sheet</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted-slate">Every row with an AliExpress or CJ Dropshipping link becomes an <strong>inactive draft</strong> product, filed under a category named after its tab and its "Subcategory" column (created inactive if they don't exist yet). Rows already imported are skipped, so it's safe to run again after adding rows. The import runs in the background — its progress shows at the top of this page.</p>
                        <ul class="small text-muted-slate ps-3">
                            <li><strong>AliExpress:</strong> open each draft and use "Fetch from AliExpress" (Chrome extension) to add photos and variants.</li>
                            <li><strong>CJ:</strong> photos, description and the variant list are fetched from CJ during the import — open each draft and tick the variants to sell under "Add More Variants". CJ allows about one request a second, so a few hundred CJ rows take a few minutes.</li>
                        </ul>
                        <p class="small text-muted-slate">The sheet must be shared (Viewer) with the Google service account set up under Gateway Settings.</p>
                        <label class="form-label small" for="importSheetUrl">Google Sheet link</label>
                        <input type="url" name="sheet_url" id="importSheetUrl" class="form-control" placeholder="https://docs.google.com/spreadsheets/d/…" value="{{ old('sheet_url') }}" required>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-accent">Import</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="modal fade" id="deleteSheetModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form action="{{ route('admin.products.delete-sheet.preview') }}" method="POST" class="modal-content" onsubmit="this.querySelector('[type=submit]').disabled = true; this.querySelector('[type=submit]').textContent = 'Checking…';">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Delete from Google Sheet</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted-slate">Finds the products that importing this sheet created (matched by each row's AliExpress or CJ link) and shows how many there are — <strong>nothing is deleted until you confirm</strong> on the next screen. Products added any other way, such as with the Chrome extension or from CJ Research, are never touched, and the sheet itself isn't changed.</p>
                        <p class="small text-muted-slate">To delete only some products, use a sheet that contains just those rows. Importing the same sheet again later brings deleted products back as drafts.</p>
                        <label class="form-label small" for="deleteSheetUrl">Google Sheet link</label>
                        <input type="url" name="sheet_url" id="deleteSheetUrl" class="form-control mb-3" placeholder="https://docs.google.com/spreadsheets/d/…" required>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="include_active" value="1" id="deleteSheetIncludeActive">
                            <label class="form-check-label small" for="deleteSheetIncludeActive">Also delete active products (on sale right now)</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-danger">Check</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</x-admin-layout>
