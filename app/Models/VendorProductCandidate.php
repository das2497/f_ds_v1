<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'vendor', 'vendor_external_id', 'raw_payload', 'design_data', 'title', 'base_cost',
    'preview_image_url', 'category_hint', 'variant_count', 'status',
    'selected_by', 'selected_at',
])]
class VendorProductCandidate extends Model
{
    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
            'design_data' => 'array',
            'base_cost' => 'decimal:2',
            'selected_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function selectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_by');
    }

    /**
     * The store products listed from this selection (normally one).
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * The store product to show for this selection — an active one if any.
     */
    public function listing(): ?Product
    {
        return $this->products->firstWhere('is_active', true) ?? $this->products->first();
    }

    /**
     * One of SelectedProductController::STAGES.
     */
    public function stage(): string
    {
        if ($listing = $this->listing()) {
            return $listing->is_active ? 'live' : 'draft';
        }

        return $this->status === 'listed' ? 'deleted' : 'pending';
    }
}
