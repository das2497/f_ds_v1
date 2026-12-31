<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\HomepageHeroPanel;
use App\Models\HomepageSection;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $featuredProducts = Product::with(['variants', 'category'])
            ->where('is_active', true)
            ->where('is_customizable', false)
            ->latest()
            ->limit(12)
            ->get();

        $homepageSections = HomepageSection::where('is_active', true)
            ->whereHas('items', fn ($q) => $q->where('is_active', true))
            ->with(['items' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        $heroPanels = HomepageHeroPanel::allSlots();

        $trendingCategories = $this->trendingCategories();

        return view('store.home', compact('heroPanels', 'featuredProducts', 'homepageSections', 'trendingCategories'));
    }

    /**
     * Active categories paired with the photo of their newest active product,
     * leaving out categories that have nothing to show yet.
     *
     * @return Collection<int, array{category: Category, image: string}>
     */
    private function trendingCategories(): Collection
    {
        return Category::where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(function (Category $category): ?array {
                $firstImage = Product::where('category_id', $category->id)
                    ->where('is_active', true)
                    ->whereNotNull('images')
                    ->latest()
                    ->first(['id', 'images'])
                    ?->images[0] ?? null;

                return $firstImage ? ['category' => $category, 'image' => $firstImage] : null;
            })
            ->filter()
            ->take(6)
            ->values();
    }
}
