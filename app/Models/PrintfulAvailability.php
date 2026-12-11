<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a Printful catalog product ships, as last reported by Printful.
 * Printful's catalog list leaves this out, so it is saved here for the
 * research grid's badges and "US only" filter. Checkout does not rely on
 * it — see PrintfulService::usAvailability().
 */
#[Fillable(['vendor_external_id', 'us_variants', 'total_variants', 'regions', 'checked_at'])]
class PrintfulAvailability extends Model
{
    protected function casts(): array
    {
        return [
            'us_variants' => 'integer',
            'total_variants' => 'integer',
            'regions' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<PrintfulAvailability>  $query
     */
    public function scopeNotShippedToUs(Builder $query): void
    {
        $query->where('total_variants', '>', 0)->where('us_variants', 0);
    }

    /**
     * What the research grid shows for a product; null means not checked yet.
     *
     * @return array{status: string, label: string, title: string}
     */
    public static function badgeFor(?self $availability): array
    {
        if (! $availability || $availability->total_variants === 0) {
            return ['status' => 'unknown', 'label' => 'US shipping unknown', 'title' => 'Not checked with Printful yet'];
        }

        [$status, $label] = match (true) {
            $availability->us_variants === 0 => ['none', 'Not for US'],
            $availability->us_variants < $availability->total_variants => ['partial', "US: {$availability->us_variants} of {$availability->total_variants} variants"],
            default => ['full', 'Ships to US'],
        };

        return [
            'status' => $status,
            'label' => $label,
            'title' => $availability->regions === [] ? 'Not available in any region' : 'Available in: '.implode(', ', $availability->regions),
        ];
    }
}
