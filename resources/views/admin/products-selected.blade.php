@php
    use App\Http\Controllers\Admin\SelectedProductController as Selected;

    // Only non-default values, so URLs stay short. Page always resets.
    $params = array_filter($filters + ['sort' => $sort === 'newest' ? null : $sort, 'per_page' => $perPage === 25 ? null : $perPage], 'filled');
    $urlWith = fn (array $changes) => route('admin.products-selected', array_filter(array_merge($params, $changes), 'filled'));

    $chips = array_filter([
        'q' => $filters['q'] !== '' ? "“{$filters['q']}”" : null,
        'source' => $filters['source'] ? Selected::SOURCES[$filters['source']] : null,
        'cost' => $filters['cost'] ? 'Cost: '.Selected::COSTS[$filters['cost']][0] : null,
        'added' => $filters['added'] ? 'Added: '.Selected::ADDED[$filters['added']] : null,
        'stage' => $filters['stage'] ? Selected::STAGES[$filters['stage']] : null,
    ]);

    $stageBadges = ['pending' => 'badge-status-processing', 'draft' => 'badge-status-hold', 'live' => 'badge-status-paid', 'deleted' => 'badge-status-failed'];
    $stageHints = [
        'pending' => 'Set a price and publish it to your store',
        'draft' => 'In your catalog, but not visible to customers',
        'live' => 'Customers can buy it now',
        'deleted' => 'Its store product was deleted',
    ];
    $sourceStyles = ['printful' => 'background:#EDE9FE;color:#6D28D9', 'cj' => 'background:#DBEAFE;color:#1E40AF', 'aliexpress' => 'background:#FEF3C7;color:#92400E'];
