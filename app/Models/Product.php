<?php

namespace App\Models;

use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

#[Fillable([
    'category_id', 'subcategory_id', 'vendor_product_candidate_id', 'source_vendor', 'source_url',
    'title', 'slug', 'description', 'short_description', 'highlights', 'story_sections', 'meta_title', 'meta_description', 'price', 'compare_at_price', 'images', 'video_path', 'is_active',
    'is_customizable', 'auto_deactivated_reason', 'auto_deactivated_at', 'stock_checked_at', 'stock_attempted_at',
    'stock_check_error', 'source_missing_since',
])]
class Product extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'images' => 'array',
            'highlights' => 'array',
            'story_sections' => 'array',
            'is_active' => 'boolean',
            'is_customizable' => 'boolean',
            'auto_deactivated_at' => 'datetime',
            'stock_checked_at' => 'datetime',
            'stock_attempted_at' => 'datetime',
            'source_missing_since' => 'datetime',
        ];
    }

    /**
     * Putting a product back on sale, from anywhere, settles whatever the
     * stock check took it down for.
     */
    protected static function booted(): void
    {
        static::updating(function (Product $product) {
            if ($product->isDirty('is_active') && $product->is_active) {
                $product->auto_deactivated_reason = null;
                $product->auto_deactivated_at = null;
            }
        });

        static::updated(function (Product $product) {
            if ($product->wasChanged('slug')) {
                // Going back to an earlier slug makes it live again.
                $product->slugRedirects()->where('slug', $product->slug)->delete();
                $product->slugRedirects()->create(['slug' => $product->getOriginal('slug')]);
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Falls back to a slug the product used to have, so old links and
     * already-open forms keep working after a rename. Public pages then
     * redirect to the current URL — see redirectFromOldSlug().
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return parent::resolveRouteBinding($value, $field)
            ?? (in_array($field, [null, 'slug'], true) ? ProductSlugRedirect::where('slug', $value)->first()?->product : null);
    }

    /**
     * A permanent redirect when the request came in on an old slug, keeping
     * the query string so campaign tags survive.
     */
    public function redirectFromOldSlug(Request $request, string $routeName): ?RedirectResponse
    {
        if ($request->route()->originalParameter('product') === $this->slug) {
            return null;
        }

        return redirect()->route($routeName, ['product' => $this] + $request->query(), 301);
    }

    /**
     * Whether a slug is in use, or still redirects to another product.
     */
    public static function isSlugTaken(string $slug, ?Product $except = null): bool
    {
        return static::where('slug', $slug)->when($except, fn (Builder $query) => $query->whereKeyNot($except->id))->exists()
            || ProductSlugRedirect::where('slug', $slug)->when($except, fn (Builder $query) => $query->where('product_id', '!=', $except->id))->exists();
    }

    /**
     * Store search: every word must appear, in any order, in the product
     * title or the name of the category or subcategory it's in. Singular
     * and plural forms count as the same word.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeMatchingSearch(Builder $query, string $term): void
    {
        foreach (SearchTerm::words($term) as $word) {
            $patterns = SearchTerm::patterns($word);

            $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $tq) => SearchTerm::whereLikeAny($tq, 'title', $patterns))
                ->orWhereHas('category', fn (Builder $cq) => SearchTerm::whereLikeAny($cq, 'name', $patterns))
                ->orWhereHas('subcategory', fn (Builder $sq) => SearchTerm::whereLikeAny($sq, 'name', $patterns)));
        }
    }

    /**
     * Titles starting with the whole term first, then titles containing
     * every word, then products that needed their category to match.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeOrderBySearchRelevance(Builder $query, string $term): void
    {
        $patternsPerWord = array_map(SearchTerm::patterns(...), SearchTerm::words($term));
        $allInTitle = implode(' and ', array_map(
            fn (array $patterns) => '('.implode(' or ', array_fill(0, count($patterns), 'title like ?')).')',
            $patternsPerWord,
        ));

        $query->orderByRaw(
            "case when title like ? then 0 when {$allInTitle} then 1 else 2 end",
            [trim($term).'%', ...array_merge(...$patternsPerWord)],
        );
    }

    /**
     * @return HasMany<ProductSlugRedirect, $this>
     */
    public function slugRedirects(): HasMany
    {
        return $this->hasMany(ProductSlugRedirect::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Subcategory, $this>
     */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Subcategory::class);
    }

    /**
     * @return BelongsTo<VendorProductCandidate, $this>
     */
    public function vendorProductCandidate(): BelongsTo
    {
        return $this->belongsTo(VendorProductCandidate::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Its AliExpress listings, primary first.
     *
     * @return HasMany<ProductSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class)->orderBy('priority')->orderBy('id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function wishlistedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'wishlists');
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * The AI sourcing score this product was scored with during research,
     * when it was listed from a scored vendor candidate — read-only here;
     * re-scoring only ever happens from the vendor research page.
     *
     * @return HasOne<AiProductScore, $this>
     */
    public function aiScore(): HasOne
    {
        return $this->hasOne(AiProductScore::class);
    }

    /**
     * Shoppers can only buy a variant, so a product with no active one
     * can't be put on sale — e.g. a draft imported from the catalog
     * sheet before its variants were fetched from AliExpress.
     */
    public function hasActiveVariant(): bool
    {
        return $this->variants()->where('is_active', true)->exists();
    }

    public function hasStockInActiveVariant(): bool
    {
        return $this->variants()->where('is_active', true)->where('stock_status', '!=', 'out_of_stock')->exists();
    }

    /**
     * Taken off sale by the stock check, but fine again at the source —
     * waiting for an admin to activate it.
     */
    public function isReadyToReactivate(): bool
    {
        return ! $this->is_active
            && $this->auto_deactivated_reason !== null
            && $this->stock_check_error === null
            && $this->source_missing_since === null
            && $this->hasStockInActiveVariant();
    }

    /**
     * Query version of isReadyToReactivate().
     *
     * @param  Builder<Product>  $query
     */
    public function scopeReadyToReactivate(Builder $query): void
    {
        $query->where('is_active', false)
            ->whereNotNull('auto_deactivated_reason')
            ->whereNull('stock_check_error')
            ->whereNull('source_missing_since')
            ->whereHas('variants', fn (Builder $variant) => $variant->where('is_active', true)->where('stock_status', '!=', 'out_of_stock'));
    }

    /**
     * Active variants of a ready-made Printful product that have no print
     * file, so Printful would reject their orders. Customizable products
     * are exempt: their customers supply the design at add-to-cart.
     *
     * @return Collection<int, ProductVariant>
     */
    public function activeVariantsMissingDesign(): Collection
    {
        if ($this->source_vendor !== 'printful' || $this->is_customizable) {
            return collect();
        }

        return $this->variants()->where('is_active', true)->get()
            ->each(fn (ProductVariant $variant) => $variant->setRelation('product', $this))
            ->filter(fn (ProductVariant $variant) => $variant->needsPrintfulDesign())
            ->values();
    }

    /**
     * Whether at least one active variant can be sent to the US. Single
     * variants that can't are blocked at add-to-cart and checkout instead.
     */
    public function shipsToUs(): bool
    {
        return $this->source_vendor !== 'printful'
            || $this->variants()->where('is_active', true)->get()
                ->each(fn (ProductVariant $variant) => $variant->setRelation('product', $this))
                ->contains(fn (ProductVariant $variant) => $variant->shipsToUs());
    }

    public function isPurchasedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return OrderItem::whereHas('variant', fn ($q) => $q->where('product_id', $this->id))
            ->whereHas('order', fn ($q) => $q->where('user_id', $user->id)->whereIn('status', ['paid', 'refunded']))
            ->exists();
    }
}
