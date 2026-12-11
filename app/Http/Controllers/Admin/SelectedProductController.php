<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\VendorProductCandidate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SelectedProductController extends Controller
{
    /**
     * Where a selection really stands. Judged on its store product rather
     * than its own status: 'listed' is also set on imported drafts that
     * were never activated, and stays set after the product is deleted.
     */
    public const STAGES = [
        'pending' => 'Needs setup',
        'draft' => 'Draft',
        'live' => 'Live',
        'deleted' => 'Listing deleted',
    ];

    public const SOURCES = ['printful' => 'Printful', 'cj' => 'CJDropshipping', 'aliexpress' => 'AliExpress'];

    /** label, minimum (inclusive), maximum (exclusive) */
    public const COSTS = [
        'missing' => ['No cost ($0)', null, 0.01],
        'under10' => ['Under $10', 0.01, 10],
        '10to25' => ['$10 – $25', 10, 25],
        '25to50' => ['$25 – $50', 25, 50],
        '50to100' => ['$50 – $100', 50, 100],
        'over100' => ['$100 and over', 100, null],
    ];

    public const ADDED = ['1' => 'Last 24 hours', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'];

    /** label, column, direction */
    public const SORTS = [
        'newest' => ['Newest first', 'selected_at', 'desc'],
        'oldest' => ['Oldest first', 'selected_at', 'asc'],
        'title_asc' => ['Name A–Z', 'title', 'asc'],
        'title_desc' => ['Name Z–A', 'title', 'desc'],
        'cost_asc' => ['Cost: low to high', 'base_cost', 'asc'],
        'cost_desc' => ['Cost: high to low', 'base_cost', 'desc'],
    ];

    public const PER_PAGE = [25, 50, 100];

    public function index(Request $request): View|RedirectResponse
    {
        // Unknown values are ignored, so an old bookmark never errors.
        $pick = fn (string $key, array $options, ?string $default = null) => array_key_exists($value = $request->string($key)->toString(), $options) ? $value : $default;

        $filters = [
            'q' => trim($request->string('q')->toString()),
            'stage' => $pick('stage', self::STAGES),
            'source' => $pick('source', self::SOURCES),
            'cost' => $pick('cost', self::COSTS),
            'added' => $pick('added', self::ADDED),
        ];
        $sort = $pick('sort', self::SORTS, 'newest');
        $perPage = in_array($request->integer('per_page'), self::PER_PAGE, true) ? $request->integer('per_page') : self::PER_PAGE[0];

        // Everything except the stage, so each stage tab can show how many
        // of the current search results it holds.
        $matching = $this->selections();
        $this->applyFilters($matching, $filters);

        $stageCounts = [];
        foreach (array_keys(self::STAGES) as $stage) {
            $stageCounts[$stage] = $this->inStage($matching->clone(), $stage)->count();
        }

        $results = $matching->clone();
        if ($filters['stage']) {
            $this->inStage($results, $filters['stage']);
        }

        [, $column, $direction] = self::SORTS[$sort];
        $candidates = $results
            // raw_payload and design_data are large and never shown here.
            ->select(['id', 'vendor', 'vendor_external_id', 'title', 'base_cost', 'preview_image_url', 'category_hint', 'variant_count', 'status', 'selected_at'])
            ->with('products:id,vendor_product_candidate_id,slug,price,is_active,is_customizable')
            ->orderBy($column, $direction)
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        // Removing the last item on the last page would leave it empty.
        if ($candidates->isEmpty() && $candidates->currentPage() > 1) {
            return redirect($candidates->url($candidates->lastPage()));
        }

        return view('admin.products-selected', [
            'candidates' => $candidates,
            'filters' => $filters,
            'sort' => $sort,
            'perPage' => $perPage,
            'stageCounts' => $stageCounts,
            'total' => $this->selections()->count(),
        ]);
    }

    public function destroy(VendorProductCandidate $candidate): RedirectResponse
    {
        $candidate->delete();

        return back()->with('status', 'Removed from selection.');
    }

    /**
     * Removes the ticked selections. Ones with a store product are kept
     * unless explicitly included, because removing them cuts that product's
     * link to its supplier.
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:'.max(self::PER_PAGE)],
            'ids.*' => ['integer'],
            'include_listed' => ['nullable', 'boolean'],
        ], ['ids.required' => 'Select at least one product to remove.']);

        $selected = $this->selections()->whereIn('id', $validated['ids']);
        $selectedCount = $selected->count();

        $removed = $selected
            ->when(! $request->boolean('include_listed'), fn (Builder $query) => $query->whereDoesntHave('products'))
            ->delete();
        $kept = $selectedCount - $removed;

        if ($removed > 0) {
            AuditLog::record('Selected Products Removed', "{$removed} removed in bulk");
        }

        $message = "{$removed} ".Str::plural('product', $removed).' removed from selection.';
        if ($kept > 0) {
            $message .= " {$kept} kept because ".($kept === 1 ? 'it has a store product.' : 'they have a store product.');
        }

        return back()->with('status', $message);
    }

    /**
     * @return Builder<VendorProductCandidate>
     */
    private function selections(): Builder
    {
        return VendorProductCandidate::query()->whereIn('status', ['selected', 'listed']);
    }

    /**
     * @param  Builder<VendorProductCandidate>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if ($filters['q'] !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(fn (Builder $q) => $q
                ->where('title', 'like', $like)
                ->orWhere('category_hint', 'like', $like)
                ->orWhere('vendor_external_id', $filters['q']));
        }

        if ($filters['source']) {
            $query->where('vendor', $filters['source']);
        }

        if ($filters['cost']) {
            [, $min, $max] = self::COSTS[$filters['cost']];
            $query->when($min !== null, fn (Builder $q) => $q->where('base_cost', '>=', $min))
                ->when($max !== null, fn (Builder $q) => $q->where('base_cost', '<', $max));
        }

        if ($filters['added']) {
            $query->where('selected_at', '>=', now()->subDays((int) $filters['added']));
        }
    }

    /**
     * Mirrors VendorProductCandidate::stage().
     *
     * @param  Builder<VendorProductCandidate>  $query
     * @return Builder<VendorProductCandidate>
     */
    private function inStage(Builder $query, string $stage): Builder
    {
        $isLive = fn (Builder $q) => $q->where('is_active', true);

        return match ($stage) {
            'live' => $query->whereHas('products', $isLive),
            'draft' => $query->whereHas('products')->whereDoesntHave('products', $isLive),
            'pending' => $query->where('status', 'selected')->whereDoesntHave('products'),
            'deleted' => $query->where('status', 'listed')->whereDoesntHave('products'),
        };
    }
}
