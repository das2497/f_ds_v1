<?php

namespace App\Http\Controllers;

use App\Models\AnalyticsDemandLog;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Subcategory;
use App\Services\Analytics\AttributionService;
use App\Services\Analytics\BotDetector;
use App\Services\Analytics\EventTracker;
use App\Services\Analytics\Ga4BrowserEvents;
use App\Services\Search\CategorySuggester;
use App\Services\Search\SpellingCorrector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function __construct(
        private readonly EventTracker $tracker,
        private readonly AttributionService $attribution,
        private readonly SpellingCorrector $spelling,
        private readonly Ga4BrowserEvents $ga4Events,
        private readonly BotDetector $bots,
    ) {}

    private const SUGGESTION_LIMIT = 6;

    private const SORT_OPTIONS = ['newest', 'trending', 'price_asc', 'price_desc', 'name_asc'];

    /** How far back "Trending" looks when counting units sold. */
    private const TRENDING_WINDOW_DAYS = 30;

    /** Order statuses that count as a sale — the same set the admin dashboard uses. */
    private const SOLD_ORDER_STATUSES = ['paid', 'refunded'];

    public function index(Request $request): View
    {
        $category = $request->filled('cat') ? Category::where('slug', $request->string('cat'))->first() : null;
        $subcategory = $request->filled('sub') ? Subcategory::where('slug', $request->string('sub'))->first() : null;

        $sort = in_array($request->string('sort')->toString(), self::SORT_OPTIONS, true)
            ? $request->string('sort')->toString()
            : 'newest';
        $minPrice = $request->filled('min_price') ? max(0, (float) $request->input('min_price')) : null;
        $maxPrice = $request->filled('max_price') ? max(0, (float) $request->input('max_price')) : null;
        $inStockOnly = $request->boolean('in_stock');
        // The header's "Deals" link uses ?deals=1; it is the same filter as the "On Sale" checkbox.
        $onSale = $request->boolean('on_sale') || $request->boolean('deals');

        $findProducts = fn (?string $term) => Product::query()
            ->with('variants')
            ->where('is_active', true)
            // Customer-customizable Printful products get their own
            // "Custom Prints" tab (CustomPrintController) and never show
            // up mixed into this catalog.
            ->where('is_customizable', false)
            ->when($category, fn ($q) => $q->where('category_id', $category->id))
            ->when($subcategory, fn ($q) => $q->where('subcategory_id', $subcategory->id))
            ->when($term !== null, fn ($q) => $q->matchingSearch($term))
            ->when($minPrice !== null, fn ($q) => $q->where('price', '>=', $minPrice))
            ->when($maxPrice !== null, fn ($q) => $q->where('price', '<=', $maxPrice))
            ->when($onSale, fn ($q) => $q->whereColumn('compare_at_price', '>', 'price'))
            ->when($inStockOnly, fn ($q) => $q->whereHas(
                'variants',
                fn ($vq) => $vq->where('is_active', true)->where('stock_status', '!=', 'out_of_stock')
            ))
            ->when($sort === 'price_asc', fn ($q) => $q->orderBy('price'))
            ->when($sort === 'price_desc', fn ($q) => $q->orderByDesc('price'))
            ->when($sort === 'name_asc', fn ($q) => $q->orderBy('title'))
            ->when($sort === 'newest', fn ($q) => $q->latest())
            ->when($sort === 'trending', fn ($q) => $this->orderByTrending($q))
            ->paginate(20)
            ->withQueryString();

        $searchTerm = $request->filled('q') ? $request->string('q')->trim()->toString() : null;
        $correctedTerm = null;
        $products = $findProducts($searchTerm);

        if ($searchTerm !== null) {
            // Logged before any spelling correction, so demand reports still
            // show what shoppers typed and that it found nothing.
            if (! $this->bots->isBot($request)) {
                AnalyticsDemandLog::create([
                    'event_type' => 'search',
                    'search_term' => $request->string('q')->toString(),
                    'results_count' => $products->total(),
                    'session_id' => $this->attribution->sessionId($request),
                ]);
            }

            $this->tracker->track($request, 'search');

            if ($products->total() === 0 && $correction = $this->spelling->correct($searchTerm)) {
                $correctedProducts = $findProducts($correction);

                if ($correctedProducts->total() > 0) {
                    $products = $correctedProducts;
                    $correctedTerm = $correction;
                }
            }
        }

        $allCategories = Category::where('is_active', true)->orderBy('sort_order')->get();
        $subcategories = $category
            ? $category->subcategories()->where('is_active', true)->orderBy('sort_order')->get()
            : collect();

        return view('store.products', compact(
            'products', 'category', 'subcategory', 'allCategories', 'subcategories',
            'sort', 'minPrice', 'maxPrice', 'inStockOnly', 'onSale', 'correctedTerm'
        ));
    }

    /**
     * Best sellers of the last TRENDING_WINDOW_DAYS days first (by units sold),
     * then everything else newest first, so the page is never empty while
     * there are few orders.
     *
     * @param  Builder<Product>  $query
     */
    private function orderByTrending(Builder $query): void
    {
        $unitsSold = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereIn('orders.status', self::SOLD_ORDER_STATUSES)
            ->where('orders.created_at', '>=', now()->subDays(self::TRENDING_WINDOW_DAYS))
            ->groupBy('product_variants.product_id')
            ->selectRaw('product_variants.product_id as trending_product_id, SUM(order_items.quantity) as units_sold');

        $query->leftJoinSub($unitsSold, 'trending_sales', 'trending_sales.trending_product_id', '=', 'products.id')
            ->select('products.*')
            ->orderByRaw('COALESCE(trending_sales.units_sold, 0) DESC')
            ->orderByDesc('products.created_at')
            ->orderByDesc('products.id');
    }

    /**
     * Products and categories for the header search dropdown, matched the same way as the
     * full results page. Not logged as demand: it runs on every keystroke,
     * so half-typed words would drown out the real searches.
     */
    public function suggestions(Request $request, CategorySuggester $categories): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $term = $validated['q'];

        $correctedTerm = null;
        $products = $this->suggestedProducts($term);

        if ($products->isEmpty() && $correction = $this->spelling->correct($term)) {
            $products = $this->suggestedProducts($correction);
            $correctedTerm = $products->isEmpty() ? null : $correction;
        }

        return response()->json([
            'corrected_term' => $correctedTerm,
            'categories' => $categories->suggest($correctedTerm ?? $term, $products),
            'products' => $products->map(fn (Product $product) => [
                'title' => $product->title,
                'price' => '$'.number_format($product->price, 2),
                'image' => $product->images[0] ?? null,
                'url' => route('products.show', $product),
            ]),
        ]);
    }

    /**
     * @return Collection<int, Product>
     */
    private function suggestedProducts(string $term): Collection
    {
        return Product::query()
            ->where('is_active', true)
            ->where('is_customizable', false)
            ->matchingSearch($term)
            ->orderBySearchRelevance($term)
            ->latest()
            ->limit(self::SUGGESTION_LIMIT)
            ->get(['id', 'category_id', 'slug', 'title', 'price', 'images']);
    }

    public function show(Request $request, Product $product): View|RedirectResponse
    {
        if (! $product->is_active) {
            return redirect()->route('home');
        }

        if ($product->is_customizable) {
            return redirect()->route('custom-prints.show', $product);
        }

        if ($redirect = $product->redirectFromOldSlug($request, 'products.show')) {
            return $redirect;
        }

        $product->load([
            'variants' => fn ($q) => $q->where('is_active', true),
            'category',
            'reviews' => fn ($q) => $q->with('user')->latest(),
        ]);

        $related = Product::with('variants')
            ->where('is_active', true)
            ->where('is_customizable', false)
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->limit(4)
            ->get();

        if (! $this->bots->isBot($request)) {
            AnalyticsDemandLog::create([
                'event_type' => 'view_item',
                'product_id' => $product->id,
                'session_id' => $this->attribution->sessionId($request),
            ]);
        }

        $this->tracker->track($request, 'view_item', ['product_id' => $product->id]);
        $this->ga4Events->viewItem($product);

        return view('store.product-detail', compact('product', 'related'));
    }
}
