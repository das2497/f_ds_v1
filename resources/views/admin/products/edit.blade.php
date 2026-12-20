@php
    $subcategories = $categories->firstWhere('id', $product->category_id)?->subcategories ?? collect();
    $isStockChecked = isset(\App\Services\Vendor\ProductStockMonitor::VENDORS[$product->source_vendor]);
    $isReadyToReactivate = $product->isReadyToReactivate();
    $sourceLabels = $product->relationLoaded('sources')
        ? $product->sources->values()->mapWithKeys(fn ($source, $index) => [$source->id => $index === 0 ? 'Primary' : 'Backup '.$index])
        : collect();
@endphp
<x-admin-layout title="Edit Product">
    <div class="d-flex align-items-center gap-2 mb-3">
        <a href="{{ route('admin.products') }}" class="text-dark"><i class="bi bi-arrow-left"></i></a>
        <h5 class="mb-0">Edit Product</h5>
    </div>

    @if ($product->source_url)
        <div class="small text-muted-slate mb-3">
            <i class="bi bi-link-45deg"></i> Source: <a href="{{ $product->source_url }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit($product->source_url, 80) }}</a>
        </div>
    @endif

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($isStockChecked && $product->variants->isNotEmpty())
        <div class="alert {{ $isReadyToReactivate ? 'alert-success' : ($product->stock_check_error ? 'alert-danger' : ($product->auto_deactivated_reason || $product->source_missing_since ? 'alert-warning' : 'alert-light border')) }} d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="small">
                @if ($isReadyToReactivate)
                    <div class="fw-semibold">Available again — you can activate this product.</div>
                @elseif (! $product->is_active && $product->auto_deactivated_reason)
                    <div class="fw-semibold">Deactivated automatically {{ $product->auto_deactivated_at?->diffForHumans() }}: {{ \App\Services\Vendor\ProductStockMonitor::REASONS[$product->auto_deactivated_reason] }}</div>
                @elseif ($product->source_missing_since)
                    <div class="fw-semibold">The source no longer lists this product (since {{ $product->source_missing_since->diffForHumans() }}).</div>
                @endif
                @if ($product->stock_check_error)
                    <div>{{ $product->stock_check_error }}</div>
                @endif
                <div>Stock last checked: {{ $product->stock_checked_at?->diffForHumans() ?? 'never' }}</div>
            </div>
            <button type="submit" form="checkStockForm" class="btn btn-sm btn-secondary">{{ $product->stock_checked_at || $product->stock_check_error ? 'Check again' : 'Check stock now' }}</button>
        </div>
    @endif

    @if ($uncertainDesignCount = $product->variants->whereNotNull('design_uncertain_since')->count())
        <div class="alert alert-warning small">
            <div class="fw-semibold">{{ $uncertainDesignCount }} {{ Str::plural('variant', $uncertainDesignCount) }} marked "Check design" below.</div>
            <div>AliExpress has several designs with the same name, and the photos couldn't tell which one is ours. Check the design on AliExpress before paying for an order. To clear this, give the variant the same photo AliExpress shows for that design, then sync again.</div>
        </div>
    @endif

    <form action="{{ route('admin.products.update', $product) }}" method="POST" enctype="multipart/form-data" id="productForm">
        @csrf
        @method('PUT')

        <div class="row g-4">
            <div class="col-lg-8">
                @if ($product->source_vendor === 'aliexpress')
                    <div class="table-admin p-4 mb-3">
                        <h6 class="mb-3"><i class="bi bi-link-45deg me-2 text-muted-slate"></i>Fetch from AliExpress</h6>
                        <p class="small text-muted-slate">Adds this product's AliExpress photos and variants below{{ $product->variants->isEmpty() ? ', fills in an empty description, and sets the retail price from the cheapest variant\'s cost plus your '.$profitMarginPercent.'% margin' : ' and fills in an empty description' }}. Your title, category and existing variants stay as they are, and nothing is saved until you click Save Changes. Requires the Shobley Chrome extension.</p>
                        <div class="input-group">
                            <input type="text" id="aliexpressLink" class="form-control" value="{{ $product->source_url }}" placeholder="https://www.aliexpress.com/item/....html">
                            <button type="button" class="btn btn-outline-secondary text-nowrap" id="aliexpressFetchBtn">Fetch from AliExpress</button>
                        </div>
                        <div class="small mt-2" id="aliexpressFetchStatus"></div>
                    </div>

                    <div class="table-admin p-4 mb-3">
                        <h6 class="mb-3"><i class="bi bi-diagram-3 me-2 text-muted-slate"></i>AliExpress Links</h6>
                        <p class="small text-muted-slate">The primary listing this product is bought from, and backup listings of the same item from other sellers. Each variant is ordered from the first link, top to bottom, that has it in stock — so it falls back to a backup when the primary sells out or is delisted, and returns to the primary once it's back. Changes here save straight away; save other edits first.</p>
                        @if ($product->sources->isNotEmpty())
                            <div class="table-responsive mb-3">
                                <table class="table table-admin align-middle mb-0">
                                    <thead><tr><th>Link</th><th>Listing</th><th>Variants</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach ($product->sources as $source)
                                            <tr>
                                                <td class="text-nowrap"><span class="badge {{ $loop->first ? 'bg-primary' : 'bg-secondary' }}">{{ $sourceLabels[$source->id] }}</span></td>
                                                <td class="small" style="max-width:280px;overflow-wrap:anywhere"><a href="{{ $source->url }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit($source->url, 70) }}</a></td>
                                                <td class="small text-nowrap">
                                                    @if ($source->last_checked_at)
                                                        {{ $source->variant_skus_count }} of {{ $product->variants->count() }} matched<br>
                                                        <span class="text-muted-slate">{{ $source->in_stock_variant_skus_count }} in stock</span>
                                                    @else
                                                        <span class="text-muted-slate">Not synced yet</span>
                                                    @endif
                                                </td>
                                                <td class="small" style="max-width:220px">
                                                    @if ($source->unavailable_since)
                                                        <span class="text-danger">Not available since {{ $source->unavailable_since->diffForHumans() }}</span>
                                                    @elseif ($source->last_error)
                                                        <span class="text-danger" title="{{ $source->last_error }}">Check failed: {{ \Illuminate\Support\Str::limit($source->last_error, 80) }}</span>
                                                    @elseif ($source->last_checked_at)
                                                        <span class="text-success">OK</span> <span class="text-muted-slate">· {{ $source->last_checked_at->diffForHumans() }}</span>
                                                    @else
                                                        <span class="text-muted-slate">—</span>
                                                    @endif
                                                </td>
                                                <td class="text-nowrap text-end">
                                                    @unless ($loop->first)
                                                        <button type="submit" form="moveSourceForm-{{ $source->id }}" class="btn-icon" title="Move up — {{ $loop->index === 1 ? 'make it the primary' : 'try it earlier' }}"><i class="bi bi-arrow-up"></i></button>
                                                    @endunless
                                                    @if ($product->sources->count() > 1)
                                                        <button type="submit" form="deleteSourceForm-{{ $source->id }}" class="btn-icon btn-icon-danger" title="Remove this link"><i class="bi bi-trash3"></i></button>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                        {{-- Belongs to the standalone #addSourceForm below, not #productForm. --}}
                        <div class="input-group">
                            <input type="text" name="source_url" form="addSourceForm" class="form-control @error('source_url') is-invalid @enderror" value="{{ old('source_url') }}" placeholder="https://www.aliexpress.com/item/....html" aria-label="Backup AliExpress link">
                            <button type="submit" form="addSourceForm" class="btn btn-outline-secondary text-nowrap"><i class="bi bi-plus-lg"></i> {{ $product->sources->isEmpty() ? 'Add link' : 'Add backup link' }}</button>
                        </div>
                        @error('source_url')
                            <div class="small text-danger mt-1">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="table-admin p-4 mb-3">
                        <h6 class="mb-3"><i class="bi bi-arrow-repeat me-2 text-muted-slate"></i>Sync from AliExpress API</h6>
                        <p class="small text-muted-slate">Links each saved variant to its SKU on every AliExpress link above so orders can be placed automatically, updates cost and stock from AliExpress, and sets each variant's price to cost + your {{ $profitMarginPercent }}% margin (shipping is charged separately at checkout) — from whichever link it's ordered from. Save any edits first — this reloads the page.</p>
                        @php $unlinkedVariants = $product->variants->filter(fn ($variant) => blank($variant->vendor_sku))->count(); @endphp
                        @if ($product->variants->isNotEmpty())
                            <div class="small mb-2 {{ $unlinkedVariants ? 'text-danger' : 'text-success' }}">
                                {{ $unlinkedVariants ? "{$unlinkedVariants} of {$product->variants->count()} variant(s) not linked yet — orders for them can't be placed automatically." : 'All variants are linked to AliExpress.' }}
                            </div>
                        @endif
                        <button type="submit" form="aliexpressSyncForm" class="btn btn-outline-secondary">Sync from AliExpress API</button>
                    </div>
                @endif

                <div class="table-admin p-4 mb-3">
                    @php $aiSource = \App\Services\AI\ProductListingWriter::sourceName($product); @endphp
                    @include('admin.products._listing-header', ['aiUrl' => $aiSource ? route('admin.products.ai-listing', $product) : null])
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small">Shop Title</label>
                            <input type="text" name="title" class="form-control" value="{{ old('title', $product->title) }}" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small">Shop Description</label>
                            <x-rich-text-editor name="description" :rows="4">{{ old('description', $product->description) }}</x-rich-text-editor>
                        </div>
                        @include('admin.products._highlights-fields')
                        @include('admin.products._story-fields')
                        @include('admin.products._slug-field')
                        @include('admin.products._meta-title-field', ['value' => $product->meta_title, 'fallback' => $product->title])
                        @include('admin.products._meta-description-field', ['value' => $product->meta_description, 'fallback' => \App\Services\Seo\StructuredData::excerpt($product->description, 150)])
                        <div class="col-md-6">
                            <label class="form-label small">Shop Category</label>
                            <select name="category_id" id="shopCategory" class="form-select" required>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" data-subcategories="{{ $category->subcategories->toJson() }}" @selected($product->category_id === $category->id)>{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Subcategory</label>
                            <select name="subcategory_id" id="shopSubcategory" class="form-select">
                                @foreach ($subcategories as $subcategory)
                                    <option value="{{ $subcategory->id }}" @selected($product->subcategory_id === $subcategory->id)>{{ $subcategory->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                <div class="table-admin p-4 mb-3">
                    <h6 class="mb-3">Pricing</h6>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label small">Retail Price</label>
                            <input type="number" step="0.01" min="0" name="price" id="productPrice" class="form-control" value="{{ old('price', $product->price) }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Compare-at Price <span class="text-muted-slate">(optional)</span></label>
                            <input type="number" step="0.01" min="0" name="compare_at_price" class="form-control" value="{{ old('compare_at_price', $product->compare_at_price) }}">
                        </div>
                    </div>
                </div>

                <div class="table-admin p-4 mb-3">
                    <h6 class="mb-3">Variants</h6>
                    <p class="small text-muted-slate">Edit details, replace images, or untick "Active" to stop selling a variant without deleting it. Set "Stock" to "Out of stock" if the vendor runs out — this also blocks any already-placed order for it from being sent to the vendor. Leave "Price" blank to use the shop's retail price above for that variant.</p>
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-2" style="min-height:31px">
                        <span class="small text-muted-slate" id="variantBulkHint">Tick variants to change or delete several at once.</span>
                        <div class="d-none align-items-center flex-wrap gap-2" id="variantBulkActions">
                            <span class="small fw-semibold" aria-live="polite"><span id="variantBulkCount">0</span> selected</span>
                            <button type="button" class="btn btn-sm btn-success js-variant-bulk" data-action="activate"><i class="bi bi-check2-circle"></i> Mark active</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary js-variant-bulk" data-action="deactivate"><i class="bi bi-pause-circle"></i> Mark inactive</button>
                            <button type="button" class="btn btn-sm btn-danger js-variant-bulk" data-action="delete"><i class="bi bi-trash3"></i> Delete selected</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-admin align-middle mb-0">
                            <thead><tr><th><input class="form-check-input" type="checkbox" id="variantBulkSelectAll" autocomplete="off" title="Select all variants" aria-label="Select all variants"></th><th>Active</th><th>Stock</th><th>Image</th><th>Variant</th><th>Color</th><th>Size</th><th>Internal SKU</th><th>Weight (lb)</th><th>Cost</th><th>Price</th>@if ($product->source_vendor === 'printful')<th>Design</th>@endif<th></th></tr></thead>
                            <tbody>
                                @foreach ($product->variants as $variant)
                                    <tr>
                                        {{-- Belongs to the standalone #variantBulkForm below, not #productForm. --}}
                                        <td><input class="form-check-input js-variant-bulk-check" type="checkbox" name="variant_ids[]" value="{{ $variant->id }}" form="variantBulkForm" autocomplete="off" aria-label="Select {{ $variant->option_label }}"></td>
                                        <td><input type="checkbox" name="existing_variants[{{ $variant->id }}][is_active]" value="1" @checked($variant->is_active)></td>
                                        <td>
                                            <select name="existing_variants[{{ $variant->id }}][stock_status]" class="form-select form-select-sm" style="width:110px">
                                                <option value="in_stock" @selected($variant->stock_status === 'in_stock')>In stock</option>
                                                <option value="out_of_stock" @selected($variant->stock_status === 'out_of_stock')>Out of stock</option>
                                            </select>
                                            @if ($isStockChecked)
                                                @if ($variant->stock_quantity !== null)
                                                    <div class="small text-muted-slate mt-1">{{ number_format($variant->stock_quantity) }} available</div>
                                                @endif
                                            @else
                                                <input type="number" min="0" step="1" name="existing_variants[{{ $variant->id }}][stock_quantity]" class="form-control form-control-sm mt-1" value="{{ $variant->stock_quantity }}" placeholder="Quantity" aria-label="Stock quantity" style="width:110px">
                                            @endif
                                        </td>
                                        <td>
                                            <img src="{{ $variant->image ?? 'https://placehold.co/48x48/F8FAFC/64748B?text=No+Image' }}" class="js-variant-thumb" style="width:44px;height:44px;object-fit:cover;border-radius:6px">
                                            <input type="hidden" name="existing_variants[{{ $variant->id }}][vendor_image]" class="js-variant-vendor-image-input">
                                            @if ($pickableImages->isNotEmpty())
                                                <button type="button" class="btn btn-sm btn-outline-secondary mt-1 js-choose-vendor-image" data-bs-toggle="modal" data-bs-target="#chooseVendorImageModal" style="font-size:0.7rem;padding:2px 6px">Choose</button>
                                            @endif
                                            <input type="file" name="existing_variants[{{ $variant->id }}][image]" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm mt-1 js-variant-image-input js-crop-input" style="font-size:0.7rem" data-template-url="{{ $imageTemplateUrl }}">
                                        </td>
                                        <td>
                                            <input type="text" name="existing_variants[{{ $variant->id }}][option_label]" class="form-control form-control-sm" value="{{ $variant->option_label }}" required>
                                            @if ($variant->design_uncertain_since)
                                                <span class="badge rounded-pill mt-1" style="background:#FEF3C7;color:#92400E" title="Since {{ $variant->design_uncertain_since }}"><i class="bi bi-images"></i> Check design</span>
                                            @endif
                                        </td>
                                        <td><input type="text" name="existing_variants[{{ $variant->id }}][color]" class="form-control form-control-sm" value="{{ $variant->color }}" style="width:90px"></td>
                                        <td><input type="text" name="existing_variants[{{ $variant->id }}][size]" class="form-control form-control-sm" value="{{ $variant->size }}" style="width:90px"></td>
                                        <td>
                                            <input type="text" name="existing_variants[{{ $variant->id }}][sku]" class="form-control form-control-sm" value="{{ $variant->sku }}" style="width:160px" required>
                                            @if ($sourceLabels->count() > 1 && isset($sourceLabels[$variant->product_source_id]) && $sourceLabels[$variant->product_source_id] !== 'Primary')
                                                <span class="badge bg-warning text-dark mt-1" title="Ordered from a backup AliExpress link while the primary can't supply it">From {{ $sourceLabels[$variant->product_source_id] }}</span>
                                            @endif
                                        </td>
                                        <td><input type="number" step="0.01" min="0" name="existing_variants[{{ $variant->id }}][weight_lb]" class="form-control form-control-sm" value="{{ $variant->weight_lb }}" style="width:80px"></td>
                                        <td>
                                            @if ($product->source_vendor === 'manual')
                                                <div class="input-group input-group-sm" style="width:110px">
                                                    <span class="input-group-text">$</span>
                                                    <input type="number" step="0.01" min="0" name="existing_variants[{{ $variant->id }}][cost_price]" class="form-control form-control-sm" value="{{ $variant->cost_price }}" required>
                                                </div>
                                            @else
                                                <span class="small text-muted-slate">${{ number_format($variant->cost_price, 2) }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="input-group input-group-sm" style="width:120px">
                                                <span class="input-group-text">$</span>
                                                <input type="number" step="0.01" min="0" name="existing_variants[{{ $variant->id }}][price]" class="form-control form-control-sm" value="{{ $variant->price }}" placeholder="{{ number_format($product->price, 2) }}">
                                            </div>
                                        </td>
                                        @if ($product->source_vendor === 'printful')
                                            <td>
                                                @if (\App\Models\ProductVariant::designHasPrintFile($variant->design_data))
                                                    <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#designModal-variant-{{ $variant->id }}" title="Design saved — click to edit"><i class="bi bi-check2-circle"></i> Design</button>
                                                @else
                                                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#designModal-variant-{{ $variant->id }}" title="No design yet — Printful can't print this variant"><i class="bi bi-brush"></i> Add design</button>
                                                @endif
                                            </td>
                                        @endif
                                        <td>
                                            {{-- Submits the standalone #deleteVariantForm-{id} below via the
                                                 form attribute — a real <form> can't nest inside #productForm,
                                                 which wraps this whole table. --}}
                                            <button type="submit" form="deleteVariantForm-{{ $variant->id }}" class="btn-icon btn-icon-danger" title="Delete this variant">
                                                <i class="bi bi-trash3"></i>
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($pickableImages->isNotEmpty())
                    <div class="modal fade" id="chooseVendorImageModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Choose Image</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="small text-muted-slate">Includes vendor photos and any custom images already uploaded to this product.</p>
                                    <div class="row g-2">
                                        @foreach ($pickableImages as $image)
                                            <div class="col-4">
                                                <button type="button" class="js-vendor-image-option p-0 border-0 w-100" data-image="{{ $image }}" style="background:#F8FAFC">
                                                    <img src="{{ $image }}" style="width:100%;height:140px;object-fit:contain;border-radius:6px;border:1px solid var(--color-border)">
                                                </button>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="modal fade" id="imageZoomModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Product Image</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body text-center">
                                <img src="" class="js-image-zoom-preview" style="max-width:100%;max-height:75vh;object-fit:contain">
                            </div>
                            <div class="modal-footer">
                                <a href="#" class="btn btn-accent js-image-zoom-download"><i class="bi bi-download"></i> Download</a>
                            </div>
                        </div>
                    </div>
                </div>

                @if ($product->source_vendor === 'printful')
                    @foreach ($product->variants as $variant)
                        @include('admin.products._design-canvas', [
                            'modalId' => 'designModal-variant-'.$variant->id,
                            'variantLabel' => $variant->option_label,
                            'saveUrl' => route('admin.product-variants.design.update', $variant),
                            'placements' => $designPlacements,
                            'existingDesign' => $variant->design_data ?? [],
                            'mockupUrl' => route('admin.product-variants.mockup', $variant),
                            'mockupImageUrl' => route('admin.product-variants.mockup-image', $variant),
                            'referenceImage' => $variant->image ?? ($product->images[0] ?? null),
                            'extraFields' => [],
                        ])
                    @endforeach
                @endif

                @if ($availableVendorVariants->isNotEmpty())
                    @php
                        $existingVariantCount = $product->variants->count();
                    @endphp
                    <div class="table-admin p-4">
                        <h6 class="mb-3">Add More Variants</h6>
                        <p class="small text-muted-slate">More variants are available from {{ $product->source_vendor === 'cj' ? 'CJ Dropshipping' : 'Printful' }} for this product. Tick the ones you want to start selling.</p>
                        <div class="table-responsive">
                            <table class="table table-admin align-middle mb-0">
                                <thead><tr><th><label class="d-flex align-items-center gap-1 mb-0" style="cursor:pointer"><input type="checkbox" id="selectAllNewVariants" title="Select all"> Add</label></th><th>Image</th><th>Variant</th><th>Color</th><th>Size</th><th>Vendor SKU</th><th>Internal SKU</th><th>Weight (lb)</th><th>Price</th></tr></thead>
                                <tbody>
                                    @foreach ($availableVendorVariants as $i => $variant)
                                        <tr>
                                            <td><input type="checkbox" name="new_variants[{{ $i }}][add]" value="1" class="js-new-variant-add"></td>
                                            <td>
                                                <img src="{{ $variant['image'] ?? 'https://placehold.co/48x48/F8FAFC/64748B?text=No+Image' }}" class="js-variant-thumb" style="width:44px;height:44px;object-fit:cover;border-radius:6px">
                                                <input type="file" name="new_variants[{{ $i }}][image]" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm mt-1 js-variant-image-input js-crop-input" style="font-size:0.7rem" data-template-url="{{ $imageTemplateUrl }}">
                                                <input type="hidden" name="new_variants[{{ $i }}][vendor_image]" value="{{ $variant['image'] ?? '' }}">
                                            </td>
                                            <td><input type="text" name="new_variants[{{ $i }}][option_label]" class="form-control form-control-sm" value="{{ $variant['option_label'] ?? '' }}"></td>
                                            <td><input type="text" name="new_variants[{{ $i }}][color]" class="form-control form-control-sm" value="{{ $variant['color'] ?? '' }}" style="width:90px"></td>
                                            <td><input type="text" name="new_variants[{{ $i }}][size]" class="form-control form-control-sm" value="{{ $variant['size'] ?? '' }}" style="width:90px"></td>
                                            <td class="small text-muted-slate">
                                                {{ $variant['vendor_sku'] ?? '' }}
                                                <input type="hidden" name="new_variants[{{ $i }}][vendor_sku]" value="{{ $variant['vendor_sku'] ?? '' }}">
                                                <input type="hidden" name="new_variants[{{ $i }}][cost_price]" value="{{ $variant['cost_price'] ?? 0 }}">
                                            </td>
                                            <td><input type="text" name="new_variants[{{ $i }}][sku]" class="form-control form-control-sm" value="SHB-{{ $product->id }}-{{ $existingVariantCount + $loop->index + 1 }}" style="width:160px"></td>
                                            <td><input type="number" step="0.01" min="0" name="new_variants[{{ $i }}][weight_lb]" class="form-control form-control-sm" value="{{ $variant['weight_lb'] ?? '' }}" style="width:80px"></td>
                                            <td>
                                                <div class="input-group input-group-sm" style="width:120px">
                                                    <span class="input-group-text">$</span>
                                                    <input type="number" step="0.01" min="0" name="new_variants[{{ $i }}][price]" class="form-control form-control-sm" value="{{ isset($variant['cost_price']) ? number_format($variant['cost_price'] * (1 + $profitMarginPercent / 100), 2) : '' }}" placeholder="{{ number_format($product->price, 2) }}">
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                @php
                    $customVariantStart = max(1000, ($availableVendorVariants->keys()->max() ?? -1) + 1);
                @endphp
                <div class="table-admin p-4 mb-3">
                    <h6 class="mb-3">Add Custom Variant</h6>
                    <p class="small text-muted-slate">Add a brand-new variant yourself — for products with no more vendor options left, or for manually stocked products.</p>
                    <div class="table-responsive">
                        <table class="table table-admin align-middle mb-0">
                            <thead><tr><th>Image</th><th>Variant</th><th>Color</th><th>Size</th><th>Internal SKU</th><th>Cost</th><th>Price</th><th>Weight (lb)</th><th></th></tr></thead>
                            <tbody id="customVariantRows"></tbody>
                        </table>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="addCustomVariantRow"><i class="bi bi-plus-lg"></i> Add Variant</button>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="table-admin p-4 mb-3">
                    <h6 class="mb-3">Product Images</h6>
                    <p class="small text-muted-slate">Upload as many as you need. Drag to reorder — the first image is the main photo shown on the shop. Click the &times; on an image to remove it.</p>
                    <div class="row g-2 mb-3" id="vendorImagesRow">
                        @forelse ($product->images ?? [] as $image)
                            <div class="col-6 js-image-tile" draggable="true">
                                <div class="cart-item__image position-relative" style="width:100%;height:90px;cursor:grab">
                                    <img src="{{ $image }}" draggable="false" class="js-zoom-image" style="cursor:zoom-in">
                                    <input type="checkbox" name="keep_images[]" value="{{ $image }}" checked class="d-none js-image-input">
                                    <button type="button" class="btn btn-sm btn-danger position-absolute top-0 end-0 m-1 js-remove-image" style="padding:0;width:22px;height:22px;line-height:1" aria-label="Remove this image">&times;</button>
                                    <span class="image-picker-item__primary-tag js-main-badge" style="{{ $loop->first ? '' : 'display:none' }}">Main photo</span>
                                </div>
                            </div>
                        @empty
                            <div class="col-12 small text-muted-slate">No images yet.</div>
                        @endforelse
                    </div>
                    <label class="form-label small">Upload More Images</label>
                    <input type="file" name="custom_images[]" accept="image/jpeg,image/png,image/webp" multiple class="form-control form-control-sm js-image-input js-crop-input" id="customImages" data-template-url="{{ $imageTemplateUrl }}">
                    <div class="form-text">JPG/PNG/WEBP, 5MB max per image.</div>
                    <div class="small mt-2" id="imageCounter"></div>
                </div>

                <div class="table-admin p-4 mb-3">
                    <h6 class="mb-3">Product Video <span class="text-muted-slate small">(optional)</span></h6>
                    @if ($product->video_path)
                        <video src="{{ asset('storage/'.$product->video_path) }}" controls style="width:100%;border-radius:8px" class="mb-2"></video>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="remove_video" value="1" id="removeVideo">
                            <label class="form-check-label small" for="removeVideo">Remove current video</label>
                        </div>
                        <label class="form-label small">Replace with</label>
                    @endif
                    <input type="file" name="video" accept="video/mp4" class="form-control form-control-sm">
                    <div class="form-text">MP4 only, 20MB max.</div>
                </div>

                @if ($product->aiScore)
                    <div class="table-admin p-4 mb-3">
                        <h6 class="mb-3"><i class="bi bi-stars text-accent"></i> AI Sourcing Score</h6>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="fw-bold fs-4">{{ $product->aiScore->score }}/10</span>
                            <span class="small text-muted-slate">{{ $product->aiScore->verdict }}</span>
                        </div>
                        @if ($product->aiScore->reasons)
                            <div class="small text-muted-slate fw-semibold mb-1">Why it was sourced</div>
                            <ul class="small mb-2">
                                @foreach ($product->aiScore->reasons as $reason)
                                    <li>{{ $reason }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($product->aiScore->risks)
                            <div class="small text-danger fw-semibold mb-1"><i class="bi bi-exclamation-triangle"></i> Risks flagged at the time</div>
                            <ul class="small text-danger mb-2">
                                @foreach ($product->aiScore->risks as $risk)
                                    <li>{{ $risk }}</li>
                                @endforeach
                            </ul>
                        @endif
                        <div class="small text-muted-slate">Scored {{ $product->aiScore->scored_at->diffForHumans() }} — from the {{ $product->source_vendor === 'cj' ? 'CJ Dropshipping' : 'Printful' }} research page, before this product was customized for your shop.</div>
                    </div>
                @endif

                <div class="table-admin p-4">
                    <h6 class="mb-3">Publish</h6>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" id="activeToggle" @checked($product->is_active)>
                        <label class="form-check-label small" for="activeToggle">Active (visible to customers)</label>
                    </div>
                    @if ($product->source_vendor === 'printful')
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="is_customizable" value="1" id="customizableToggle" @checked($product->is_customizable)>
                            <label class="form-check-label small" for="customizableToggle">Let customers design their own (Custom Prints tab)</label>
                        </div>
                    @endif
                    <button type="submit" class="btn btn-accent w-100">Save Changes</button>
                </div>
            </div>
        </div>
    </form>

    {{-- One standalone delete form per existing variant, submitted by its
         row's trash button above via the HTML5 form="" attribute — they
         can't live inside #productForm since forms don't nest. --}}
    @foreach ($product->variants as $variant)
        <form id="deleteVariantForm-{{ $variant->id }}" action="{{ route('admin.product-variants.destroy', $variant) }}" method="POST"
              class="d-none" onsubmit="return confirm('Permanently delete the &quot;{{ $variant->option_label }}&quot; variant? This cannot be undone.');">
            @csrf
            @method('DELETE')
        </form>
    @endforeach

    @if ($product->source_vendor === 'aliexpress')
        <form id="addSourceForm" action="{{ route('admin.products.sources.store', $product) }}" method="POST" class="d-none">
            @csrf
        </form>
        @foreach ($product->sources as $source)
            <form id="moveSourceForm-{{ $source->id }}" action="{{ route('admin.product-sources.move-up', $source) }}" method="POST" class="d-none">
                @csrf
            </form>
            <form id="deleteSourceForm-{{ $source->id }}" action="{{ route('admin.product-sources.destroy', $source) }}" method="POST" class="d-none"
                  onsubmit="return confirm('Remove the {{ $sourceLabels[$source->id] }} AliExpress link? Variants ordered from it move to their next link.');">
                @csrf
                @method('DELETE')
            </form>
        @endforeach
    @endif

    {{-- Bulk actions on the ticked variants. Like the delete forms above it
         sits outside #productForm, so it saves straight away and any unsaved
         edits in the form are lost — the script warns before that happens. --}}
    <form id="variantBulkForm" action="{{ route('admin.products.variants.bulk', $product) }}" method="POST" class="d-none">
        @csrf
        <input type="hidden" name="action" id="variantBulkAction">
    </form>
    <script>
        (function () {
            var form = document.getElementById('variantBulkForm');
            var productForm = document.getElementById('productForm');
            var all = document.getElementById('variantBulkSelectAll');
            var actions = document.getElementById('variantBulkActions');
            var hint = document.getElementById('variantBulkHint');
            var checks = Array.from(document.querySelectorAll('.js-variant-bulk-check'));
            var hasUnsavedEdits = false;

            // The bulk checkboxes sit inside #productForm's markup, so their
            // events bubble through it — only the form's own fields count.
            ['input', 'change'].forEach(function (type) {
                productForm.addEventListener(type, function (e) {
                    if (e.target.form === productForm) {
                        hasUnsavedEdits = true;
                    }
                });
            });

            function checked() {
                return checks.filter(function (c) { return c.checked; });
            }

            function refresh() {
                var count = checked().length;
                all.checked = count > 0 && count === checks.length;
                all.indeterminate = count > 0 && count < checks.length;
                actions.classList.toggle('d-none', count === 0);
                actions.classList.toggle('d-flex', count > 0);
                hint.classList.toggle('d-none', count > 0);
                document.getElementById('variantBulkCount').textContent = count;
            }

            all.addEventListener('change', function () {
                checks.forEach(function (c) { c.checked = all.checked; });
                refresh();
            });
            checks.forEach(function (c) { c.addEventListener('change', refresh); });

            document.querySelectorAll('.js-variant-bulk').forEach(function (button) {
                button.addEventListener('click', function () {
                    var action = button.dataset.action;
                    var count = checked().length;
                    var noun = count === 1 ? 'variant' : 'variants';
                    var question = action === 'delete'
                        ? 'Permanently delete ' + count + ' ' + noun + '? This cannot be undone.'
                        : 'Mark ' + count + ' ' + noun + ' ' + (action === 'activate' ? 'active' : 'inactive') + '?';
                    if (hasUnsavedEdits) {
                        question += '\n\nYour other unsaved changes on this page will be lost — click Cancel and Save Changes first to keep them.';
                    }
                    // Only deleting or discarding edits needs a confirmation.
                    if ((action === 'delete' || hasUnsavedEdits) && !confirm(question)) {
                        return;
                    }
                    document.getElementById('variantBulkAction').value = action;
                    form.submit();
                });
            });

            refresh();
        })();
    </script>

    @include('admin.products._image-crop-modal')
    @vite(['resources/js/admin-image-crop.js'])

    <script>
        (function () {
            var selectAll = document.getElementById('selectAllNewVariants');
            if (!selectAll) {
                return;
            }
            var boxes = Array.prototype.slice.call(document.querySelectorAll('.js-new-variant-add'));

            function syncSelectAll() {
                var checkedCount = boxes.filter(function (box) { return box.checked; }).length;
                selectAll.checked = checkedCount > 0 && checkedCount === boxes.length;
                selectAll.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
            }

            selectAll.addEventListener('change', function () {
                boxes.forEach(function (box) { box.checked = selectAll.checked; });
                syncSelectAll();
            });
            boxes.forEach(function (box) { box.addEventListener('change', syncSelectAll); });
            syncSelectAll();
        })();
    </script>

    <script>
        (function () {
            var categorySelect = document.getElementById('shopCategory');
            var subcategorySelect = document.getElementById('shopSubcategory');

            categorySelect.addEventListener('change', function () {
                var selected = categorySelect.options[categorySelect.selectedIndex];
                var subs = selected && selected.dataset.subcategories ? JSON.parse(selected.dataset.subcategories) : [];
                subcategorySelect.innerHTML = subs.length
                    ? subs.map(function (s) { return '<option value="' + s.id + '">' + s.name + '</option>'; }).join('')
                    : '<option value="">No subcategories</option>';
            });
        })();

        (function () {
            var row = document.getElementById('vendorImagesRow');
            var counter = document.getElementById('imageCounter');
            var inputs = document.querySelectorAll('.js-image-input');

            function countSelected() {
                var checked = document.querySelectorAll('#vendorImagesRow input[type="checkbox"]:checked').length;
                var uploaded = document.getElementById('customImages').files.length;
                return checked + uploaded;
            }

            // The first kept tile submits first, so it's what
            // product-card.blade.php and the storefront gallery treat as
            // the main image — the badge tracks whichever tile that is.
            function updateMainBadge() {
                var firstChecked = null;
                row.querySelectorAll('.js-image-tile').forEach(function (tile) {
                    var badge = tile.querySelector('.js-main-badge');
                    var checked = tile.querySelector('.js-image-input').checked;
                    if (checked && ! firstChecked) firstChecked = tile;
                    if (badge) badge.style.display = 'none';
                });
                if (firstChecked) {
                    var badge = firstChecked.querySelector('.js-main-badge');
                    if (badge) badge.style.display = '';
                }
            }

            function refresh() {
                var total = countSelected();
                counter.textContent = total + ' image' + (total === 1 ? '' : 's') + ' selected';
                updateMainBadge();
            }

            inputs.forEach(function (input) {
                input.addEventListener('change', refresh);
            });

            // Delegated so tiles added later by "Fetch from AliExpress" work too.
            row.addEventListener('click', function (e) {
                var btn = e.target.closest('.js-remove-image');
                if (!btn) return;
                var tile = btn.closest('.js-image-tile');
                var checkbox = tile.querySelector('.js-image-input');
                if (checkbox) checkbox.checked = false;
                tile.remove();
                refresh();
            });

            // Fetched photos arrive already re-hosted by
            // AliExpressPrefillController, so they become ordinary kept tiles.
            window.addEventListener('shobley-aliexpress-prefill', function (e) {
                var images = (e.detail && e.detail.images) || [];
                if (!images.length) return;

                var emptyNote = row.querySelector(':scope > .col-12');
                if (emptyNote) emptyNote.remove();

                images.forEach(function (url) {
                    var tile = document.createElement('div');
                    tile.className = 'col-6 js-image-tile';
                    tile.draggable = true;
                    tile.innerHTML =
                        '<div class="cart-item__image position-relative" style="width:100%;height:90px;cursor:grab">' +
                            '<img draggable="false" class="js-zoom-image" style="cursor:zoom-in">' +
                            '<input type="checkbox" name="keep_images[]" checked class="d-none js-image-input">' +
                            '<button type="button" class="btn btn-sm btn-danger position-absolute top-0 end-0 m-1 js-remove-image" style="padding:0;width:22px;height:22px;line-height:1" aria-label="Remove this image">&times;</button>' +
                            '<span class="image-picker-item__primary-tag js-main-badge" style="display:none">Main photo</span>' +
                        '</div>';
                    tile.querySelector('img').src = url;
                    tile.querySelector('input').value = url;
                    row.appendChild(tile);
                });

                refresh();
            });

            var zoomModalEl = document.getElementById('imageZoomModal');
            var zoomPreview = zoomModalEl ? zoomModalEl.querySelector('.js-image-zoom-preview') : null;
            var zoomDownload = zoomModalEl ? zoomModalEl.querySelector('.js-image-zoom-download') : null;
            var downloadUrlBase = @json(route('admin.products.images.download', $product));
            row.addEventListener('click', function (e) {
                var img = e.target.closest('.js-zoom-image');
                if (!img || !zoomModalEl || !window.bootstrap) return;
                zoomPreview.src = img.src;
                if (zoomDownload) zoomDownload.href = downloadUrlBase + '?url=' + encodeURIComponent(img.src);
                window.bootstrap.Modal.getOrCreateInstance(zoomModalEl).show();
            });

            var dragged = null;
            row.addEventListener('dragstart', function (e) {
                dragged = e.target.closest('.js-image-tile');
                if (!dragged) return;
                e.dataTransfer.effectAllowed = 'move';
                dragged.classList.add('is-dragging');
            });
            row.addEventListener('dragover', function (e) {
                if (!dragged) return;
                e.preventDefault();
                var target = e.target.closest('.js-image-tile');
                if (!target || target === dragged) return;
                var rect = target.getBoundingClientRect();
                var insertAfter = (e.clientX - rect.left) / rect.width > 0.5;
                row.insertBefore(dragged, insertAfter ? target.nextSibling : target);
            });
            row.addEventListener('dragend', function () {
                if (dragged) dragged.classList.remove('is-dragging');
                dragged = null;
                updateMainBadge();
            });

            refresh();
        })();

        (function () {
            document.querySelectorAll('.js-variant-image-input').forEach(function (input) {
                input.addEventListener('change', function () {
                    var thumb = input.closest('td').querySelector('.js-variant-thumb');
                    if (input.files && input.files[0] && thumb) {
                        thumb.src = URL.createObjectURL(input.files[0]);
                    }
                });
            });
        })();

        (function () {
            // Each row's "Choose" button remembers which row opened the
            // shared modal; a picked thumbnail writes straight back into
            // that row's own hidden field and preview image.
            var activeCell = null;

            document.querySelectorAll('.js-choose-vendor-image').forEach(function (button) {
                button.addEventListener('click', function () {
                    activeCell = button.closest('td');
                });
            });

            document.querySelectorAll('.js-vendor-image-option').forEach(function (option) {
                option.addEventListener('click', function () {
                    if (!activeCell) return;

                    var url = option.dataset.image;
                    var thumb = activeCell.querySelector('.js-variant-thumb');
                    var hiddenInput = activeCell.querySelector('.js-variant-vendor-image-input');
                    var fileInput = activeCell.querySelector('.js-variant-image-input');

                    if (thumb) thumb.src = url;
                    if (hiddenInput) hiddenInput.value = url;
                    // A freshly uploaded file still wins on submit (see
                    // resolveVariantImage()) — clear it so picking a vendor
                    // image after choosing a file actually takes effect.
                    if (fileInput) fileInput.value = '';

                    var modalEl = document.getElementById('chooseVendorImageModal');
                    var modal = window.bootstrap && modalEl ? window.bootstrap.Modal.getInstance(modalEl) : null;
                    if (modal) modal.hide();
                });
            });
        })();

        (function () {
            var tbody = document.getElementById('customVariantRows');
            var addButton = document.getElementById('addCustomVariantRow');
            var rowCount = {{ $customVariantStart }};
            var profitMarginPercent = {{ $profitMarginPercent }};
            var imageTemplateUrl = @json($imageTemplateUrl) || '';
            var productId = {{ $product->id }};
            var variantSkuCounter = {{ $product->variants->count() }};

            function aliexpressItemId() {
                var link = document.getElementById('aliexpressLink');
                var match = link ? link.value.match(/\/item\/(\d+)/) : null;
                return match ? match[1] : null;
            }

            // `prefill`, when given, is a variant scraped by "Fetch from
            // AliExpress" ({option_label, color, size, cost_price,
            // weight_lb, image}).
            function addRow(prefill) {
                var i = rowCount++;
                var tr = document.createElement('tr');
                tr.innerHTML =
                    '<td>' +
                        '<img src="https://placehold.co/48x48/F8FAFC/64748B?text=No+Image" class="js-variant-thumb" style="width:44px;height:44px;object-fit:cover;border-radius:6px;border:1px solid var(--color-border)">' +
                        '<input type="hidden" name="new_variants[' + i + '][add]" value="1">' +
                        '<input type="hidden" name="new_variants[' + i + '][vendor_image]" class="js-variant-vendor-image">' +
                        '<input type="file" name="new_variants[' + i + '][image]" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm mt-1 js-variant-image-input js-crop-input" style="font-size:0.7rem" data-template-url="' + imageTemplateUrl + '">' +
                    '</td>' +
                    '<td><input type="text" name="new_variants[' + i + '][option_label]" class="form-control form-control-sm js-variant-option-label" placeholder="e.g. Medium / Blue" required></td>' +
                    '<td><input type="text" name="new_variants[' + i + '][color]" class="form-control form-control-sm js-variant-color" style="width:90px"></td>' +
                    '<td><input type="text" name="new_variants[' + i + '][size]" class="form-control form-control-sm js-variant-size" style="width:90px"></td>' +
                    '<td><input type="text" name="new_variants[' + i + '][sku]" class="form-control form-control-sm js-variant-sku" style="width:160px" required></td>' +
                    '<td><input type="number" step="0.01" min="0" name="new_variants[' + i + '][cost_price]" class="form-control form-control-sm js-variant-cost-price" style="width:90px" required></td>' +
                    '<td><div class="input-group input-group-sm" style="width:110px"><span class="input-group-text">$</span><input type="number" step="0.01" min="0" name="new_variants[' + i + '][price]" class="form-control form-control-sm js-variant-price"></div></td>' +
                    '<td><input type="number" step="0.01" min="0" name="new_variants[' + i + '][weight_lb]" class="form-control form-control-sm js-variant-weight" style="width:80px"></td>' +
                    '<td><button type="button" class="btn-icon btn-icon-danger js-remove-custom-variant" title="Remove"><i class="bi bi-trash3"></i></button></td>';

                tbody.appendChild(tr);

                tr.querySelector('.js-variant-image-input').addEventListener('change', function (e) {
                    var thumb = tr.querySelector('.js-variant-thumb');
                    if (e.target.files && e.target.files[0] && thumb) {
                        thumb.src = URL.createObjectURL(e.target.files[0]);
                    }
                });

                tr.querySelector('.js-remove-custom-variant').addEventListener('click', function () {
                    tr.remove();
                });

                // Suggests an internal SKU right away so the admin isn't
                // forced to invent one — still a plain text input, so they
                // can overwrite it with their own numbering.
                tr.querySelector('.js-variant-sku').value = 'SHB-' + productId + '-' + (++variantSkuCounter);

                // Suggests this row's price from its own cost using the
                // shop's configured profit margin, while the admin hasn't
                // typed their own price for this row.
                var costInput = tr.querySelector('.js-variant-cost-price');
                var priceInput = tr.querySelector('.js-variant-price');

                function suggestPrice() {
                    var cost = parseFloat(costInput.value);
                    if (isNaN(cost) || cost < 0) {
                        return;
                    }
                    if (priceInput.value !== '' && priceInput.value !== priceInput.dataset.autoPrice) {
                        return;
                    }
                    var suggested = (cost * (1 + profitMarginPercent / 100)).toFixed(2);
                    priceInput.value = suggested;
                    priceInput.dataset.autoPrice = suggested;
                }

                costInput.addEventListener('input', suggestPrice);
                priceInput.addEventListener('input', function () {
                    if (priceInput.value !== priceInput.dataset.autoPrice) {
                        delete priceInput.dataset.autoPrice;
                    }
                });

                if (prefill) {
                    tr.querySelector('.js-variant-option-label').value = prefill.option_label || '';
                    tr.querySelector('.js-variant-color').value = prefill.color || '';
                    tr.querySelector('.js-variant-size').value = prefill.size || '';
                    tr.querySelector('.js-variant-weight').value = prefill.weight_lb || '';
                    costInput.value = prefill.cost_price != null ? prefill.cost_price : '';
                    if (prefill.image) {
                        tr.querySelector('.js-variant-vendor-image').value = prefill.image;
                        tr.querySelector('.js-variant-thumb').src = prefill.image;
                    }
                    var itemId = aliexpressItemId();
                    if (itemId) {
                        tr.querySelector('.js-variant-sku').value = 'ALI-' + itemId + '-' + (++variantSkuCounter);
                    }
                    suggestPrice();
                }
            }

            addButton.addEventListener('click', function () { addRow(); });

            window.addEventListener('shobley-aliexpress-prefill', function (e) {
                ((e.detail && e.detail.variants) || []).forEach(function (variant) { addRow(variant); });
            });
        })();

        (function () {
            var descSurface = document.querySelector('#productForm [data-rte-surface]');
            var descSource = document.getElementById('descriptionField');
            var priceField = document.getElementById('productPrice');
            var hasVariants = @json($product->variants->isNotEmpty());
            var profitMarginPercent = {{ $profitMarginPercent }};

            window.addEventListener('shobley-aliexpress-prefill', function (e) {
                var data = e.detail || {};

                if (data.description && descSurface && descSource && ! descSource.value.trim()) {
                    descSurface.textContent = data.description;
                    descSource.value = data.description;
                }

                // Only on a variant-less draft (e.g. imported from the
                // catalog sheet), whose price is just the sheet's
                // placeholder — never overwrites a price someone already set
                // on a product that's been through this before.
                var costs = (data.variants || [])
                    .map(function (variant) { return parseFloat(variant.cost_price); })
                    .filter(function (cost) { return ! isNaN(cost) && cost >= 0; });
                if (! hasVariants && priceField && costs.length) {
                    priceField.value = (Math.min.apply(null, costs) * (1 + profitMarginPercent / 100)).toFixed(2);
                }
            });
        })();
    </script>
    @if ($isStockChecked)
        <form id="checkStockForm" action="{{ route('admin.products.check-stock', $product) }}" method="POST">
            @csrf
        </form>
    @endif
    @if ($product->source_vendor === 'aliexpress')
        <form id="aliexpressSyncForm" action="{{ route('admin.products.aliexpress-sync', $product) }}" method="POST">
            @csrf
        </form>
    @endif
</x-admin-layout>
