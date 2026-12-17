<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One AliExpress listing a product can be bought from. Priority 1 is the
 * primary; the others are backups each variant falls back to, in order,
 * when the listings before them can't supply it.
 */
#[Fillable(['product_id', 'vendor', 'url', 'external_id', 'priority', 'last_checked_at', 'last_error', 'unavailable_since'])]
class ProductSource extends Model
{
    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'last_checked_at' => 'datetime',
            'unavailable_since' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<ProductVariantSourceSku, $this>
     */
    public function variantSkus(): HasMany
    {
        return $this->hasMany(ProductVariantSourceSku::class);
    }

    /**
     * "Primary", "Backup 1", "Backup 2", … by position, not by the raw
     * priority number.
     */
    public function label(): string
    {
        $position = $this->product->sources->search(fn (ProductSource $source) => $source->is($this));

        return $position === 0 || $position === false ? 'Primary' : 'Backup '.$position;
    }
}
