<?php

namespace App\Services\Alerts;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

/**
 * Collects what the stock checks of one run found, so admins get a single
 * message about it instead of one per product. Whoever runs the checks
 * calls send() at the end.
 *
 * @phpstan-type Snapshot array{on_sale: bool, ready: bool, variants: Collection<int, ProductVariant>}
 */
#[Scoped]
class StockChanges
{
    public const DEFAULT_LOW_STOCK = 10;

    private const LOW_STOCK_SETTING = 'stock_monitor.low_stock_threshold';

    private const HEADINGS = [
        'deactivated' => '🔴 <b>Auto-deactivated</b>',
        'sold_out' => '❌ <b>Sold out</b>',
        'low' => '📦 <b>Low stock</b>',
        'restocked' => '✅ <b>Back in stock</b>',
        'ready' => '🔄 <b>Available again, activate it yourself</b>',
        'cost' => '💲 <b>Cost changed</b>',
    ];

    /** @var array<string, list<string>> */
    private array $changes = [];

    public function __construct(private readonly AdminAlerts $alerts) {}

    /**
     * Zero turns low stock alerts off.
     */
    public static function lowStockThreshold(): int
    {
        return AppSetting::getInt(self::LOW_STOCK_SETTING) ?? self::DEFAULT_LOW_STOCK;
    }

    public static function setLowStockThreshold(int $threshold): void
    {
        AppSetting::set(self::LOW_STOCK_SETTING, (string) $threshold);
    }

    /**
     * @return Snapshot
     */
    public function snapshot(Product $product): array
    {
        return [
            'on_sale' => (bool) $product->is_active,
            'ready' => $product->isReadyToReactivate(),
            'variants' => $product->variants()->where('is_active', true)->get()->keyBy('id'),
        ];
    }

    /**
     * Notes how a product differs from the snapshot taken before its check.
     * Products an admin keeps off sale are not reported.
     *
     * @param  Snapshot  $before
     */
    public function compare(Product $product, array $before): void
    {
        if (! $before['ready'] && $product->isReadyToReactivate()) {
            $this->changes['ready'][] = AdminAlerts::productLabel($product);
        }

        // One taken off sale just now is already listed as deactivated.
        if (! $before['on_sale'] || ! $product->is_active) {
            return;
        }

        $threshold = self::lowStockThreshold();

        foreach ($product->variants()->whereKey($before['variants']->keys())->get() as $variant) {
            $old = $before['variants'][$variant->id];
            $label = AdminAlerts::productLabel($product, $variant->optionName());
            $quantity = $variant->stock_quantity;
            $wasOut = $old->stock_status === 'out_of_stock';
            $isOut = $variant->stock_status === 'out_of_stock';

            if ($isOut && ! $wasOut) {
                $this->changes['sold_out'][] = $label;
            } elseif (! $isOut && $wasOut) {
                $this->changes['restocked'][] = $label.($quantity === null ? '' : ": {$quantity} left");
            } elseif (! $isOut && $quantity !== null && $quantity <= $threshold
                && ($old->stock_quantity === null || $old->stock_quantity > $threshold)) {
                $this->changes['low'][] = "{$label}: {$quantity} left";
            }

            if ($old->cost_price !== null && (float) $old->cost_price !== (float) $variant->cost_price) {
                $this->changes['cost'][] = $label.': $'.number_format((float) $old->cost_price, 2).' → $'.number_format((float) $variant->cost_price, 2);
            }
        }
    }

    public function deactivated(Product $product, string $reason): void
    {
        $this->changes['deactivated'][] = AdminAlerts::productLabel($product).': '.e($reason);
    }

    public function send(): void
    {
        $sections = [];

        foreach (self::HEADINGS as $type => $heading) {
            if (isset($this->changes[$type])) {
                $sections[$heading] = $this->changes[$type];
            }
        }

        $this->alerts->stockChanged($sections, silent: ! isset($this->changes['deactivated']));
        $this->changes = [];
    }
}
