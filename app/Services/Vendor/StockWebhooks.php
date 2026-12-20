<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Has vendors tell this site when a product's stock changes. CJ and Printful
 * are set up through their APIs; AliExpress only in its App Console, where
 * an admin enters callbackUrl() by hand.
 */
class StockWebhooks
{
    public const VENDORS = ['cj', 'printful'];

    private const TOKEN_SETTING = 'stock_webhooks.token';

    public function __construct(
        private readonly CJService $cj,
        private readonly PrintfulService $printful,
    ) {}

    /**
     * Part of the callback address, since Printful doesn't sign its
     * messages and AliExpress's signature isn't relied on. Null until the webhooks are first registered.
     */
    public static function token(): ?string
    {
        return AppSetting::get(self::TOKEN_SETTING) ?: null;
    }

    public static function callbackUrl(string $vendor): string
    {
        if (self::token() === null) {
            AppSetting::set(self::TOKEN_SETTING, Str::random(40));
        }

        return route('api.vendor-stock.webhook', ['vendor' => $vendor, 'token' => self::token()]);
    }

    /**
     * Safe to repeat, and has to be: CJ drops a product after 30 days and
     * closes the webhook after too many failed deliveries.
     *
     * @return int|null number of products watched, null if the vendor isn't set up
     */
    public function register(string $vendor, bool $replace = false): ?int
    {
        $service = $vendor === 'cj' ? $this->cj : $this->printful;

        if (! $service->configured()) {
            return null;
        }

        $url = self::callbackUrl($vendor);
        $externalIds = $this->watchedProducts($vendor)
            ->with('vendorProductCandidate')
            ->orderByDesc('is_active')
            ->get()
            ->map(fn (Product $product) => (string) $product->vendorProductCandidate->vendor_external_id)
            ->unique()
            ->values();

        if ($externalIds->isEmpty()) {
            return 0;
        }

        if ($vendor === 'cj') {
            $this->cj->registerStockWebhook($url);
            $externalIds->chunk(100)->each(fn (Collection $ids) => $this->cj->subscribeToProducts($ids->values()->all()));

            return $externalIds->count();
        }

        $current = $this->printful->webhookUrl();

        // Printful keeps one address per store, so this would cut off
        // whatever else is using it.
        if (! $replace && filled($current) && ! Str::startsWith($current, url('/'))) {
            throw VendorApiException::requestRejected('Printful', 'the store already sends webhooks to '.parse_url($current, PHP_URL_HOST).'; use --replace to take over');
        }

        $this->printful->registerStockWebhook($url, $externalIds->map(fn (string $id) => (int) $id)->all());

        return $externalIds->count();
    }

    /**
     * Products with this AliExpress listing, as their primary or a backup.
     * Listings are recorded by a product's first stock check.
     *
     * @return Builder<Product>
     */
    public function watchedAliExpressProducts(string $externalId): Builder
    {
        return $this->watched('aliexpress')
            ->whereHas('sources', fn (Builder $source) => $source->where('external_id', $externalId));
    }

    /**
     * Products on sale, or waiting to be available again.
     *
     * @return Builder<Product>
     */
    private function watched(string $vendor): Builder
    {
        return Product::where('source_vendor', $vendor)
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereNotNull('auto_deactivated_reason'));
    }

    /**
     * @param  list<string>|null  $externalIds
     * @return Builder<Product>
     */
    public function watchedProducts(string $vendor, ?array $externalIds = null): Builder
    {
        return $this->watched($vendor)
            ->whereHas('vendorProductCandidate', fn (Builder $candidate) => $candidate
                ->where('vendor', $vendor)
                ->where('vendor_external_id', '!=', '')
                ->when($externalIds !== null, fn (Builder $query) => $query->whereIn('vendor_external_id', $externalIds)));
    }
}
