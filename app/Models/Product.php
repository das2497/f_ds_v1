<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

#[Fillable([
    'category_id', 'subcategory_id', 'vendor_product_candidate_id', 'source_vendor', 'source_url',
    'title', 'slug', 'description', 'price', 'compare_at_price', 'images', 'video_path', 'is_active',
    'is_customizable',
])]
class Product extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'images' => 'array',
            'is_active' => 'boolean',
            'is_customizable' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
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
