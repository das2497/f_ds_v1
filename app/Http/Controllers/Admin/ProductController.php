<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiProductScore;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VendorProductCandidate;
use App\Services\Alerts\AdminAlerts;
use App\Services\Alerts\StockChanges;
use App\Services\GoogleSheets\ProductCatalogSheetDeleter;
use App\Services\GoogleSheets\ProductSheetImportStatus;
use App\Services\Html\DescriptionSanitizer;
use App\Services\Html\ProductStory;
use App\Services\Images\ImageOptimizer;
use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\PrintfulService;
use App\Services\Vendor\ProductStockMonitor;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ProductController extends Controller
{
    private const MAX_VIDEO_KB = 20480;

    public const ORIGINS = ['printful' => 'Printful', 'cj' => 'CJDropshipping', 'aliexpress' => 'AliExpress', 'manual' => 'Manual'];

    /** label, minimum (inclusive), maximum (exclusive) */
    public const PRICES = [
        'under10' => ['Under $10', null, 10],
        '10to25' => ['$10 – $25', 10, 25],
        '25to50' => ['$25 – $50', 25, 50],
        '50to100' => ['$50 – $100', 50, 100],
        'over100' => ['$100 and over', 100, null],
    ];

    public const ISSUES = [
        'no_category' => 'No category',
        'no_photos' => 'No photos',
        'no_variants' => 'No active variants',
        'check_design' => 'Check AliExpress design',
    ];

    public const STOCK = [
        'auto' => 'Auto-deactivated (all)',
        'out_of_stock' => 'Auto: out of stock',
        'not_available' => 'Auto: not available',
        'api_error' => 'Auto: API error',
        'ready' => 'Ready to activate',
    ];

    /** label, column, direction */
    public const SORTS = [
        'newest' => ['Newest first', 'created_at', 'desc'],
        'oldest' => ['Oldest first', 'created_at', 'asc'],
        'title_asc' => ['Name A–Z', 'title', 'asc'],
        'title_desc' => ['Name Z–A', 'title', 'desc'],
        'price_asc' => ['Price: low to high', 'price', 'asc'],
        'price_desc' => ['Price: high to low', 'price', 'desc'],
        'variants_asc' => ['Fewest variants', 'variants_count', 'asc'],
        'variants_desc' => ['Most variants', 'variants_count', 'desc'],
        'origin_asc' => ['Origin A–Z', 'source_vendor', 'asc'],
        'origin_desc' => ['Origin Z–A', 'source_vendor', 'desc'],
        'status_asc' => ['Inactive first', 'is_active', 'asc'],
        'status_desc' => ['Active first', 'is_active', 'desc'],
    ];

    public const PER_PAGE = [20, 50, 100];

    public function __construct(
        private readonly PrintfulService $printful,
        private readonly ImageOptimizer $imageOptimizer,
        private readonly ProductStockMonitor $stockMonitor,
        private readonly AdminAlerts $alerts,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $categories = Category::orderBy('name')->pluck('name', 'id');

        // Unknown values are ignored, so an old bookmark never errors.
        $pick = fn (string $key, array $options, ?string $default = null): ?string => array_key_exists($value = $request->string($key)->toString(), $options) ? $value : $default;

        $filters = [
            'q' => trim($request->string('q')->toString()),
            'status' => $pick('status', ['active' => 1, 'inactive' => 1]),
            'origin' => $pick('origin', self::ORIGINS),
            'category' => $pick('category', $categories->all()),
            'price' => $pick('price', self::PRICES),
            'issue' => $pick('issue', self::ISSUES),
            'stock' => $pick('stock', self::STOCK),
        ];
        $sort = $pick('sort', self::SORTS, 'newest');
        $perPage = in_array($request->integer('per_page'), self::PER_PAGE, true) ? $request->integer('per_page') : self::PER_PAGE[0];

        // Everything except the status, so each status tab can show how
        // many of the current search results it holds.
        $matching = Product::query();
        $this->applyListFilters($matching, $filters);

        $statusCounts = [
            'active' => $matching->clone()->where('is_active', true)->count(),
            'inactive' => $matching->clone()->where('is_active', false)->count(),
        ];

        [, $column, $direction] = self::SORTS[$sort];
        $products = $matching
            ->withCount(['variants', 'variants as uncertain_designs_count' => fn (Builder $variant) => $variant->whereNotNull('design_uncertain_since')])
            ->withSum(['variants as stock_total' => fn (Builder $variant) => $variant->where('is_active', true)], 'stock_quantity')
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('is_active', $status === 'active'))
            ->orderBy($column, $direction)
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        // Deleting the last item on the last page would leave it empty.
        if ($products->isEmpty() && $products->currentPage() > 1) {
            return redirect($products->url($products->lastPage()));
        }

        $sheetImport = app(ProductSheetImportStatus::class)->current();

        $autoDeactivate = ProductStockMonitor::enabled();
        $lowStockThreshold = StockChanges::lowStockThreshold();
        $stockOutages = array_filter(array_map(
            fn (string $vendor) => $this->stockMonitor->outage($vendor),
            array_combine(array_keys(ProductStockMonitor::VENDORS), array_keys(ProductStockMonitor::VENDORS)),
        ));
        $readyIds = Product::readyToReactivate()->pluck('id');
        $autoDeactivatedCounts = Product::where('is_active', false)
            ->whereNotNull('auto_deactivated_reason')
            ->whereNotIn('id', $readyIds)
            ->selectRaw('auto_deactivated_reason, count(*) as total')
            ->groupBy('auto_deactivated_reason')
            ->pluck('total', 'auto_deactivated_reason');

        $uncertainDesignCount = Product::whereHas('variants', fn (Builder $variant) => $variant->whereNotNull('design_uncertain_since'))->count();

        return view('admin.products.index', compact('uncertainDesignCount', 'products', 'filters', 'categories', 'sort', 'perPage', 'statusCounts', 'sheetImport', 'autoDeactivate', 'lowStockThreshold', 'stockOutages', 'readyIds', 'autoDeactivatedCounts'));
    }

    /**
     * @param  Builder<Product>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyListFilters(Builder $query, array $filters): void
    {
        if ($filters['q'] !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(fn (Builder $q) => $q
                ->where('title', 'like', $like)
                ->orWhereHas('variants', fn (Builder $variant) => $variant->where('sku', 'like', $like)));
        }

        $query->when($filters['origin'], fn (Builder $q, string $origin) => $q->where('source_vendor', $origin))
            ->when($filters['category'], fn (Builder $q, string $category) => $q->where('category_id', $category));

        if ($filters['price']) {
            [, $min, $max] = self::PRICES[$filters['price']];
            $query->when($min !== null, fn (Builder $q) => $q->where('price', '>=', $min))
                ->when($max !== null, fn (Builder $q) => $q->where('price', '<', $max));
        }

        match ($filters['stock']) {
            null => null,
            'auto' => $query->whereNotNull('auto_deactivated_reason'),
            'ready' => $query->readyToReactivate(),
            // Recovered products are listed under "Ready to activate" only.
            default => $query->where('auto_deactivated_reason', $filters['stock'])
                ->whereNotIn('id', Product::readyToReactivate()->pluck('id')),
        };

        match ($filters['issue']) {
            'no_category' => $query->whereNull('category_id'),
            'no_photos' => $query->where(fn (Builder $q) => $q->whereNull('images')->orWhereJsonLength('images', 0)),
            'no_variants' => $query->whereDoesntHave('variants', fn (Builder $variant) => $variant->where('is_active', true)),
            'check_design' => $query->whereHas('variants', fn (Builder $variant) => $variant->whereNotNull('design_uncertain_since')),
            default => null,
        };
    }

    public function create(VendorProductCandidate $candidate): View
    {
        $categories = Category::with('subcategories')->orderBy('sort_order')->get();
        $categoryMatch = $this->matchCategory($candidate->category_hint, $categories);

        // Re-sanitize even though CJService already does this on fetch: a
        // candidate selected before that fix was added still has the old,
        // unsanitized HTML sitting in its raw_payload snapshot. Cheap and
        // idempotent on already-clean HTML.
        $suggestedDescription = DescriptionSanitizer::sanitize($candidate->raw_payload['description'] ?? null);
        $profitMarginPercent = PricingSettingsController::profitMarginPercent();

        return view('admin.products.create', [
            'candidate' => $candidate,
            'categories' => $categories,
            'suggestedCategoryId' => $categoryMatch['category_id'],
            'suggestedSubcategoryId' => $categoryMatch['subcategory_id'],
            'suggestedDescription' => $suggestedDescription,
            'profitMarginPercent' => $profitMarginPercent,
            'suggestedPrice' => round($candidate->base_cost * (1 + $profitMarginPercent / 100), 2),
            'designPlacements' => $candidate->vendor === 'printful'
                ? $this->printful->getPrintfileTemplate($candidate->vendor_external_id)
                : [],
            'imageTemplateUrl' => $this->imageTemplateUrl(),
        ]);
    }

    /**
     * Vendors describe products in their own taxonomy (e.g. CJ's
     * "Home & Garden, Furniture / Home Storage / Home Office Storage"),
     * which never matches this shop's fixed category list verbatim. Guess
     * the closest category/subcategory by overlapping significant words,
     * so the form starts pre-selected instead of forcing the admin to
     * search a 7-category dropdown from scratch; they can always change it.
     *
     * @return array{category_id: ?int, subcategory_id: ?int}
     */
    private function matchCategory(?string $hint, Collection $categories): array
    {
        $hintWords = $this->significantWords((string) $hint);

        if ($hintWords === []) {
            return ['category_id' => null, 'subcategory_id' => null];
        }

        // Score subcategories first and prefer them: a vendor's leaf
        // category name (e.g. "Outdoor Play Equipment") is far more likely
        // to overlap with a specific subcategory ("Outdoor Play") than with
        // this shop's broad top-level name ("Toys & Games"), which the
        // vendor's own path may never mention at all.
        $bestSubcategory = null;
        $bestSubcategoryScore = 0;

        foreach ($categories as $category) {
            foreach ($category->subcategories as $subcategory) {
                $score = count(array_intersect($this->significantWords($subcategory->name), $hintWords));

                if ($score > $bestSubcategoryScore) {
                    $bestSubcategoryScore = $score;
                    $bestSubcategory = $subcategory;
                }
            }
        }

        if ($bestSubcategory) {
            return ['category_id' => $bestSubcategory->category_id, 'subcategory_id' => $bestSubcategory->id];
        }

        $bestCategory = null;
        $bestCategoryScore = 0;

        foreach ($categories as $category) {
            $score = count(array_intersect($this->significantWords($category->name), $hintWords));

            if ($score > $bestCategoryScore) {
                $bestCategoryScore = $score;
                $bestCategory = $category;
            }
        }

        return [
            'category_id' => $bestCategory?->id,
            'subcategory_id' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function significantWords(string $text): array
    {
        $stopwords = ['and', 'the', 'for', 'of', 'with', 'a', 'an', 'in', 'on', 'to'];
        $words = preg_split('/[^a-z0-9]+/i', strtolower($text)) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            fn ($word) => strlen($word) >= 3 && ! in_array($word, $stopwords, true)
        )));
    }

    public function createManual(): View
    {
        $categories = Category::with('subcategories')->orderBy('sort_order')->get();
        $profitMarginPercent = PricingSettingsController::profitMarginPercent();
        $imageTemplateUrl = $this->imageTemplateUrl();

        return view('admin.products.create-manual', compact('categories', 'profitMarginPercent', 'imageTemplateUrl'));
    }

    public function storeManual(Request $request): RedirectResponse
    {
        $this->normalizeSlugInput($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => $this->slugRules(),
            'description' => ['nullable', 'string', 'max:60000'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:320'],
            'short_description' => ['nullable', 'string', 'max:200'],
            'highlights' => ['nullable', 'array', 'max:3'],
            'highlights.*' => ['nullable', 'string', 'max:80'],
            'page_sections' => ProductStory::rules(),
            'category_id' => ['required', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'exists:subcategories,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'source_url' => ['nullable', 'string', 'max:2048'],
            // Images fetched from a source link (e.g. via the "Fetch from
            // AliExpress" button) arrive as already-hosted URLs here,
            // alongside whatever the admin uploads directly — merged the
            // same way the vendor-candidate flow merges vendor photos
            // with custom uploads.
            'images' => ['nullable', 'array'],
            'images.*' => ['string'],
            'custom_images' => ['nullable', 'array'],
            'custom_images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'video' => ['nullable', 'file', 'mimetypes:video/mp4', 'max:'.self::MAX_VIDEO_KB],
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct', 'unique:product_variants,sku'],
            'variants.*.option_label' => ['required', 'string', 'max:255'],
            'variants.*.color' => ['nullable', 'string', 'max:100'],
            'variants.*.size' => ['nullable', 'string', 'max:100'],
            'variants.*.cost_price' => ['required', 'numeric', 'min:0'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.weight_lb' => ['nullable', 'numeric', 'min:0'],
            'variants.*.image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'variants.*.vendor_image' => ['nullable', 'string'],
        ]);

        $isActive = $request->boolean('is_active');
        $imageUrls = $this->mergeImages($validated['images'] ?? [], $request->file('custom_images', []));
        $videoPath = $request->hasFile('video') ? $request->file('video')->store('products/videos', 'public') : null;

        $product = DB::transaction(function () use ($request, $validated, $isActive, $imageUrls, $videoPath) {
            $product = Product::create([
                'category_id' => $validated['category_id'],
                'subcategory_id' => $validated['subcategory_id'] ?? null,
                'source_vendor' => 'manual',
                'source_url' => $validated['source_url'] ?? null,
                'title' => $validated['title'],
                'slug' => $validated['slug'] ?? $this->uniqueSlug($validated['title']),
                'description' => DescriptionSanitizer::sanitizeRich($validated['description'] ?? null),
                'meta_title' => $this->normalizeMetaText($validated['meta_title'] ?? null),
                'meta_description' => $this->normalizeMetaText($validated['meta_description'] ?? null),
                'short_description' => $this->normalizeMetaText($validated['short_description'] ?? null),
                'highlights' => $this->normalizeHighlights($validated['highlights'] ?? []),
                'page_sections' => ProductStory::clean($validated['page_sections'] ?? null),
                'price' => $validated['price'],
                'compare_at_price' => $validated['compare_at_price'] ?? null,
                'images' => $imageUrls,
                'video_path' => $videoPath,
                'is_active' => $isActive,
            ]);

            foreach ($validated['variants'] as $i => $variant) {
                $product->variants()->create([
                    'sku' => $variant['sku'],
                    'option_label' => $variant['option_label'],
                    'image' => $this->resolveVariantImage($request, "variants.{$i}.image", $variant['vendor_image'] ?? null),
                    'color' => $variant['color'] ?? null,
                    'size' => $variant['size'] ?? null,
                    'cost_price' => $variant['cost_price'],
                    'price' => $variant['price'] ?? null,
                    'weight_lb' => $variant['weight_lb'] ?? null,
                    'stock_status' => 'in_stock',
                    'is_active' => true,
                ]);
            }

            return $product;
        });

        return redirect()->route('admin.products')->with('status', "\"{$product->title}\" published to the store.");
    }

    public function store(Request $request): RedirectResponse
    {
        $this->normalizeSlugInput($request);

        $validated = $request->validate([
            'candidate_id' => ['required', 'exists:vendor_product_candidates,id'],
            'title' => ['required', 'string', 'max:255'],
            'slug' => $this->slugRules(),
            'description' => ['nullable', 'string', 'max:60000'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:320'],
            'short_description' => ['nullable', 'string', 'max:200'],
            'highlights' => ['nullable', 'array', 'max:3'],
            'highlights.*' => ['nullable', 'string', 'max:80'],
            'page_sections' => ProductStory::rules(),
            'category_id' => ['required', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'exists:subcategories,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'is_customizable' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array'],
            'images.*' => ['string'],
            'custom_images' => ['nullable', 'array'],
            'custom_images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'video' => ['nullable', 'file', 'mimetypes:video/mp4', 'max:'.self::MAX_VIDEO_KB],
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.list' => ['nullable', 'boolean'],
            'variants.*.sku' => ['required', 'string', 'max:100'],
            'variants.*.vendor_sku' => ['nullable', 'string', 'max:100'],
            'variants.*.option_label' => ['required', 'string', 'max:255'],
            'variants.*.color' => ['nullable', 'string', 'max:100'],
            'variants.*.size' => ['nullable', 'string', 'max:100'],
            'variants.*.cost_price' => ['required', 'numeric', 'min:0'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.weight_lb' => ['nullable', 'numeric', 'min:0'],
            'variants.*.image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'variants.*.vendor_image' => ['nullable', 'string'],
        ]);

        $candidate = VendorProductCandidate::findOrFail($validated['candidate_id']);

        $listedVariants = collect($validated['variants'])->filter(fn ($v) => ! empty($v['list']));

        abort_if($listedVariants->isEmpty(), 422, 'Select at least one variant to list.');

        $isActive = $request->boolean('is_active');
        // Letting customers design their own artwork only makes sense for a
        // Printful product — nothing else in this app's fulfillment path
        // (FulfillmentEngine, PrintfulService::buildOrderFiles) knows what
        // to do with a design_data payload for any other vendor.
        $isCustomizable = $candidate->vendor === 'printful' && $request->boolean('is_customizable');
        $imageUrls = $this->mergeImages($validated['images'] ?? [], $request->file('custom_images', []));
        $videoPath = $request->hasFile('video') ? $request->file('video')->store('products/videos', 'public') : null;

        $variantImages = $listedVariants->mapWithKeys(fn ($variant, $i) => [
            $i => $this->resolveVariantImage($request, "variants.{$i}.image", $variant['vendor_image'] ?? null),
        ]);

        $product = DB::transaction(function () use ($validated, $candidate, $listedVariants, $isActive, $isCustomizable, $imageUrls, $videoPath, $variantImages) {
            $product = Product::create([
                'category_id' => $validated['category_id'],
                'subcategory_id' => $validated['subcategory_id'] ?? null,
                'vendor_product_candidate_id' => $candidate->id,
                'source_vendor' => $candidate->vendor,
                'title' => $validated['title'],
                'slug' => $validated['slug'] ?? $this->uniqueSlug($validated['title']),
                'description' => DescriptionSanitizer::sanitizeRich($validated['description'] ?? null),
                'meta_title' => $this->normalizeMetaText($validated['meta_title'] ?? null),
                'meta_description' => $this->normalizeMetaText($validated['meta_description'] ?? null),
                'short_description' => $this->normalizeMetaText($validated['short_description'] ?? null),
                'highlights' => $this->normalizeHighlights($validated['highlights'] ?? []),
                'page_sections' => ProductStory::clean($validated['page_sections'] ?? null),
                'price' => $validated['price'],
                'compare_at_price' => $validated['compare_at_price'] ?? null,
                'images' => $imageUrls,
                'video_path' => $videoPath,
                'is_active' => $isActive,
                'is_customizable' => $isCustomizable,
            ]);

            foreach ($listedVariants as $i => $variant) {
                // Draft designs are saved pre-publish keyed by the vendor's
                // own variant SKU (no real ProductVariant row exists yet at
                // that point) — hand each one off to its matching variant
                // now that it's actually being created.
                $draftDesign = $variant['vendor_sku'] ?? null
                    ? ($candidate->design_data[$variant['vendor_sku']] ?? null)
                    : null;

                $product->variants()->create([
                    'sku' => $variant['sku'],
                    'vendor_sku' => $variant['vendor_sku'] ?? null,
                    'option_label' => $variant['option_label'],
                    'image' => $variantImages[$i] ?? null,
                    'color' => $variant['color'] ?? null,
                    'size' => $variant['size'] ?? null,
                    'cost_price' => $variant['cost_price'],
                    'price' => $variant['price'] ?? null,
                    'weight_lb' => $variant['weight_lb'] ?? null,
                    'design_data' => $draftDesign,
                    'stock_status' => 'in_stock',
                    'is_active' => true,
                ]);
            }

            $candidate->update(['status' => 'listed']);

            // Carries the AI's sourcing verdict (if this candidate was ever
            // scored during research) forward onto the real product, so the
            // "why we sourced this" reasoning is still visible after
            // publishing instead of only living on the now-hard-to-reach
            // research page.
            AiProductScore::where('vendor', $candidate->vendor)
                ->where('vendor_external_id', $candidate->vendor_external_id)
                ->update(['product_id' => $product->id]);

            return $product;
        });

        if ($warning = $this->deactivateIfUnsellable($product)) {
            return redirect()->route('admin.products')
                ->with('status', "\"{$product->title}\" was saved as a draft.")
                ->withErrors(['is_active' => $warning]);
        }

        return redirect()->route('admin.products')->with('status', "\"{$product->title}\" published to the store.");
    }

    /**
     * Admin-facing explanation of which variants still need a design, or
     * null when the product can be sold as-is.
     */
    private function missingDesignMessage(Product $product): ?string
    {
        $missing = $product->activeVariantsMissingDesign();

        if ($missing->isEmpty()) {
            return null;
        }

        $labels = $missing->pluck('option_label')->take(5)->implode(', ').($missing->count() > 5 ? ', …' : '');

        return "\"{$product->title}\" can't be Active yet: Printful needs a design (print file) for every variant it sells. Add one on the edit page for: {$labels}. Or tick \"Customizable\" so customers upload their own.";
    }

    /**
     * Why Printful would reject this product's orders, or null when it can
     * be sold as-is.
     */
    private function unsellableMessage(Product $product): ?string
    {
        if ($product->hasActiveVariant() && ! $product->shipsToUs()) {
            return "\"{$product->title}\" can't be Active: Printful doesn't ship it to the US.";
        }

        return $this->missingDesignMessage($product);
    }

    /**
     * Saves still go through, but a Printful product whose orders would
     * be rejected (no design, or not shipped to the US) is kept off the
     * storefront as a draft rather than failing after payment.
     */
    private function deactivateIfUnsellable(Product $product): ?string
    {
        if (! $product->is_active || ! ($message = $this->unsellableMessage($product))) {
            return null;
        }

        $product->update(['is_active' => false]);

        return $message;
    }

    private function adminName(): string
    {
        return (string) (auth()->user()?->name ?? 'an admin');
    }

    public function toggleStatus(Product $product): RedirectResponse
    {
        if (! $product->is_active && ! $product->hasActiveVariant()) {
            return back()->withErrors(['is_active' => "\"{$product->title}\" has no active variants yet — add or fetch them on its edit page before activating it."]);
        }

        if (! $product->is_active && ($blocker = $this->unsellableMessage($product))) {
            return back()->withErrors(['is_active' => $blocker]);
        }

        if (! $product->is_active && ($blocker = $this->stockMonitor->activationBlocker($product))) {
            return back()->withErrors(['is_active' => $blocker]);
        }

        $product->update(['is_active' => ! $product->is_active]);

        AuditLog::record(
            $product->is_active ? 'Product Activated' : 'Product Deactivated',
            "\"{$product->title}\" (#{$product->id})"
        );

        $this->alerts->productStatusChanged([$product], $product->is_active, $this->adminName());

        return back()->with('status', "\"{$product->title}\" is now ".($product->is_active ? 'active.' : 'inactive.'));
    }

    /**
     * Activates the ticked products, under the same rules as activating
     * them one at a time.
     */
    public function bulkActivate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:'.max(self::PER_PAGE)],
            'ids.*' => ['integer'],
        ], ['ids.required' => 'Select at least one product to activate.']);

        $activated = [];
        $blockers = [];

        foreach (Product::whereIn('id', $validated['ids'])->where('is_active', false)->get() as $product) {
            $blocker = $product->hasActiveVariant()
                ? $this->unsellableMessage($product) ?? $this->stockMonitor->activationBlocker($product)
                : "\"{$product->title}\" has no active variants yet.";

            if ($blocker) {
                $blockers[] = $blocker;

                continue;
            }

            $product->update(['is_active' => true]);
            $activated[$product->id] = $product;
        }

        if ($activated !== []) {
            AuditLog::record('Product Activated', count($activated).' activated in bulk: #'.implode(', #', array_keys($activated)));
            $this->alerts->productStatusChanged($activated, true, $this->adminName());
        }

        $redirect = back()->with('status', count($activated).' '.Str::plural('product', count($activated)).' activated.');

        if ($blockers !== []) {
            $redirect->withErrors(['is_active' => count($blockers).' kept inactive. '.implode(' ', array_slice($blockers, 0, 5)).(count($blockers) > 5 ? ' …' : '')]);
        }

        return $redirect;
    }

    public function destroy(Product $product): RedirectResponse
    {
        $title = $product->title;

        $product->delete();

        AuditLog::record('Product Deleted', "\"{$title}\" (#{$product->id})");

        return $this->backToList()->with('status', "\"{$title}\" was deleted.");
    }

    /**
     * Deletes the ticked products. Any with an order not yet sent to its
     * supplier is kept: fulfillment reads the supplier's variant ID from
     * the product, so deleting it would make that paid order fail.
     */
    public function bulkDestroy(Request $request, ProductCatalogSheetDeleter $deleter): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:'.max(self::PER_PAGE)],
            'ids.*' => ['integer'],
        ], ['ids.required' => 'Select at least one product to delete.']);

        $selectedIds = Product::whereIn('id', $validated['ids'])->pluck('id');
        $awaitingOrderIds = $this->productIdsWithUnsentOrders($selectedIds);
        $deleted = $deleter->delete($selectedIds->diff($awaitingOrderIds)->values()->all());

        if ($deleted > 0) {
            AuditLog::record('Product Deleted', "{$deleted} deleted in bulk: #".$selectedIds->diff($awaitingOrderIds)->implode(', #'));
        }

        $message = "{$deleted} ".Str::plural('product', $deleted).' deleted.';
        if ($awaitingOrderIds->isNotEmpty()) {
            $kept = $awaitingOrderIds->count();
            $message .= " {$kept} kept because ".($kept === 1 ? 'it has' : 'they have').' an order not yet sent to the supplier.';
        }

        return $this->backToList()->with('status', $message);
    }

    /**
     * @param  Collection<int, int>  $productIds
     * @return Collection<int, int>
     */
    private function productIdsWithUnsentOrders(Collection $productIds): Collection
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereIn('product_variants.product_id', $productIds)
            ->whereIn('orders.status', ['pending_payment', 'paid'])
            ->whereNotExists(fn ($query) => $query->from('vendor_order_items')
                ->join('vendor_orders', 'vendor_orders.id', '=', 'vendor_order_items.vendor_order_id')
                ->whereColumn('vendor_order_items.order_item_id', 'order_items.id')
                ->where('vendor_orders.status', 'submitted'))
            ->distinct()
            ->pluck('product_variants.product_id');
    }

    /**
     * The list as the admin left it — same filters and page.
     */
    private function backToList(): RedirectResponse
    {
        return redirect()->back(fallback: route('admin.products'));
    }

    public function destroyVariant(ProductVariant $variant): RedirectResponse
    {
        $product = $variant->product;

        // A product with zero variants has nothing for the storefront's
        // "Add to Cart" to resolve to, so the last one can't be removed —
        // the admin has to either replace it first or delete the product.
        if ($product->variants()->count() <= 1) {
            return back()->withErrors(['variants' => 'Can\'t delete the only variant left on this product — add a replacement first, or delete the product instead.']);
        }

        $label = $variant->option_label;
        $variant->delete();

        AuditLog::record('Product Variant Deleted', "\"{$label}\" removed from \"{$product->title}\" (#{$product->id})");

        return back()->with('status', "\"{$label}\" variant was deleted.");
    }

    /**
     * Marks the ticked variants active or inactive, or deletes them, under
     * the same rules as doing it one at a time: a product can't lose its
     * last variant, and an Active product can't be left with no active one.
     */
    public function bulkVariants(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:activate,deactivate,delete'],
            'variant_ids' => ['required', 'array'],
            'variant_ids.*' => ['integer'],
        ], ['variant_ids.required' => 'Select at least one variant.']);

        $selected = $product->variants()->whereIn('id', $validated['variant_ids'])->get();
        if ($selected->isEmpty()) {
            return back()->withErrors(['variants' => 'None of the selected variants belong to this product.']);
        }

        $count = $selected->count();
        $noun = Str::plural('variant', $count);
        $remaining = $product->variants()->whereNotIn('id', $selected->modelKeys());

        if ($validated['action'] === 'delete') {
            if (! $remaining->exists()) {
                return back()->withErrors(['variants' => 'Can\'t delete every variant on this product — keep at least one, or delete the product instead.']);
            }

            $labels = $selected->pluck('option_label');
            $selected->each->delete();

            AuditLog::record('Product Variant Deleted', "{$count} removed in bulk from \"{$product->title}\" (#{$product->id}): \"".$labels->implode('", "').'"');

            return back()->with('status', "{$count} {$noun} deleted.");
        }

        $isActive = $validated['action'] === 'activate';

        if (! $isActive && $product->is_active && ! $remaining->where('is_active', true)->exists()) {
            return back()->withErrors(['variants' => 'An Active product needs at least one active variant — keep one active, or untick the product\'s Active first.']);
        }

        $product->variants()->whereIn('id', $selected->modelKeys())->update(['is_active' => $isActive]);

        AuditLog::record(
            $isActive ? 'Product Variant Activated' : 'Product Variant Deactivated',
            "{$count} in bulk on \"{$product->title}\" (#{$product->id}): \"".$selected->pluck('option_label')->implode('", "').'"'
        );

        $status = "{$count} {$noun} marked ".($isActive ? 'active.' : 'inactive.');

        if ($warning = $this->deactivateIfUnsellable($product->refresh())) {
            $this->alerts->productStatusChanged([$product], false, $this->adminName(), $warning);

            return back()->with('status', $status)->withErrors(['is_active' => $warning]);
        }

        return back()->with('status', $status);
    }

    public function edit(Product $product, AliExpressService $aliExpress): View
    {
        $product->load('variants', 'vendorProductCandidate', 'aiScore');

        if ($product->source_vendor === 'aliexpress') {
            $aliExpress->sourcesFor($product)->loadCount([
                'variantSkus',
                'variantSkus as in_stock_variant_skus_count' => fn ($query) => $query->where('stock_quantity', '>', 0),
            ]);
        }
        $categories = Category::with('subcategories')->orderBy('sort_order')->get();

        // Printful/CJ candidates carry variants the admin never ticked at
        // publish time (identified by matching vendor_sku), which is what
        // this section is for. AliExpress has no such "pick which ones"
        // step — every scraped variant is created immediately on import —
        // and its variants have no vendor_sku to match against anyway, so
        // there's never anything genuinely left over to offer here. Keyed
        // off the candidate's own `vendor`, not the product's
        // `source_vendor`, since that's the field that actually describes
        // what shape raw_payload is in.
        $usedVendorSkus = $product->variants->pluck('vendor_sku')->filter()->all();
        $availableVendorVariants = in_array($product->vendorProductCandidate?->vendor, ['printful', 'cj'], true)
            ? collect($product->vendorProductCandidate?->raw_payload['variants'] ?? [])
                ->reject(fn ($variant) => in_array($variant['vendor_sku'] ?? null, $usedVendorSkus, true))
                ->values()
            : collect();

        $designPlacements = $product->source_vendor === 'printful' && $product->vendorProductCandidate
            ? $this->printful->getPrintfileTemplate($product->vendorProductCandidate->vendor_external_id)
            : [];

        // Every photo already associated with this product — the vendor's
        // own per-variant images and overall preview, plus whatever is
        // currently in the product's own gallery (which can include
        // custom photos the admin already uploaded there) — so a variant
        // row can be pointed at any of them, not just whichever one was
        // auto-assigned at publish time or a freshly uploaded new file.
        $pickableImages = collect($product->vendorProductCandidate?->raw_payload['variants'] ?? [])
            ->pluck('image')
            ->filter()
            ->unique()
            ->values();
        if ($product->vendorProductCandidate?->preview_image_url) {
            $pickableImages = collect([$product->vendorProductCandidate->preview_image_url])->merge($pickableImages)->unique()->values();
        }
        $pickableImages = collect($product->images ?? [])->merge($pickableImages)->unique()->values();
        $profitMarginPercent = PricingSettingsController::profitMarginPercent();
        $imageTemplateUrl = $this->imageTemplateUrl();

        return view('admin.products.edit', compact('product', 'categories', 'availableVendorVariants', 'designPlacements', 'pickableImages', 'profitMarginPercent', 'imageTemplateUrl'));
    }

    /**
     * Streams one of this product's own gallery images back with a
     * forced "attachment" disposition, so the browser saves it instead of
     * just navigating to it — needed because most of these URLs point at
     * a vendor CDN (Printful, AliExpress, CJ) that won't set that header
     * itself. Restricted to $product->images (rather than taking any URL)
     * so this can't be used as an open fetch proxy.
     */
    public function downloadImage(Request $request, Product $product): HttpResponse
    {
        $validated = $request->validate(['url' => ['required', 'string']]);
        $url = $validated['url'];

        abort_unless(in_array($url, $product->images ?? [], true), 404);

        $position = array_search($url, $product->images, true) + 1;
        $extension = pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION) ?: 'jpg';
        $filename = Str::slug($product->title).'-'.$position.'.'.$extension;

        $publicDiskPrefix = rtrim(Storage::disk('public')->url(''), '/');
        if (Str::startsWith($url, $publicDiskPrefix)) {
            $path = ltrim(Str::after($url, $publicDiskPrefix), '/');
            abort_unless(Storage::disk('public')->exists($path), 404);

            return Storage::disk('public')->download($path, $filename);
        }

        $response = Http::timeout(15)->get($url);
        abort_unless($response->successful(), 404);

        return response()->streamDownload(function () use ($response) {
            echo $response->body();
        }, $filename, ['Content-Type' => $response->header('Content-Type') ?: 'application/octet-stream']);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->normalizeSlugInput($request, $product);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => $this->slugRules($request, $product),
            'description' => ['nullable', 'string', 'max:60000'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:320'],
            'short_description' => ['nullable', 'string', 'max:200'],
            'highlights' => ['nullable', 'array', 'max:3'],
            'highlights.*' => ['nullable', 'string', 'max:80'],
            'page_sections' => ProductStory::rules(),
            'category_id' => ['required', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'exists:subcategories,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'is_customizable' => ['nullable', 'boolean'],
            'keep_images' => ['nullable', 'array'],
            'keep_images.*' => ['string'],
            'custom_images' => ['nullable', 'array'],
            'custom_images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_video' => ['nullable', 'boolean'],
            'video' => ['nullable', 'file', 'mimetypes:video/mp4', 'max:'.self::MAX_VIDEO_KB],
            'existing_variants' => ['nullable', 'array'],
            'existing_variants.*.option_label' => ['required', 'string', 'max:255'],
            'existing_variants.*.color' => ['nullable', 'string', 'max:100'],
            'existing_variants.*.size' => ['nullable', 'string', 'max:100'],
            'existing_variants.*.sku' => ['required', 'string', 'max:100'],
            'existing_variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'existing_variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'existing_variants.*.weight_lb' => ['nullable', 'numeric', 'min:0'],
            'existing_variants.*.stock_status' => ['nullable', 'in:in_stock,out_of_stock'],
            'existing_variants.*.stock_quantity' => ['nullable', 'integer', 'min:0', 'max:4000000000'],
            'existing_variants.*.is_active' => ['nullable', 'boolean'],
            'existing_variants.*.image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'existing_variants.*.vendor_image' => ['nullable', 'string'],
            'new_variants' => ['nullable', 'array'],
            'new_variants.*.add' => ['nullable', 'boolean'],
            'new_variants.*.vendor_sku' => ['nullable', 'string'],
            'new_variants.*.vendor_image' => ['nullable', 'string'],
            'new_variants.*.option_label' => ['nullable', 'string', 'max:255'],
            'new_variants.*.color' => ['nullable', 'string', 'max:100'],
            'new_variants.*.size' => ['nullable', 'string', 'max:100'],
            'new_variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'new_variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'new_variants.*.weight_lb' => ['nullable', 'numeric', 'min:0'],
            'new_variants.*.sku' => ['nullable', 'string', 'max:100'],
            'new_variants.*.image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $skuError = $this->findSkuConflict($product, $validated['existing_variants'] ?? [], $validated['new_variants'] ?? []);
        if ($skuError) {
            return back()->withErrors(['variants' => $skuError])->withInput();
        }

        if ($request->boolean('is_active') && ! $this->willHaveActiveVariant($product, $validated)) {
            return back()->withErrors(['is_active' => 'A product needs at least one active variant before it can be Active — add one (or use "Fetch from AliExpress"), or untick Active to save it as a draft.'])->withInput();
        }

        $oldPrice = (float) $product->price;
        $oldSlug = $product->slug;
        $wasActive = $product->is_active;
        $autoDeactivation = $product->only(['auto_deactivated_reason', 'auto_deactivated_at']);

        $videoPath = $product->video_path;
        if ($request->hasFile('video')) {
            if ($videoPath) {
                Storage::disk('public')->delete($videoPath);
            }
            $videoPath = $request->file('video')->store('products/videos', 'public');
        } elseif ($request->boolean('remove_video') && $videoPath) {
            Storage::disk('public')->delete($videoPath);
            $videoPath = null;
        }

        DB::transaction(function () use ($request, $validated, $product, $videoPath) {
            $product->update([
                'title' => $validated['title'],
                'slug' => $validated['slug'] ?? $product->slug,
                'description' => DescriptionSanitizer::sanitizeRich($validated['description'] ?? null),
                'meta_title' => $this->normalizeMetaText($validated['meta_title'] ?? null),
                'meta_description' => $this->normalizeMetaText($validated['meta_description'] ?? null),
                'short_description' => $this->normalizeMetaText($validated['short_description'] ?? null),
                'highlights' => $this->normalizeHighlights($validated['highlights'] ?? []),
                'page_sections' => ProductStory::clean($validated['page_sections'] ?? null),
                'category_id' => $validated['category_id'],
                'subcategory_id' => $validated['subcategory_id'] ?? null,
                'price' => $validated['price'],
                'compare_at_price' => $validated['compare_at_price'] ?? null,
                'images' => $this->mergeImages($validated['keep_images'] ?? [], $request->file('custom_images', [])),
                'video_path' => $videoPath,
                'is_active' => $request->boolean('is_active'),
                // Same Printful-only restriction as the create flow — see
                // ProductController::store().
                'is_customizable' => $product->source_vendor === 'printful' && $request->boolean('is_customizable'),
            ]);

            foreach ($validated['existing_variants'] ?? [] as $variantId => $data) {
                $variant = $product->variants->firstWhere('id', (int) $variantId);
                if (! $variant) {
                    continue;
                }

                // Counted by hand only when there is no source to ask.
                $stockQuantity = isset(ProductStockMonitor::VENDORS[$product->source_vendor])
                    ? $variant->stock_quantity
                    : ($data['stock_quantity'] ?? null);
                $soldOutByHand = $stockQuantity !== null && (int) $stockQuantity === 0 && ! isset(ProductStockMonitor::VENDORS[$product->source_vendor]);

                $variant->update([
                    'option_label' => $data['option_label'],
                    'color' => $data['color'] ?? null,
                    'size' => $data['size'] ?? null,
                    'sku' => $data['sku'],
                    'cost_price' => $data['cost_price'] ?? $variant->cost_price,
                    'price' => $data['price'] ?? null,
                    'weight_lb' => $data['weight_lb'] ?? null,
                    // A freshly picked vendor image (from the "Choose Vendor
                    // Image" picker) wins over the variant's current image,
                    // but an uploaded file always wins over either — see
                    // resolveVariantImage().
                    'image' => $this->resolveVariantImage($request, "existing_variants.{$variantId}.image", $data['vendor_image'] ?? $variant->image),
                    'stock_status' => $soldOutByHand ? 'out_of_stock' : ($data['stock_status'] ?? $variant->stock_status),
                    'stock_quantity' => $stockQuantity,
                    'is_active' => ! empty($data['is_active']),
                ]);
            }

            foreach ($validated['new_variants'] ?? [] as $i => $data) {
                if (empty($data['add'])) {
                    continue;
                }

                $product->variants()->create([
                    'sku' => $data['sku'],
                    'vendor_sku' => $data['vendor_sku'] ?? null,
                    'option_label' => $data['option_label'] ?? 'Variant',
                    'image' => $this->resolveVariantImage($request, "new_variants.{$i}.image", $data['vendor_image'] ?? null),
                    'color' => $data['color'] ?? null,
                    'size' => $data['size'] ?? null,
                    'cost_price' => $data['cost_price'] ?? 0,
                    'price' => $data['price'] ?? null,
                    'weight_lb' => $data['weight_lb'] ?? null,
                    'stock_status' => 'in_stock',
                    'is_active' => true,
                ]);
            }
        });

        if ($oldPrice !== (float) $validated['price']) {
            AuditLog::record(
                'Price Override',
                "Product \"{$product->title}\" (#{$product->id}): \${$oldPrice} → \${$validated['price']}"
            );
        }

        if ($oldSlug !== $product->slug) {
            AuditLog::record('Product URL Changed', "Product \"{$product->title}\" (#{$product->id}): {$oldSlug} → {$product->slug}");
        }

        // Not back(): the previous URL may hold the old slug.
        $editPage = redirect()->route('admin.products.edit', $product);

        if ($warning = $this->deactivateIfUnsellable($product->refresh())) {
            if ($wasActive) {
                $this->alerts->productStatusChanged([$product], false, $this->adminName(), $warning);
            }

            return $editPage->with('status', 'Product updated.')->withErrors(['is_active' => $warning]);
        }

        if (! $wasActive && $product->is_active && ($blocker = $this->stockMonitor->activationBlocker($product))) {
            $product->update(['is_active' => false] + $autoDeactivation);

            return $editPage->with('status', 'Product updated.')->withErrors(['is_active' => $blocker]);
        }

        if ($wasActive !== $product->is_active) {
            $this->alerts->productStatusChanged([$product], $product->is_active, $this->adminName());
        }

        return $editPage->with('status', 'Product updated.');
    }

    /**
     * Judged on the state this update would leave behind: submitted rows
     * use their posted "Active" tick, unsubmitted ones keep their current
     * flag, and any variant being added counts (new ones start active).
     *
     * @param  array<string, mixed>  $validated
     */
    private function willHaveActiveVariant(Product $product, array $validated): bool
    {
        $submitted = $validated['existing_variants'] ?? [];

        $hasActiveExisting = $product->variants->contains(fn (ProductVariant $variant) => array_key_exists($variant->id, $submitted)
            ? ! empty($submitted[$variant->id]['is_active'])
            : $variant->is_active
        );

        return $hasActiveExisting || collect($validated['new_variants'] ?? [])->contains(fn ($data) => ! empty($data['add']));
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $existingVariants
     * @param  array<int|string, array<string, mixed>>  $newVariants
     */
    private function findSkuConflict(Product $product, array $existingVariants, array $newVariants): ?string
    {
        $skus = [];

        foreach ($existingVariants as $variantId => $data) {
            $sku = $data['sku'];
            if (ProductVariant::where('sku', $sku)->where('id', '!=', (int) $variantId)->exists()) {
                return "SKU \"{$sku}\" is already used by another variant.";
            }
            $skus[] = $sku;
        }

        foreach ($newVariants as $data) {
            if (empty($data['add'])) {
                continue;
            }
            $sku = $data['sku'] ?? null;
            if (blank($sku)) {
                return 'Enter an internal SKU for every variant you add.';
            }
            if (ProductVariant::where('sku', $sku)->exists()) {
                return "SKU \"{$sku}\" is already used by another variant.";
            }
            $skus[] = $sku;
        }

        if (count($skus) !== count(array_unique($skus))) {
            return 'Each variant needs a unique internal SKU.';
        }

        return null;
    }

    /**
     * The logo/border overlay admin-image-crop.js previews on every photo
     * crop screen — null until an admin has uploaded one via
     * ImageTemplateSettingsController.
     */
    private function imageTemplateUrl(): ?string
    {
        $path = ImageTemplateSettingsController::path();

        return $path ? Storage::disk('public')->url($path) : null;
    }

    private function resolveVariantImage(Request $request, string $fileKey, ?string $fallbackUrl): ?string
    {
        if ($request->hasFile($fileKey)) {
            return Storage::disk('public')->url($this->imageOptimizer->store($request->file($fileKey), 'products/variants', applyTemplate: true));
        }

        return $fallbackUrl ?: null;
    }

    /**
     * @param  array<int, string>  $selectedUrls
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return array<int, string>
     */
    private function mergeImages(array $selectedUrls, array $uploadedFiles): array
    {
        $imageUrls = array_values($selectedUrls);

        foreach ($uploadedFiles as $file) {
            $imageUrls[] = Storage::disk('public')->url($this->imageOptimizer->store($file, 'products', applyTemplate: true));
        }

        return $imageUrls;
    }

    /**
     * Collapses stray whitespace and line breaks; a blank value is stored as
     * null so the product page falls back to its shop title or description.
     */
    private function normalizeMetaText(?string $metaText): ?string
    {
        return filled($metaText) ? Str::squish($metaText) : null;
    }

    /**
     * Turns whatever was typed into a URL-safe slug. Input with nothing
     * usable in it is left alone for slugRules() to reject.
     */
    private function normalizeSlugInput(Request $request, ?Product $product = null): void
    {
        $slug = $request->input('slug');

        if (is_string($slug) && $slug !== $product?->slug && Str::slug($slug) !== '') {
            $request->merge(['slug' => Str::slug($slug)]);
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function slugRules(?Request $request = null, ?Product $product = null): array
    {
        if ($product && $request?->input('slug') === $product->slug) {
            return ['string'];
        }

        return [
            'bail', 'nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
            // These would collide with the admin's own /products/... routes.
            'not_in:create,delete-sheet',
            function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                if (Product::isSlugTaken($value, $product)) {
                    $fail('This URL slug is already used by another product, or still redirects to one.');
                }
            },
        ];
    }

    /**
     * Drops blank lines so the product page only lists benefits that were
     * actually filled in; null when there are none.
     *
     * @param  array<int, string|null>  $highlights
     * @return list<string>|null
     */
    private function normalizeHighlights(array $highlights): ?array
    {
        $filled = array_values(array_filter(array_map($this->normalizeMetaText(...), $highlights)));

        return $filled ?: null;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $slug = $base;
        $i = 1;

        while (Product::isSlugTaken($slug)) {
            $slug = "{$base}-".++$i;
        }

        return $slug;
    }
}