@endphp
<x-admin-layout title="Selected Products">
    <style>
        .sp-tabs { display: flex; gap: .25rem; overflow-x: auto; border-bottom: 1px solid var(--color-border); }
        .sp-tab { display: inline-flex; align-items: center; gap: .5rem; padding: .65rem .9rem; white-space: nowrap; font-size: .9rem; font-weight: 600; color: var(--color-text-muted); text-decoration: none; border-bottom: 2px solid transparent; }
        .sp-tab:hover { color: var(--color-text); }
        .sp-tab.active { color: var(--color-accent); border-bottom-color: var(--color-accent); }
        .sp-tab__count { font-size: .75rem; padding: .1rem .5rem; border-radius: 999px; background: var(--color-surface); border: 1px solid var(--color-border); }
        .sp-filters { display: grid; grid-template-columns: minmax(220px, 1fr) repeat(4, auto); gap: .5rem; }
        .sp-chip { background: var(--color-surface); }
        .sp-thumb { width: 56px; height: 56px; flex-shrink: 0; border-radius: 10px; object-fit: cover; background: var(--color-bg); }
        .sp-bulk { display: flex; align-items: center; flex-wrap: wrap; gap: .75rem; min-height: 31px; margin-bottom: .75rem; }
        .sp-row:has(.sp-check:checked) { --bs-table-bg: rgba(37, 99, 235, .08); }
        .sp-check, #spSelectAll, #spIncludeListed { border-color: var(--color-text-muted); }
        .sp-title { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-weight: 600; }
        .sp-table { --bs-table-bg: transparent; }
        .sp-table td { padding-top: .75rem; padding-bottom: .75rem; }
        .sp-table th, .sp-table [class*="badge-status-"] { white-space: nowrap; }
        .sp-action { white-space: nowrap; padding: .3rem .85rem; font-size: .85rem; }
        @media (max-width: 991.98px) {
            .sp-filters { grid-template-columns: 1fr 1fr; }
            .sp-filters > .input-group { grid-column: 1 / -1; }
        }
        @media (max-width: 767.98px) {
            .sp-table thead { display: none; }
            .sp-table, .sp-table tbody { display: block; }
            .sp-row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; padding: .9rem 0; border-bottom: 1px solid var(--color-border); }
            .sp-table .sp-row td { border: 0; padding: 0; }
            .sp-row td:first-child, .sp-row td:last-child { flex-basis: 100%; }
        }
    </style>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @error('ids')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="small text-muted-slate">Products you picked from suppliers. Set a price and publish them to your store.</div>
        <div class="d-flex gap-2">
            <a href="{{ route('admin.products-research-printful') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-plus-lg"></i> Browse Printful</a>
            <a href="{{ route('admin.products-research-cjd') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-plus-lg"></i> Browse CJD</a>
        </div>
    </div>

    @if ($total > 0)
        <nav class="sp-tabs mb-3" aria-label="Filter by status">
            <a href="{{ $urlWith(['stage' => null]) }}" class="sp-tab {{ $filters['stage'] ? '' : 'active' }}">All <span class="sp-tab__count">{{ number_format(array_sum($stageCounts)) }}</span></a>
            @foreach (Selected::STAGES as $key => $label)
                @if ($key !== 'deleted' || $stageCounts[$key] > 0 || $filters['stage'] === $key)
                    <a href="{{ $urlWith(['stage' => $key]) }}" class="sp-tab {{ $filters['stage'] === $key ? 'active' : '' }}" title="{{ $stageHints[$key] }}">{{ $label }} <span class="sp-tab__count">{{ number_format($stageCounts[$key]) }}</span></a>
                @endif
            @endforeach
        </nav>

        <form method="GET" action="{{ route('admin.products-selected') }}" class="sp-filters mb-3">
            @if ($filters['stage'])
                <input type="hidden" name="stage" value="{{ $filters['stage'] }}">
            @endif
            @if ($perPage !== 25)
                <input type="hidden" name="per_page" value="{{ $perPage }}">
            @endif
            <div class="input-group input-group-sm">
                <input type="search" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="Search by name, category or supplier ID…" aria-label="Search selected products">
                <button class="btn btn-outline-secondary" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
            </div>
            <select name="source" class="form-select form-select-sm" aria-label="Source" onchange="this.form.submit()">
                <option value="">All sources</option>
                @foreach (Selected::SOURCES as $key => $label)
                    <option value="{{ $key }}" @selected($filters['source'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="cost" class="form-select form-select-sm" aria-label="Cost" onchange="this.form.submit()">
                <option value="">Any cost</option>
                @foreach (Selected::COSTS as $key => [$label])
                    <option value="{{ $key }}" @selected($filters['cost'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="added" class="form-select form-select-sm" aria-label="Date added" onchange="this.form.submit()">
                <option value="">Added any time</option>
                @foreach (Selected::ADDED as $key => $label)
                    <option value="{{ $key }}" @selected($filters['added'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="sort" class="form-select form-select-sm" aria-label="Sort by" onchange="this.form.submit()">
                @foreach (Selected::SORTS as $key => [$label])
                    <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </form>

        @if ($chips)
            <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
                @foreach ($chips as $key => $label)
                    <a href="{{ $urlWith([$key => null]) }}" class="filter-chip sp-chip" aria-label="Remove filter {{ $label }}">{{ $label }} <i class="bi bi-x-lg" aria-hidden="true"></i></a>
                @endforeach
                <a href="{{ route('admin.products-selected') }}" class="small ms-1">Clear all</a>
            </div>
        @endif
    @endif

    <div class="table-admin p-3">
        @if ($candidates->isNotEmpty())
            <div class="sp-bulk">
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" id="spSelectAll" autocomplete="off">
                    <label class="form-check-label small" for="spSelectAll">Select all on this page</label>
                </div>
                <div class="d-none align-items-center gap-2" id="spBulkActions">
                    <span class="small fw-semibold" aria-live="polite"><span data-sp-count>0</span> selected</span>
                    <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#spBulkModal"><i class="bi bi-trash3"></i> Delete selected</button>
                </div>
            </div>
        @endif
        <table class="table table-admin sp-table align-middle mb-0">
            <thead>
                <tr><th>Product</th><th>Source</th><th>Cost</th><th>Store price</th><th>Added</th><th>Status</th><th class="text-end">Actions</th></tr>
            </thead>
            <tbody>
                @forelse ($candidates as $candidate)
                    @php
                        $listing = $candidate->listing();
                        $stage = $candidate->stage();
                        $removeWarning = "Remove \"{$candidate->title}\" from your selected products? This cannot be undone."
                            .($listing ? "\n\nIts store product stays, but loses its link to the supplier." : '');
                    @endphp
                    <tr class="sp-row">
                        <td>
                            <div class="d-flex align-items-center gap-3">
                                <input class="form-check-input sp-check flex-shrink-0 m-0" type="checkbox" name="ids[]" value="{{ $candidate->id }}" form="spBulkForm" autocomplete="off" aria-label="Select {{ $candidate->title }}" @if ($listing) data-listed @endif>
                                <img class="sp-thumb" src="{{ $candidate->preview_image_url ?: 'https://placehold.co/100x100/F8FAFC/64748B?text=No+Image' }}" alt="" loading="lazy">
                                <div style="min-width:0">
                                    <span class="sp-title" title="{{ $candidate->title }}">{{ $candidate->title }}</span>
                                    <div class="small text-muted-slate">
                                        {{ $candidate->category_hint ?: 'Uncategorized' }}
                                        @if ($candidate->variant_count)
                                            &middot; {{ $candidate->variant_count }} {{ Str::plural('variant', $candidate->variant_count) }}
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge rounded-pill" style="{{ $sourceStyles[$candidate->vendor] ?? '' }}">{{ Selected::SOURCES[$candidate->vendor] ?? $candidate->vendor }}</span></td>
                        <td>
                            @if ($candidate->base_cost > 0)
                                <span class="d-md-none small text-muted-slate">Cost</span> ${{ number_format($candidate->base_cost, 2) }}
                            @else
                                <span class="text-danger small text-nowrap" title="The supplier cost isn't known yet"><i class="bi bi-exclamation-circle"></i> No cost</span>
                            @endif
                        </td>
                        <td><span class="d-md-none small text-muted-slate">Price</span> {{ $listing ? '$'.number_format($listing->price, 2) : '—' }}</td>
                        <td class="small text-muted-slate text-nowrap">{{ $candidate->selected_at?->format('M j, Y') ?? '—' }}</td>
                        <td><span class="{{ $stageBadges[$stage] }}" title="{{ $stageHints[$stage] }}">{{ Selected::STAGES[$stage] }}</span></td>
                        <td class="text-end">
                            <div class="table-actions">
                                @if ($listing)
                                    @if ($stage === 'live')
                                        <a href="{{ route($listing->is_customizable ? 'custom-prints.show' : 'products.show', $listing) }}" target="_blank" rel="noopener" class="btn-icon btn-icon-accent" title="View in store" aria-label="View in store"><i class="bi bi-box-arrow-up-right"></i></a>
                                    @endif
                                    <a href="{{ route('admin.products.edit', $listing) }}" class="btn btn-sm btn-outline-secondary sp-action">Edit listing</a>
                                @else
                                    <a href="{{ route('admin.products.create', $candidate) }}" class="btn btn-sm btn-accent sp-action">{{ $stage === 'deleted' ? 'List again' : 'Set up & list' }}</a>
                                @endif
                                <form action="{{ route('admin.products-selected.destroy', $candidate) }}" method="POST" data-confirm="{{ $removeWarning }}" onsubmit="return confirm(this.dataset.confirm)">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn-icon btn-icon-danger" title="Remove from selection" aria-label="Remove from selection"><i class="bi bi-trash3"></i></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted-slate py-5">
                        @if ($total > 0)
                            <i class="bi bi-search" style="font-size:2rem"></i>
                            <div class="mt-2">No products match these filters.</div>
                            <a href="{{ route('admin.products-selected') }}" class="btn btn-sm btn-outline-secondary mt-2">Clear filters</a>
                        @else
                            <i class="bi bi-inbox" style="font-size:2rem"></i>
                            <div class="mt-2">No products selected yet.</div>
                            <div class="small">Browse Printful or CJD above to add products for review.</div>
                        @endif
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($candidates->isNotEmpty())
        <div class="modal fade" id="spBulkModal" tabindex="-1" aria-labelledby="spBulkTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form action="{{ route('admin.products-selected.bulk-destroy') }}" method="POST" class="modal-content" id="spBulkForm">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h5 class="modal-title" id="spBulkTitle">Delete <span data-sp-count>0</span> selected?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0">They will be removed from your selected products. This cannot be undone.</p>
                        <div class="alert alert-warning mt-3 mb-0" id="spListedNotice">
                            <div class="mb-2"><strong data-sp-listed>0</strong> of them already have a store product, so they will be kept. Deleting them leaves the store product in place but cuts its link to the supplier.</div>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="include_listed" value="1" id="spIncludeListed" autocomplete="off">
                                <label class="form-check-label" for="spIncludeListed">Delete those too</label>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="spBulkSubmit">Delete</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
            (function () {
                var checks = Array.from(document.querySelectorAll('.sp-check'));
                var all = document.getElementById('spSelectAll');
                var actions = document.getElementById('spBulkActions');
                var includeListed = document.getElementById('spIncludeListed');
                var submit = document.getElementById('spBulkSubmit');

                function refresh() {
                    var checked = checks.filter(function (c) { return c.checked; });
                    var listed = checked.filter(function (c) { return c.hasAttribute('data-listed'); }).length;
                    var deleting = checked.length - (includeListed.checked ? 0 : listed);

                    all.checked = checked.length === checks.length;
                    all.indeterminate = checked.length > 0 && !all.checked;
                    actions.classList.toggle('d-none', checked.length === 0);
                    actions.classList.toggle('d-flex', checked.length > 0);
                    document.querySelectorAll('[data-sp-count]').forEach(function (el) { el.textContent = checked.length; });
                    document.querySelector('[data-sp-listed]').textContent = listed;
                    document.getElementById('spListedNotice').classList.toggle('d-none', listed === 0);
                    submit.textContent = 'Delete ' + deleting;
                    submit.disabled = deleting === 0;
                }

                all.addEventListener('change', function () {
                    checks.forEach(function (c) { c.checked = all.checked; });
                    refresh();
                });
                checks.forEach(function (c) { c.addEventListener('change', refresh); });
                includeListed.addEventListener('change', refresh);
                // Every time the dialog opens, listed products are safe again.
                document.getElementById('spBulkModal').addEventListener('show.bs.modal', function () {
                    includeListed.checked = false;
                    refresh();
                });
                refresh();
            })();
        </script>
    @endif

    @if ($candidates->total() > 0)
        <div class="d-flex align-items-center flex-wrap gap-3 mt-3">
            <div class="d-flex align-items-center gap-2 small text-muted-slate">
                <label for="selectedPerPage" class="text-nowrap">Per page</label>
                <select id="selectedPerPage" class="form-select form-select-sm" style="width:auto" onchange="location.href = this.value">
                    @foreach (Selected::PER_PAGE as $size)
                        <option value="{{ $urlWith(['per_page' => $size === 25 ? null : $size]) }}" @selected($perPage === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            @if ($candidates->hasPages())
                <div class="flex-grow-1">{{ $candidates->links() }}</div>
            @endif
        </div>
    @endif
</x-admin-layout>
