<?php

namespace App\Services\Search;

use App\Models\Category;
use App\Models\Product;
use App\Models\Subcategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Categories for the header search dropdown.
 */
class CategorySuggester
{
    private const LIMIT = 4;

    /**
     * Categories and subcategories named like the term, then the categories
     * the suggested products are in, so there's a category to browse even
     * when only product titles match. Empty categories are left out.
     *
     * @param  Collection<int, Product>  $products
     * @return list<array{name: string, parent: ?string, icon: string, url: string}>
     */
    public function suggest(string $term, Collection $products): array
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->whereIn('id', $this->listedProducts()->select('category_id'))
            ->tap(fn (Builder $query) => SearchTerm::whereMatches($query, 'name', $term))
            ->orderBy('sort_order')
            ->limit(self::LIMIT)
            ->get();

        $subcategories = Subcategory::query()
            ->with('category')
            ->where('is_active', true)
            ->whereHas('category', fn (Builder $query) => $query->where('is_active', true))
            ->whereIn('id', $this->listedProducts()->whereNotNull('subcategory_id')->select('subcategory_id'))
            ->tap(fn (Builder $query) => SearchTerm::whereMatches($query, 'name', $term))
            ->orderBy('sort_order')
            ->limit(self::LIMIT)
            ->get();

        $productCategories = $products->loadMissing('category')
            ->map(fn (Product $product) => $product->category)
            ->filter(fn (?Category $category) => $category?->is_active);

        return collect()
            ->concat($categories->map($this->categoryEntry(...)))
            ->concat($subcategories->map($this->subcategoryEntry(...)))
            ->concat($productCategories->map($this->categoryEntry(...)))
            ->unique('url')
            ->take(self::LIMIT)
            ->values()
            ->all();
    }

    /**
     * @return Builder<Product>
     */
    private function listedProducts(): Builder
    {
        return Product::query()->where('is_active', true)->where('is_customizable', false);
    }

    /**
     * @return array{name: string, parent: ?string, icon: string, url: string}
     */
    private function categoryEntry(Category $category): array
    {
        return [
            'name' => $category->name,
            'parent' => null,
            'icon' => $category->icon ?: 'bi-grid',
            'url' => route('products.index', ['cat' => $category->slug]),
        ];
    }

    /**
     * @return array{name: string, parent: ?string, icon: string, url: string}
     */
    private function subcategoryEntry(Subcategory $subcategory): array
    {
        return [
            'name' => $subcategory->name,
            'parent' => $subcategory->category->name,
            'icon' => $subcategory->category->icon ?: 'bi-grid',
            'url' => route('products.index', ['cat' => $subcategory->category->slug, 'sub' => $subcategory->slug]),
        ];
    }
}
