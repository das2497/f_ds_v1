<x-admin-layout title="Selected Products">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @php
        $pendingCount = $candidates->where('status', '!=', 'listed')->count();
        $publishedCount = $candidates->where('status', 'listed')->count();
        $totalBaseCost = $candidates->sum('base_cost');
    @endphp

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Total Selected</div>
                <div class="stat-card__value">{{ $candidates->count() }}</div>
                <div class="small text-muted-slate mt-1">From Printful, CJD &amp; AliExpress</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Pending Customization</div>
                <div class="stat-card__value">{{ $pendingCount }}</div>
                <div class="small text-muted-slate mt-1">Still need pricing &amp; listing details</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Published</div>
                <div class="stat-card__value">{{ $publishedCount }}</div>
                <div class="small text-muted-slate mt-1">Live in your catalog</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Total Base Cost</div>
                <div class="stat-card__value">${{ number_format($totalBaseCost, 2) }}</div>
                <div class="small text-muted-slate mt-1">Combined vendor cost</div>
            </div>
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="small text-muted-slate">Products added from Printful/CJD research. Customize pricing &amp; listing details, then publish to your live catalog.</div>
        <div class="d-flex gap-2">
            <a href="{{ route('admin.products-research-printful') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-plus-lg"></i> Browse Printful</a>
            <a href="{{ route('admin.products-research-cjd') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-plus-lg"></i> Browse CJD</a>
        </div>
    </div>

    @if ($candidates->isNotEmpty())
        <div class="d-flex justify-content-end align-items-center mb-2 gap-2">
            <label for="statusFilter" class="small text-muted-slate mb-0">Filter:</label>
            <select id="statusFilter" class="form-select form-select-sm" style="width:auto" onchange="window.filterSelectedProducts(this.value)">
                <option value="all">All statuses</option>
                <option value="pending">Pending Customization</option>
                <option value="listed">Published</option>
            </select>
        </div>
    @endif

    <div class="table-admin p-3">
        <table class="table table-admin align-middle mb-0" id="selectedProductsTable">
            <thead>
                <tr><th>Product</th><th>Source</th><th>Base Cost</th><th>Date Added</th><th>Status</th><th class="text-end">Actions</th></tr>
            </thead>
            <tbody>
                @forelse ($candidates as $candidate)
                    <tr data-status="{{ $candidate->status === 'listed' ? 'listed' : 'pending' }}">
                        <td class="d-flex align-items-center gap-2">
                            <div class="cart-item__image" style="width:44px;height:44px;flex-shrink:0">
                                <img src="{{ $candidate->preview_image_url ?? 'https://placehold.co/100x100/F8FAFC/64748B?text=No+Image' }}" style="width:100%;height:100%;object-fit:cover;border-radius:8px">
                            </div>
                            <span title="{{ $candidate->title }}" style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">{{ $candidate->title }}</span>
                        </td>
                        <td>
                            @if ($candidate->vendor === 'printful')
                                <span class="badge rounded-pill" style="background:#EDE9FE;color:#6D28D9">Printful</span>
                            @elseif ($candidate->vendor === 'cj')
                                <span class="badge rounded-pill" style="background:#DBEAFE;color:#1E40AF">CJDropshipping</span>
                            @else
                                <span class="badge rounded-pill" style="background:#FEF3C7;color:#92400E">AliExpress</span>
                            @endif
                        </td>
                        <td>${{ number_format($candidate->base_cost, 2) }}</td>
                        <td class="small text-muted-slate">{{ $candidate->selected_at?->format('M j, Y') }}</td>
                        <td>
                            @if ($candidate->status === 'listed')
                                <span class="badge-status-paid">Published</span>
                            @else
                                <span class="badge-status-hold">Pending Customization</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-2">
                                @if ($candidate->status === 'listed')
                                    <a href="{{ route('admin.products') }}" class="btn btn-sm btn-outline-secondary">View Listing</a>
                                @else
                                    <a href="{{ route('admin.products.create', $candidate) }}" class="btn btn-sm btn-accent">Customize &amp; List</a>
                                @endif
                                <form action="{{ route('admin.products-selected.destroy', $candidate) }}" method="POST" onsubmit="return confirm('Remove &quot;{{ addslashes($candidate->title) }}&quot; from your selected products? This cannot be undone.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove from selection">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted-slate py-5">
                        <i class="bi bi-inbox" style="font-size:2rem"></i>
                        <div class="mt-2">No products selected yet.</div>
                        <div class="small">Browse Printful or CJD above to add products for review.</div>
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($candidates->isNotEmpty())
        <script>
            window.filterSelectedProducts = function (value) {
                document.querySelectorAll('#selectedProductsTable tbody tr[data-status]').forEach(function (row) {
                    row.style.display = (value === 'all' || row.dataset.status === value) ? '' : 'none';
                });
            };
        </script>
    @endif
</x-admin-layout>
