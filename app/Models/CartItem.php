<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['cart_id', 'product_variant_id', 'quantity', 'design_data'])]
class CartItem extends Model
{
    protected function casts(): array
    {
        return [
            'design_data' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function unitPrice(): float
    {
        return (float) ($this->variant->price ?? $this->variant->product->price);
    }

    public function lineTotal(): float
    {
        return round($this->unitPrice() * $this->quantity, 2);
    }

    /**
     * The product's "compare at" price, but only when it is above what the
     * shopper actually pays for this line — otherwise there is no saving to show.
     */
    public function compareAtUnitPrice(): ?float
    {
        $compareAt = (float) ($this->variant->product->compare_at_price ?? 0);

        return $compareAt > $this->unitPrice() ? $compareAt : null;
    }

    public function lineSavings(): float
    {
        $compareAt = $this->compareAtUnitPrice();

        return $compareAt === null ? 0.0 : round(($compareAt - $this->unitPrice()) * $this->quantity, 2);
    }
}
