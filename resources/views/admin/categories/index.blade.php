@php
    $icons = [
        'bi-box-seam', 'bi-cpu', 'bi-house-door', 'bi-bag', 'bi-flower1', 'bi-bicycle',
        'bi-controller', 'bi-car-front', 'bi-moon-stars', 'bi-droplet', 'bi-cup-hot',
        'bi-lightbulb', 'bi-gift', 'bi-balloon', 'bi-heart', 'bi-paw', 'bi-umbrella',
        'bi-basket', 'bi-palette', 'bi-gem',
    ];
@endphp

<x-admin-layout title="Category Management">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="d-flex justify-content-between align-items-start mb-4 flex-wrap gap-3">
        <p class="small text-muted-slate mb-0" style="max-width:640px">These categories power the Shop Category/Subcategory fields on the Customize &amp; List page and the storefront's category navigation.</p>
        <button class="btn btn-accent btn-sm flex-shrink-0" type="button" data-bs-toggle="modal" data-bs-target="#categoryModal"><i class="bi bi-plus-lg"></i> Add Category</button>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Categories</div>
                <div class="stat-card__value">{{ $categories->count() }}</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-card__label">Subcategories</div>
                <div class="stat-card__value">{{ $categories->sum('subcategories_count') }}</div>
            </div>
        </div>
    </div>

    <div class="mb-3">
        <div class="input-group input-group-sm" style="max-width:320px">
            <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted-slate"></i></span>
            <input type="search" id="categorySearch" class="form-control border-start-0" placeholder="Search categories or subcategories...">
        </div>
    </div>

    <div class="row g-3" id="categoryGrid">
        @foreach ($categories as $category)
            <div class="col-12 col-xl-6 category-card-col" data-search="{{ strtolower($category->name.' '.$category->subcategories->pluck('name')->join(' ')) }}">
                <div class="card-surface p-3 h-100">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div class="category-icon-badge"><i class="bi {{ $category->icon }}"></i></div>
                        <div class="flex-grow-1">
                            <div class="fw-semibold">{{ $category->name }}</div>
                            <div class="small text-muted-slate">{{ $category->subcategories_count }} subcategor{{ $category->subcategories_count === 1 ? 'y' : 'ies' }}</div>
                        </div>
                        <div class="table-actions flex-shrink-0">
                            <button type="button" class="btn-icon btn-icon-accent" data-bs-toggle="modal" data-bs-target="#editCategoryModal{{ $category->id }}" title="Edit category"><i class="bi bi-pencil"></i></button>
                            <form action="{{ route('admin.categories.destroy', $category) }}" method="POST" onsubmit="return confirm('Delete this category and all its subcategories?');">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn-icon btn-icon-danger" title="Delete category"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        @forelse ($category->subcategories as $subcategory)
                            <span class="subcategory-chip" data-search="{{ strtolower($subcategory->name) }}">
                                {{ $subcategory->name }}
                                <button type="button" class="subcategory-chip__btn" data-bs-toggle="modal" data-bs-target="#editSubcategoryModal{{ $subcategory->id }}" title="Edit subcategory"><i class="bi bi-pencil"></i></button>
                                <button type="submit" form="deleteSubcategoryForm{{ $subcategory->id }}" class="subcategory-chip__btn subcategory-chip__btn--danger" title="Delete subcategory"><i class="bi bi-x-lg"></i></button>
                            </span>
                            <form id="deleteSubcategoryForm{{ $subcategory->id }}" action="{{ route('admin.subcategories.destroy', $subcategory) }}" method="POST" class="d-none" onsubmit="return confirm('Delete this subcategory?');">
                                @csrf @method('DELETE')
                            </form>

                            <div class="modal fade" id="editSubcategoryModal{{ $subcategory->id }}" tabindex="-1">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form action="{{ route('admin.subcategories.update', $subcategory) }}" method="POST">
                                            @csrf @method('PUT')
                                            <div class="modal-header">
                                                <h5 class="modal-title">Edit Subcategory</h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <label class="form-label small">Subcategory Name</label>
                                                <input type="text" name="name" class="form-control" value="{{ $subcategory->name }}" required>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                                <button type="submit" class="btn btn-accent">Save Subcategory</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <span class="small text-muted-slate">No subcategories yet.</span>
                        @endforelse
                        <button class="subcategory-chip subcategory-chip--add" type="button" data-bs-toggle="modal" data-bs-target="#subcategoryModal{{ $category->id }}"><i class="bi bi-plus-lg"></i> Add</button>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="editCategoryModal{{ $category->id }}" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form action="{{ route('admin.categories.update', $category) }}" method="POST">
                            @csrf @method('PUT')
                            <div class="modal-header">
                                <h5 class="modal-title">Edit Category</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <label class="form-label small">Category Name</label>
                                <input type="text" name="name" class="form-control mb-3" value="{{ $category->name }}" required>
                                <label class="form-label small d-block mb-2">Icon</label>
                                <div class="icon-picker">
                                    <input type="hidden" name="icon" id="icon-edit-{{ $category->id }}" value="{{ $category->icon }}">
                                    <div class="icon-picker__options">
                                        @foreach ($icons as $icon)
                                            <button type="button" class="icon-option @if ($category->icon === $icon) active @endif" data-icon="{{ $icon }}" title="{{ $icon }}"><i class="bi {{ $icon }}"></i></button>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-accent">Save Category</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="subcategoryModal{{ $category->id }}" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form action="{{ route('admin.subcategories.store') }}" method="POST">
                            @csrf
                            <input type="hidden" name="category_id" value="{{ $category->id }}">
                            <div class="modal-header">
                                <h5 class="modal-title">Add Subcategory to {{ $category->name }}</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <label class="form-label small">Subcategory Name</label>
                                <input type="text" name="name" class="form-control" placeholder="e.g. Smart Home Devices" required>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-accent">Save Subcategory</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="text-center text-muted-slate small py-5 d-none" id="categoryEmptyState">No categories match your search.</div>

    <!-- Add Category Modal -->
    <div class="modal fade" id="categoryModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('admin.categories.store') }}" method="POST">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add Category</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label small">Category Name</label>
                        <input type="text" name="name" class="form-control mb-3" placeholder="e.g. Pet Supplies" required>
                        <label class="form-label small d-block mb-2">Icon</label>
                        <div class="icon-picker">
                            <input type="hidden" name="icon" id="icon-new" value="{{ $icons[0] }}">
                            <div class="icon-picker__options">
                                @foreach ($icons as $index => $icon)
                                    <button type="button" class="icon-option @if ($index === 0) active @endif" data-icon="{{ $icon }}" title="{{ $icon }}"><i class="bi {{ $icon }}"></i></button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-accent">Save Category</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        (function () {
            var input = document.getElementById('categorySearch');
            var cols = document.querySelectorAll('.category-card-col');
            var empty = document.getElementById('categoryEmptyState');
            if (!input) return;

            input.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                var visible = 0;
                cols.forEach(function (col) {
                    var match = !q || col.dataset.search.indexOf(q) !== -1;
                    col.classList.toggle('d-none', !match);
                    if (match) visible++;
                });
                empty.classList.toggle('d-none', visible !== 0);
            });
        })();

        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.icon-option');
            if (!btn) return;
            var picker = btn.closest('.icon-picker');
            var input = picker.querySelector('input[type="hidden"]');
            input.value = btn.dataset.icon;
            picker.querySelectorAll('.icon-option').forEach(function (opt) {
                opt.classList.toggle('active', opt === btn);
            });
        });
    </script>
</x-admin-layout>
