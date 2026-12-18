<?php

namespace App\Models;

use App\Services\Vendor\PrintfulService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'product_id', 'sku', 'vendor_sku', 'product_source_id', 'option_label', 'image', 'color', 'size',
    'cost_price', 'price', 'weight_lb', 'design_data', 'stock_status', 'stock_quantity', 'is_active',
])]
class ProductVariant extends Model
{
    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'price' => 'decimal:2',
            'weight_lb' => 'decimal:2',
            'design_data' => 'array',
            'stock_quantity' => 'integer',
            'is_active' => 'boolean',
            'design_uncertain_since' => 'datetime',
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
     * The product listing this variant is currently ordered from.
     *
     * @return BelongsTo<ProductSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ProductSource::class, 'product_source_id');
    }

    /**
     * @return HasMany<ProductVariantSourceSku, $this>
     */
    public function sourceSkus(): HasMany
    {
        return $this->hasMany(ProductVariantSourceSku::class);
    }

    /**
     * The option label without the AliExpress importer's trailing note:
     * "paper cups / 10pcs" for "paper cups / 10pcs (Capacity: 10pcs)".
     */
    public function optionName(): string
    {
        return trim((string) preg_replace('/\s*\([^():]+:.*\)\s*$/u', '', (string) $this->option_label));
    }

    /**
     * Whatever follows the color in an imported "Color / Size" option label,
     * for a variant whose own size field was left blank — e.g. "10pcs" from
     * "paper cups / 10pcs (Capacity: 10pcs)". Null when the label has any
     * other shape, or names a warehouse ("Ships From") rather than a size.
     */
    public function sizeFromOptionLabel(): ?string
    {
        $prefix = mb_strtolower(trim((string) $this->color)).' / ';
        $name = $this->optionName();

        if ($prefix === ' / '
            || ! str_starts_with(mb_strtolower($name), $prefix)
            || preg_match('/\(\s*ship(s|ping)?\s*from/i', (string) $this->option_label)) {
            return null;
        }

        return trim(mb_substr($name, mb_strlen($prefix))) ?: null;
    }

    /**
     * True when at least one placement in the given design (or this
     * variant's own saved design) has an uploaded print file.
     *
     * @param  array<string, mixed>|null  $designData
     */
    public static function designHasPrintFile(?array $designData): bool
    {
        return collect($designData ?? [])->contains(fn ($placement) => is_array($placement) && filled($placement['print_file_url'] ?? null));
    }

    /**
     * Printful prints artwork onto a blank, and rejects any order line
     * without a print file ("Item can't be submitted without any print
     * files"). A Printful variant with no saved design can therefore only
     * be sold together with a customer's own design.
     */
    public function needsPrintfulDesign(): bool
    {
        return $this->product?->source_vendor === 'printful' && ! self::designHasPrintFile($this->design_data);
    }

    /**
     * Whether this variant can be fulfilled as ordered — with the
     * customer's own design if they made one, otherwise the saved one.
     *
     * @param  array<string, mixed>|null  $customerDesign
     */
    public function canBeFulfilledWith(?array $customerDesign): bool
    {
        return ! $this->needsPrintfulDesign() || self::designHasPrintFile($customerDesign);
    }

    /**
     * False only when Printful says it can't send this variant to the US —
     * the only country this store ships to.
     */
    public function shipsToUs(): bool
    {
        $candidate = $this->product?->source_vendor === 'printful' ? $this->product->vendorProductCandidate : null;

        if ($candidate?->vendor !== 'printful') {
            return true;
        }

        return app(PrintfulService::class)->usAvailability($candidate->vendor_external_id)[(string) $this->vendor_sku] ?? true;
    }
}
