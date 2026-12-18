<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Vendor\PrintfulService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * The "Custom Prints" shop tab: customer-customizable Printful products,
 * kept entirely separate from the regular /products catalog (see the
 * is_customizable exclusion in ProductController::index()). The product
 * page here embeds the design canvas instead of a plain "Add to Cart".
 */
class CustomPrintController extends Controller
{
    /**
     * Matches PrintfulService::DEFAULT_PLACEMENTS — used only when a
     * customizable product was somehow never linked to a Printful vendor
     * candidate, so the canvas still has a sane print area to work with.
     */
    private const FALLBACK_PLACEMENTS = [
        'front' => ['width' => 1800, 'height' => 2400, 'dpi' => 300],
    ];

    public function __construct(private readonly PrintfulService $printful) {}

    public function index(Request $request): View
    {
        $products = Product::query()
            ->with('variants')
            ->where('is_active', true)
            ->where('is_customizable', true)
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('store.custom-prints', compact('products'));
    }

    public function show(Request $request, Product $product): View|RedirectResponse
    {
        if (! $product->is_active || ! $product->is_customizable) {
            return redirect()->route('custom-prints.index');
        }

        if ($redirect = $product->redirectFromOldSlug($request, 'custom-prints.show')) {
            return $redirect;
        }

        $product->load(['variants' => fn ($q) => $q->where('is_active', true)]);

        return view('store.custom-print-detail', [
            'product' => $product,
            'placements' => $this->placementsFor($product),
            'mockup' => $this->mockupFor($product),
        ]);
    }

    /**
     * Printful's mockup templates, narrowed to this listing's variants and
     * keyed by our own variant ids, for the studio's live preview.
     *
     * @return array{templates: array<int, array<string, mixed>>, variants: array<int, array<string, int>>}
     */
    private function mockupFor(Product $product): array
    {
        $externalId = $product->vendorProductCandidate?->vendor_external_id;

        if (! $externalId) {
            return ['templates' => [], 'variants' => []];
        }

        $all = Cache::remember(
            "printful:mockup-templates:{$externalId}",
            now()->addDay(),
            fn () => $this->printful->getMockupTemplates($externalId),
        );

        $variants = [];
        foreach ($product->variants as $variant) {
            if (isset($all['variants'][(string) $variant->vendor_sku])) {
                $variants[$variant->id] = $all['variants'][(string) $variant->vendor_sku];
            }
        }

        $used = array_unique(array_merge([], ...array_map('array_values', array_values($variants))));

        return ['templates' => array_intersect_key($all['templates'], array_flip($used)), 'variants' => $variants];
    }

    /**
     * @return array<string, array{width: int, height: int, dpi: int}>
     */
    private function placementsFor(Product $product): array
    {
        $externalId = $product->vendorProductCandidate?->vendor_external_id;

        if (! $externalId) {
            return self::FALLBACK_PLACEMENTS;
        }

        // Cached rather than called live on every page view like the admin
        // edit page does — this is now a public, potentially high-traffic
        // page, and the print-area size for a given Printful catalog
        // product essentially never changes.
        return Cache::remember(
            "printful:printfile-template:v2:{$externalId}",
            now()->addDay(),
            fn () => $this->printful->getPrintfileTemplate($externalId),
        );
    }
}
