<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A variant's SKU on one of its product's AliExpress listings, with the
 * cost and stock that listing last reported for it.
 */
#[Fillable(['product_variant_id', 'product_source_id', 'vendor_sku', 'cost_price', 'stock_quantity'])]
class ProductVariantSourceSku extends Model
{
    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'stock_quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * @return BelongsTo<ProductSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ProductSource::class, 'product_source_id');
    }
}
