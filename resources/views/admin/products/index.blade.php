<x-admin-layout title="Products">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @error('sheet_url')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
    @error('is_active')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror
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
        <form method="GET" class="d-flex gap-2">
            <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Search products..." style="width:220px">
            <select name="origin" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                <option value="">All Origins</option>
                <option value="printful" @selected(request('origin') === 'printful')>Printful</option>
                <option value="cj" @selected(request('origin') === 'cj')>CJDropshipping</option>
                <option value="manual" @selected(request('origin') === 'manual')>Manual</option>
                <option value="aliexpress" @selected(request('origin') === 'aliexpress')>AliExpress</option>
            </select>
            <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-search"></i></button>
        </form>
        <div class="d-flex gap-2">
            @if (auth()->user()->hasAnyRole(['admin', 'super-admin']))
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#importSheetModal"><i class="bi bi-file-earmark-spreadsheet"></i> Import from Google Sheet</button>
                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteSheetModal"><i class="bi bi-file-earmark-x"></i> Delete from Google Sheet</button>
            @endif
            <a href="{{ route('admin.products.create-manual') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-pencil-square"></i> Add Manually</a>
            <a href="{{ route('admin.products-selected') }}" class="btn btn-accent btn-sm"><i class="bi bi-plus-lg"></i> Source New Product</a>
        </div>
    </div>

    <div class="table-admin p-3">
        <table class="table table-admin align-middle mb-0">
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
                    <tr>
                        <td class="d-flex align-items-center gap-2">
                            <div class="cart-item__image" style="width:40px;height:40px">
                                <img src="{{ $product->images[0] ?? 'https://placehold.co/80x80/F8FAFC/64748B?text=No+Image' }}">
                            </div>
                            {{ $product->title }}
                        </td>
                        <td>{{ $product->variants_count }}</td>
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
                        </td>
                        <td class="text-end">
                            <div class="table-actions justify-content-end">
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
                                    <form action="{{ route('admin.products.destroy', $product) }}" method="POST" onsubmit="return confirm('Permanently delete &quot;{{ $product->title }}&quot;? This cannot be undone.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-icon btn-icon-danger" title="Delete"><i class="bi bi-trash3"></i></button>
                                    </form>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted-slate py-4">No products yet — source one from Printful or CJD, or add one manually.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-3">{{ $products->links() }}</div>

    @if (auth()->user()->hasAnyRole(['admin', 'super-admin']))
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
