<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Http\Controllers\Admin\PricingSettingsController;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\ProductVariantSourceSku;
use App\Models\TaxRate;
use App\Rules\FullName;
use App\Services\Html\DescriptionSanitizer;
use App\Services\Images\ImageFingerprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Wraps the AliExpress Open Platform Dropshipping API
 * (openservice.aliexpress.com, "AE-Dropshipper" methods).
 *
 * Auth is OAuth "code for token": an admin clicks Connect on the gateway
 * settings page, signs in with the AliExpress buyer (dropshipper) account,
 * and AliExpress sends a one-time code to our callback, which is swapped
 * for an access + refresh token pair stored encrypted in app_settings.
 * The access token is refreshed automatically shortly before it expires;
 * once the refresh token itself expires, the admin has to Connect again.
 *
 * Orders are always created with `try_to_pay = false`: like CJ (payType 3),
 * this service never spends money on its own — each AliExpress order is
 * paid by hand on aliexpress.com.
 */
class AliExpressService
{
    private const SHIPS_FROM = '/ship(s|ping)?\s*from/i';

    private const GATEWAY = 'https://api-sg.aliexpress.com';

    private const TOKEN_SETTING = 'aliexpress.token';

    public function __construct(private readonly ImageFingerprint $fingerprint) {}

    public function credentialsConfigured(): bool
    {
        return filled($this->appKey()) && filled($this->appSecret());
    }

    /**
     * Ready for API calls: app credentials saved and an account connected
     * whose refresh window hasn't lapsed.
     */
    public function configured(): bool
    {
        $token = $this->storedToken();

        return $this->credentialsConfigured()
            && filled($token['access_token'] ?? null)
            && ! $this->refreshWindowExpired($token);
    }

    /**
     * What the gateway settings page shows about the connected account.
     *
     * @return array{account: ?string, access_expires_at: ?Carbon, refresh_expires_at: ?Carbon, expired: bool}|null
     */
    public function connectionStatus(): ?array
    {
        $token = $this->storedToken();

        if (blank($token['access_token'] ?? null)) {
            return null;
        }

        return [
            'account' => $token['user_nick'] ?? $token['account'] ?? null,
            'access_expires_at' => $this->millisToDate($token['expire_time'] ?? null),
            'refresh_expires_at' => $this->millisToDate($token['refresh_token_valid_time'] ?? null),
            'expired' => $this->refreshWindowExpired($token),
        ];
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return self::GATEWAY.'/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'force_auth' => 'true',
            'redirect_uri' => $redirectUri,
            'client_id' => $this->appKey(),
            'state' => $state,
        ]);
    }

    /**
     * Swaps the one-time authorization code (valid 30 minutes) for a
     * token pair and stores it.
     *
     * @return array<string, mixed>
     */
    public function connectWithCode(string $code): array
    {
        $token = $this->systemCall('/auth/token/create', ['code' => $code]);
        $this->storeToken($token);

        return $token;
    }

    public function disconnect(): void
    {
        AppSetting::where('key', self::TOKEN_SETTING)->delete();
        Cache::forget('app_setting:'.self::TOKEN_SETTING);
    }

    /**
     * Product details as the US storefront would buy it, with every SKU
     * flattened to the fields this app stores.
     *
     * @return array{product_id: string, title: ?string, on_sale: bool, skus: array<int, array{sku_id: string, sku_attr: string, price: ?float, stock: int, values: array<int, string>, image: ?string}>}
     */
    public function getProduct(string $productId): array
    {
        $product = $this->fetchProduct($productId);

        $skus = collect($this->listOf($product['ae_item_sku_info_dtos'] ?? null))
            ->filter(fn ($sku) => is_array($sku))
            ->map(function (array $sku) {
                $properties = collect($this->listOf($sku['ae_sku_property_dtos'] ?? null))->filter(fn ($property) => is_array($property));

                return [
                    'sku_id' => (string) ($sku['sku_id'] ?? $sku['id'] ?? ''),
                    'sku_attr' => (string) ($sku['sku_attr'] ?? $sku['id'] ?? ''),
                    'price' => $this->parsePrice($sku['offer_sale_price'] ?? null) ?? $this->parsePrice($sku['sku_price'] ?? null),
                    'stock' => (int) ($sku['sku_available_stock'] ?? 0),
                    'values' => $properties
                        ->map(fn ($property) => $property['property_value_definition_name'] ?? $property['sku_property_value'] ?? null)
                        ->filter(fn ($value) => filled($value))
                        ->map(fn ($value) => (string) $value)
                        ->values()
                        ->all(),
                    'properties' => $properties
                        ->map(fn ($property) => [
                            'name' => (string) ($property['sku_property_name'] ?? $property['sku_property_id'] ?? ''),
                            'value' => (string) ($property['sku_property_value'] ?? ''),
                            'label' => (string) (($property['property_value_definition_name'] ?? null) ?: ($property['sku_property_value'] ?? '')),
                        ])
                        ->values()
                        ->all(),
                    'image' => $properties->pluck('sku_image')->first(fn ($image) => filled($image)),
                ];
            })
            ->values()
            ->all();

        return [
            'product_id' => $productId,
            'title' => $product['ae_item_base_info_dto']['subject'] ?? null,
            'on_sale' => in_array(strtolower((string) ($product['ae_item_base_info_dto']['product_status_type'] ?? 'onselling')), ['', 'onselling'], true),
            'skus' => $skus,
        ];
    }

    /**
     * What the listing says about the item itself: its title, the
     * seller's description as plain text (blank when it's all pictures),
     * and the spec sheet and package details AliExpress holds.
     *
     * @return array{title: ?string, description: string, attributes: array<int, array{name: string, value: string}>, package: array<string, string>}
     */
    public function getListingDetails(string $productId): array
    {
        $product = $this->fetchProduct($productId);
        $info = $product['ae_item_base_info_dto'] ?? [];
        $package = $product['package_info_dto'] ?? [];

        return [
            'title' => $info['subject'] ?? null,
            'description' => DescriptionSanitizer::toPlainText(
                preg_replace('/<(script|style)\b.*?<\/\1>/is', '', (string) (($info['detail'] ?? null) ?: ($info['mobile_detail'] ?? '')))
            ),
            'attributes' => collect($this->listOf($product['ae_item_properties'] ?? null))
                ->filter(fn ($attribute) => is_array($attribute) && filled($attribute['attr_name'] ?? null) && filled($attribute['attr_value'] ?? null))
                ->map(fn (array $attribute) => [
                    'name' => (string) $attribute['attr_name'],
                    'value' => trim($attribute['attr_value'].' '.($attribute['attr_value_unit'] ?? '')),
                ])
                ->values()
                ->all(),
            'package' => collect([
                'gross_weight_kg' => $package['gross_weight'] ?? null,
                'length_cm' => $package['package_length'] ?? null,
                'width_cm' => $package['package_width'] ?? null,
                'height_cm' => $package['package_height'] ?? null,
            ])->filter(fn ($value) => filled($value))->map(fn ($value) => (string) $value)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchProduct(string $productId): array
    {
        $result = $this->call('aliexpress.ds.product.get', [
            'product_id' => $productId,
            'ship_to_country' => 'US',
            'target_currency' => 'USD',
            'target_language' => 'en',
        ]);

        $product = $result['result'] ?? null;

        if (! is_array($product)) {
            if (self::saysProductMissing($result['rsp_msg'] ?? null)) {
                throw VendorApiException::productMissing('AliExpress', $result['rsp_msg']);
            }

            throw VendorApiException::requestRejected('AliExpress', $result['rsp_msg'] ?? 'product not found', $result['rsp_code'] ?? null);
        }

        return $product;
    }

    /**
     * Includes "All SKU Unsaleable" (code 604): the listing is there, but
     * nothing on it can be bought. Like a delisted one, that is about the
     * product and not a sign that AliExpress is down.
     */
    private static function saysProductMissing(mixed $message): bool
    {
        return is_string($message)
            && preg_match('/(product|item).*(not found|not exist|does ?n.t exist|offline|off.?shelf|not on sale|removed|deleted)|all skus? unsaleable/i', $message) === 1;
    }

    /**
     * The AliExpress item ID behind one of our products: its primary
     * listing, or — for a product whose listings haven't been set up yet —
     * the import candidate's external ID or the /item/{id}.html source link.
     */
    public static function productIdFor(?Product $product): ?string
    {
        if (! $product) {
            return null;
        }

        $primary = $product->relationLoaded('sources') ? $product->sources->first() : $product->sources()->first();

        return $primary?->external_id ?? self::legacyProductIdFor($product);
    }

    /**
     * The item ID of the listing this variant is currently ordered from,
     * which is a backup one while the primary can't supply it.
     */
    public static function productIdForVariant(?ProductVariant $variant): ?string
    {
        if (! $variant) {
            return null;
        }

        return $variant->source?->external_id ?? self::productIdFor($variant->product);
    }

    /**
     * Every listing a variant could be ordered from, best first: its
     * synced SKU on each listing in priority order, plus its current link
     * if that isn't one of them.
     *
     * @return array<int, array{product_id: string, vendor_sku: string}>
     */
    public static function orderOptionsFor(?ProductVariant $variant): array
    {
        if (! $variant) {
            return [];
        }

        $options = $variant->sourceSkus()->with('source')->get()
            ->filter(fn (ProductVariantSourceSku $mapping) => $mapping->source !== null)
            ->sortBy(fn (ProductVariantSourceSku $mapping) => sprintf('%05d-%010d', $mapping->source->priority, $mapping->source->id))
            ->map(fn (ProductVariantSourceSku $mapping) => ['product_id' => (string) $mapping->source->external_id, 'vendor_sku' => (string) $mapping->vendor_sku])
            ->values();

        $current = ['product_id' => (string) self::productIdForVariant($variant), 'vendor_sku' => (string) $variant->vendor_sku];

        if ($current['product_id'] !== '' && $current['vendor_sku'] !== '' && ! $options->contains($current)) {
            $options->push($current);
        }

        return $options->all();
    }

    public static function externalIdFromUrl(?string $url): ?string
    {
        if (filled($url) && preg_match('~/item/(\d+)\.html~', (string) $url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private static function legacyProductIdFor(Product $product): ?string
    {
        $candidateId = $product->vendorProductCandidate?->vendor_external_id;

        if (filled($candidateId) && ctype_digit((string) $candidateId)) {
            return (string) $candidateId;
        }

        return self::externalIdFromUrl($product->source_url);
    }

    /**
     * The product's listings, primary first. A product imported before it
     * could have more than one gets its existing link set up as the
     * primary, with each linked variant's SKU carried over.
     *
     * @return Collection<int, ProductSource>
     */
    public function sourcesFor(Product $product): Collection
    {
        $sources = $product->sources()->get();
        $legacyId = $sources->isEmpty() ? self::legacyProductIdFor($product) : null;

        if ($legacyId !== null) {
            $primary = $product->sources()->create([
                'url' => self::externalIdFromUrl($product->source_url) === $legacyId ? $product->source_url : "https://www.aliexpress.com/item/{$legacyId}.html",
                'external_id' => $legacyId,
                'priority' => 1,
            ]);

            foreach ($product->variants()->get() as $variant) {
                if (blank($variant->vendor_sku)) {
                    continue;
                }

                $variant->sourceSkus()->create([
                    'product_source_id' => $primary->id,
                    'vendor_sku' => $variant->vendor_sku,
                    'cost_price' => $variant->cost_price,
                    'stock_quantity' => $variant->stock_quantity ?? 0,
                ]);

                if ($variant->product_source_id === null) {
                    $variant->update(['product_source_id' => $primary->id]);
                }
            }

            $sources = $product->sources()->get();
        }

        $sources->each->setRelation('product', $product);
        $product->setRelation('sources', $sources);

        return $sources;
    }

    /**
     * Links each of the product's variants to its SKU on each of the
     * product's AliExpress listings and refreshes cost and stock from them.
     * A variant is matched when its color, size or option label names every
     * distinguishing option of one AliExpress SKU (see matchSku()).
     *
     * Each variant is then ordered from the first listing, in priority
     * order, that has it in stock (or, with none, the first that has it at
     * all), so it falls back to a backup while the primary can't supply it
     * and returns to the primary once it can. Backups are only asked while
     * some active variant still has no stock — unless $checkAllSources,
     * which an admin's manual sync uses to see every listing's coverage.
     *
     * Each matched variant's selling price is reset to its new cost plus the
     * profit margin from Pricing Settings, and the product's base retail
     * price to its cheapest synced variant's price. A blank size is filled
     * from the SKU (see sizeFromOptions()). Shipping is not part of
     * it: checkout charges AliExpress's live freight quote separately.
     *
     * Throws only when no listing could be read: productMissing when every
     * one is delisted, otherwise the first other failure.
     *
     * @return array{matched: int, unmatched: array<int, string>, cost_changes: array<int, string>, price_changes: array<int, string>, shipping: array<int, string>, out_of_stock: array<int, string>, available: array<int, string>, sources: array<int, string>, switched: array<int, string>, uncertain: array<int, string>}
     */
    public function syncProductVariants(Product $product, bool $checkAllSources = false): array
    {
        $sources = $this->sourcesFor($product);

        if ($sources->isEmpty()) {
            throw new VendorApiException('This product has no AliExpress item link (…/item/{id}.html) to sync from.');
        }

        $variants = $product->variants()->get();
        $product->setRelation('variants', $variants);
        $knownSkus = ProductVariantSourceSku::whereIn('product_variant_id', $variants->modelKeys())->get();
        $marginPercent = PricingSettingsController::profitMarginPercent();
        $listings = [];
        $failures = [];
        $uncertainIds = [];
        $summary = [
            'matched' => 0,
            'unmatched' => [],
            'cost_changes' => [],
            'price_changes' => [],
            'shipping' => [],
            'out_of_stock' => [],
            'available' => [],
            'sources' => [],
            'switched' => [],
            'uncertain' => [],
        ];

        foreach ($sources as $source) {
            try {
                $listing = $this->getProduct($source->external_id);

                if (! $listing['on_sale'] || $listing['skus'] === []) {
                    throw VendorApiException::productMissing('AliExpress');
                }
            } catch (\Throwable $e) {
                $isMissing = $e instanceof VendorApiException && $e->productMissing;
                $source->update([
                    'last_checked_at' => now(),
                    'last_error' => Str::limit($e->getMessage(), 500),
                    'unavailable_since' => $isMissing ? ($source->unavailable_since ?? now()) : $source->unavailable_since,
                ]);
                $failures[$source->id] = $e;
                $summary['sources'][] = $source->label().': '.($isMissing ? 'not available on AliExpress' : 'check failed ('.$e->getMessage().')');

                continue;
            }

            $source->update(['last_checked_at' => now(), 'last_error' => null, 'unavailable_since' => null]);
            $matches = [];

            foreach ($variants as $variant) {
                $knownSku = $knownSkus->first(fn (ProductVariantSourceSku $mapping) => $mapping->product_variant_id === $variant->id && $mapping->product_source_id === $source->id)?->vendor_sku;
                $sku = $this->matchSku($variant, $knownSku, $listing['skus'], $variants->count(), $isUncertain);

                if ($isUncertain) {
                    $uncertainIds[] = $variant->id;
                    $summary['uncertain'][] = "{$variant->option_label} ({$source->label()})";
                }

                if ($sku === null) {
                    continue;
                }

                $matches[$variant->id] = $sku;
                ProductVariantSourceSku::updateOrCreate(
                    ['product_variant_id' => $variant->id, 'product_source_id' => $source->id],
                    ['vendor_sku' => $sku['sku_id'], 'cost_price' => $sku['price'], 'stock_quantity' => max(0, $sku['stock'])],
                );
            }

            $listings[$source->id] = ['source' => $source, 'skus' => $listing['skus'], 'matches' => $matches];
            $inStock = count(array_filter($matches, fn (array $sku) => $sku['stock'] > 0));
            $summary['sources'][] = $source->label().': '.count($matches).' of '.$variants->count().' variant(s) matched, '.$inStock.' in stock';

            $hasUncoveredVariant = $variants
                ->filter(fn (ProductVariant $variant) => $variant->is_active)
                ->contains(fn (ProductVariant $variant) => ! collect($listings)->contains(fn (array $found) => ($found['matches'][$variant->id]['stock'] ?? 0) > 0));

            if (! $checkAllSources && ! $hasUncoveredVariant) {
                break;
            }
        }

        if ($listings === []) {
            $missing = collect($failures)->filter(fn (\Throwable $e) => $e instanceof VendorApiException && $e->productMissing);

            throw $missing->count() === count($failures) ? $missing->first() : collect($failures)->diffKeys($missing)->first();
        }

        $this->saveUncertainDesigns($variants, $uncertainIds, checkedEveryListing: count($listings) === $sources->count());

        $firstSkus = collect(reset($listings)['skus']);
        $distinguishing = $this->distinguishingOptionNames($firstSkus->all());
        $summary['available'] = $firstSkus->map(fn ($sku) => $this->optionLabel($sku, $distinguishing))->filter()->unique()->values()->all();

        foreach ($variants as $variant) {
            $choice = collect($listings)->first(fn (array $found) => ($found['matches'][$variant->id]['stock'] ?? 0) > 0)
                ?? collect($listings)->first(fn (array $found) => isset($found['matches'][$variant->id]));

            if ($choice === null) {
                $summary['unmatched'][] = $variant->option_label;
                $currentFailure = $failures[$variant->product_source_id] ?? null;

                // Its listing is gone and no other one carries it.
                if ($currentFailure instanceof VendorApiException && $currentFailure->productMissing) {
                    $variant->update(['stock_status' => 'out_of_stock', 'stock_quantity' => 0]);
                    $summary['out_of_stock'][] = $variant->option_label;
                }

                continue;
            }

            $source = $choice['source'];
            $sku = $choice['matches'][$variant->id];

            if ($variant->product_source_id !== null && $variant->product_source_id !== $source->id) {
                $summary['switched'][] = "{$variant->option_label} → {$source->label()}";
            }

            $updates = [
                'vendor_sku' => $sku['sku_id'],
                'product_source_id' => $source->id,
                'stock_status' => $sku['stock'] > 0 ? 'in_stock' : 'out_of_stock',
                'stock_quantity' => max(0, $sku['stock']),
            ];

            if ($sku['price'] !== null) {
                if ((float) $variant->cost_price !== $sku['price']) {
                    $summary['cost_changes'][] = "{$variant->option_label}: \$".number_format((float) $variant->cost_price, 2).' → $'.number_format($sku['price'], 2);
                }

                $updates['cost_price'] = $sku['price'];
                $updates['price'] = round($sku['price'] * (1 + $marginPercent / 100), 2);

                if ((float) $variant->price !== $updates['price']) {
                    $summary['price_changes'][] = "{$variant->option_label}: \$".number_format((float) $variant->price, 2).' → $'.number_format($updates['price'], 2);
                }
            }

            if (blank($variant->size) && filled($size = $this->sizeFromOptions($variant, $sku, $distinguishing))) {
                $updates['size'] = $size;
            }

            if ($sku['stock'] <= 0) {
                $summary['out_of_stock'][] = $variant->option_label;
            }

            $variant->update($updates);
            $summary['matched']++;

            $freight = $this->freightLookup($source->external_id, $sku['sku_id'], 1);
            $summary['shipping'][] = $freight['option']
                ? "{$variant->option_label}: standard \$".number_format($freight['option']['fee'], 2)." via {$freight['option']['code']}".($freight['option']['max_days'] ? " (up to {$freight['option']['max_days']} days)" : '')
                    .($freight['express'] && $freight['express']['code'] !== $freight['option']['code']
                        ? ', express $'.number_format($freight['express']['fee'], 2)." via {$freight['express']['code']}".($freight['express']['max_days'] ? " (up to {$freight['express']['max_days']} days)" : '')
                        : ', no faster option')
                : "{$variant->option_label}: no quote — {$freight['error']}";
        }

        $cheapestPrice = $variants->filter(fn ($variant) => filled($variant->vendor_sku) && $variant->price !== null)->min('price');

        if ($cheapestPrice !== null) {
            $product->update(['price' => $cheapestPrice]);
        }

        return $summary;
    }

    /**
     * Keeps the admin's "Check design" warnings current. One is only lifted
     * once every listing was checked, since a listing that was skipped or
     * unreachable may be the one that raised it.
     *
     * Written past the model events: the Google Sheet doesn't show this.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  array<int, int>  $uncertainIds
     */
    private function saveUncertainDesigns(Collection $variants, array $uncertainIds, bool $checkedEveryListing): void
    {
        ProductVariant::whereKey($uncertainIds)->whereNull('design_uncertain_since')->toBase()->update(['design_uncertain_since' => now()]);

        if ($checkedEveryListing) {
            ProductVariant::whereKey($variants->modelKeys())->whereKeyNot($uncertainIds)->whereNotNull('design_uncertain_since')->toBase()->update(['design_uncertain_since' => null]);
        }
    }

    /**
     * Only options that actually tell this product's SKUs apart are
     * matched on: one every SKU shares (a single "Color: Black") never
     * appears in our variant names, and "Ships From" is a warehouse
     * choice rather than a product option — SKUs that differ only by it
     * resolve to the cheapest one in stock.
     *
     * Each option matches on its standard value ("Small") or the seller's
     * custom name ("Small 50-80L"), exactly or with S/M/L style
     * abbreviations; failing that, on our value appearing as a whole word
     * of the custom name.
     *
     * When several designs carry the matched name, the variant's photo
     * decides (see pickDesign()). $isUncertain reports that it couldn't: an
     * existing link is then kept as it is, and a new one isn't guessed.
     *
     * @param  array<int, array<string, mixed>>  $skus
     * @return array<string, mixed>|null
     */
    private function matchSku(ProductVariant $variant, ?string $currentSkuId, array $skus, int $localVariantCount, ?bool &$isUncertain = null): ?array
    {
        $isUncertain = false;

        if ($skus === []) {
            return null;
        }

        $distinguishing = $this->distinguishingOptionNames($skus);
        $current = filled($currentSkuId) ? collect($skus)->firstWhere('sku_id', $currentSkuId) : null;

        if ($current !== null) {
            $sameName = array_values(array_filter($skus, fn ($sku) => $this->optionKey($sku, $distinguishing) === $this->optionKey($current, $distinguishing)));
            $design = $this->pickDesign($variant, $sameName, $isUncertain);

            return $design === null || in_array($current, $design, true) ? $current : $this->bestOffer($design);
        }

        if ($distinguishing === [] && $localVariantCount === 1) {
            $design = $this->pickDesign($variant, $skus, $isUncertain);

            return $design ? $this->bestOffer($design) : null;
        }

        $tokens = collect([$variant->color, $variant->size, $variant->option_label])
            ->filter(fn ($value) => filled($value))
            ->flatMap(fn ($value) => [(string) $value, ...preg_split('~\s*(?:\s/\s|,|\(|\))\s*~', (string) $value)])
            ->flatMap(fn ($value) => [$this->normalizeOption($value), $this->normalizeOption($value, foldSizes: false)])
            ->filter()
            ->unique()
            ->values()
            ->all();

        foreach ([false, true] as $loose) {
            $candidates = array_values(array_filter($skus, function ($sku) use ($distinguishing, $tokens, $loose) {
                $options = array_filter($sku['properties'], fn ($property) => in_array($property['name'], $distinguishing, true));

                if ($options === []) {
                    return false;
                }

                foreach ($options as $option) {
                    if (! $this->optionMatches($option, $tokens, $loose)) {
                        return false;
                    }
                }

                return true;
            }));

            $groups = collect($candidates)->groupBy(fn ($sku) => $this->optionKey($sku, $distinguishing));

            if ($groups->count() === 1) {
                $design = $this->pickDesign($variant, $groups->first()->all(), $isUncertain);

                return $design ? $this->bestOffer($design) : null;
            }

            if ($groups->count() > 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * Sellers often give several designs the same name ("paper cups" three
     * times), leaving only the photo to tell them apart. Of SKUs that share
     * a name, returns those of the design shown in the variant's photo:
     * more than one when they differ only by warehouse. Null, with
     * $isUncertain set, when the photos don't settle it.
     *
     * @param  array<int, array<string, mixed>>  $skus
     * @return array<int, array<string, mixed>>|null
     */
    private function pickDesign(ProductVariant $variant, array $skus, ?bool &$isUncertain): ?array
    {
        $designs = collect($skus)->groupBy(fn ($sku) => $this->designKey($sku));

        if ($designs->count() === 1) {
            return $skus;
        }

        $match = $this->fingerprint->match($variant->image, $designs->map(fn ($design) => $design->first()['image'])->all());
        $isUncertain = $match === null;

        return $isUncertain ? null : $designs[$match]->all();
    }

    /**
     * What a SKU is apart from its warehouse: its photo and every option's
     * standard value, which differ between designs even when the seller's
     * names for them don't.
     */
    private function designKey(array $sku): string
    {
        return collect($sku['properties'])
            ->reject(fn ($property) => preg_match(self::SHIPS_FROM, $property['name']))
            ->map(fn ($property) => $property['name'].'='.$this->normalizeOption($property['value']))
            ->sort()
            ->push('photo='.basename((string) parse_url((string) $sku['image'], PHP_URL_PATH)))
            ->implode('|');
    }

    /**
     * @param  array<int, array<string, mixed>>  $skus
     * @return array<int, string>
     */
    private function distinguishingOptionNames(array $skus): array
    {
        return collect($skus)
            ->flatMap(fn ($sku) => $sku['properties'])
            ->groupBy('name')
            ->filter(fn ($properties, $name) => ! preg_match(self::SHIPS_FROM, (string) $name)
                && $properties->map(fn ($property) => $this->normalizeOption($property['label']))->unique()->count() > 1)
            ->keys()
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    /**
     * @param  array<int, string>  $distinguishing
     */
    private function optionKey(array $sku, array $distinguishing): string
    {
        return collect($sku['properties'])
            ->filter(fn ($property) => in_array($property['name'], $distinguishing, true))
            ->map(fn ($property) => $property['name'].'='.$this->normalizeOption($property['label']))
            ->sort()
            ->implode('|');
    }

    /**
     * A human label for an AliExpress SKU's distinguishing options, e.g.
     * "Black / 20 inch".
     *
     * @param  array<int, string>  $distinguishing
     */
    private function optionLabel(array $sku, array $distinguishing): string
    {
        return collect($sku['properties'])
            ->filter(fn ($property) => in_array($property['name'], $distinguishing, true))
            ->pluck('label')
            ->implode(' / ');
    }

    /**
     * The SKU's one distinguishing option besides its color, whatever the
     * seller calls it ("Capacity", "Quantity", ...), so the storefront can
     * offer it as its own picker. Null when the variant has no color or the
     * SKU has more than one such option.
     *
     * @param  array<string, mixed>  $sku
     * @param  array<int, string>  $distinguishing
     */
    private function sizeFromOptions(ProductVariant $variant, array $sku, array $distinguishing): ?string
    {
        if (blank($variant->color)) {
            return null;
        }

        $options = collect($sku['properties'])->filter(fn ($property) => in_array($property['name'], $distinguishing, true));
        $others = $options->reject(fn ($property) => preg_match('/colou?r/i', $property['name'])
            || $this->normalizeOption($property['label']) === $this->normalizeOption($variant->color));

        return $others->count() === 1 && $others->count() < $options->count() ? $others->first()['label'] : null;
    }

    /**
     * @param  array{name: string, value: string, label: string}  $option
     * @param  array<int, string>  $tokens
     */
    private function optionMatches(array $option, array $tokens, bool $loose): bool
    {
        $names = array_values(array_unique(array_filter([
            $this->normalizeOption($option['value']),
            $this->normalizeOption($option['label']),
        ])));

        foreach ($names as $name) {
            if (in_array($name, $tokens, true)) {
                return true;
            }

            if ($loose) {
                foreach ($tokens as $token) {
                    if (mb_strlen($token) >= 2 && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($token, '/').'(?![\p{L}\p{N}])/u', $name)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $skus
     * @return array<string, mixed>
     */
    private function bestOffer(array $skus): array
    {
        usort($skus, fn ($a, $b) => [$b['stock'] > 0, $a['price'] ?? PHP_FLOAT_MAX] <=> [$a['stock'] > 0, $b['price'] ?? PHP_FLOAT_MAX]);

        return $skus[0];
    }

    /**
     * Lowercased, whitespace-collapsed, with clothing-size words folded to
     * their abbreviation so "Small" and "S" compare equal.
     */
    private function normalizeOption(?string $value, bool $foldSizes = true): string
    {
        $normalized = trim(preg_replace('/\s+/', ' ', mb_strtolower((string) $value)));

        if (! $foldSizes) {
            return $normalized;
        }

        return [
            'extra small' => 'xs', 'x-small' => 'xs', 'small' => 's', 'medium' => 'm', 'large' => 'l',
            'extra large' => 'xl', 'x-large' => 'xl', 'xx-large' => 'xxl', '2xl' => 'xxl', '3xl' => 'xxxl', 'xxx-large' => 'xxxl',
        ][$normalized] ?? $normalized;
    }

    /**
     * Live shipping cost for a set of AliExpress cart lines, via
     * aliexpress.ds.freight.query — one quote per line, summed, for both
     * speeds: standard is each line's cheapest delivery option (or the
     * shipping method set on the gateway settings page), express its
     * fastest. AliExpress bills shipping per seller order, so lines from
     * the same seller can end up a little cheaper than quoted, never dearer.
     *
     * The delivery-day ranges are for the slowest line, since the whole
     * order has arrived only once that one has.
     *
     * Null when any line can't be quoted (not connected, unsynced SKU,
     * not deliverable, API failure), so checkout falls back to its flat
     * rate rather than blocking the sale.
     *
     * @param  array<int, array{product_id: ?string, vendor_sku: ?string, quantity: int}>  $items
     * @return array{standard: float, express: float, standard_days: ?array{0: int, 1: int}, express_days: ?array{0: int, 1: int}}|null
     */
    public function quoteFreight(array $items, string $destinationCountryCode = 'US'): ?array
    {
        if ($items === []) {
            return null;
        }

        if (! $this->configured()) {
            Log::warning('AliExpress freight quote skipped: AliExpress is not connected (or the connection expired).');

            return null;
        }

        $standard = [];
        $express = [];

        foreach ($items as $item) {
            if (blank($item['product_id'] ?? null) || blank($item['vendor_sku'] ?? null)) {
                Log::warning('AliExpress freight quote skipped: a cart item has no AliExpress item ID or synced SKU.', ['product_id' => $item['product_id'] ?? null]);

                return null;
            }

            $lookup = $this->freightLookup((string) $item['product_id'], (string) $item['vendor_sku'], (int) $item['quantity'], $destinationCountryCode);

            if ($lookup['option'] === null) {
                return null;
            }

            $standard[] = $lookup['option'];
            $express[] = $lookup['express'] ?? $lookup['option'];
        }

        return [
            'standard' => round(array_sum(array_column($standard, 'fee')), 2),
            'express' => round(array_sum(array_column($express, 'fee')), 2),
            'standard_days' => $this->deliveryDays($standard),
            'express_days' => $this->deliveryDays($express),
        ];
    }

    /**
     * @param  array<int, array{min_days: ?int, max_days: ?int}>  $options
     * @return array{0: int, 1: int}|null
     */
    private function deliveryDays(array $options): ?array
    {
        $maxDays = array_filter(array_column($options, 'max_days'), fn ($days) => $days !== null);

        if (count($maxDays) !== count($options)) {
            return null;
        }

        $minDays = array_filter(array_column($options, 'min_days'), fn ($days) => $days !== null);
        $max = max($maxDays);

        return [min($minDays !== [] ? max($minDays) : $max, $max), $max];
    }

    /**
     * The delivery option used for one SKU and quantity — see
     * freightLookup() for how standard and express are chosen.
     *
     * @return array{code: string, fee: float, company: ?string, min_days: ?int, max_days: ?int}|null
     */
    private function deliveryOption(string $productId, string $skuId, int $quantity, string $countryCode, bool $express = false): ?array
    {
        $lookup = $this->freightLookup($productId, $skuId, $quantity, $countryCode);

        return $express ? ($lookup['express'] ?? $lookup['option']) : $lookup['option'];
    }

    /**
     * The chosen delivery option, or why there is none (AliExpress's own
     * message), so a failed quote can be explained instead of silently
     * falling back to the flat rate.
     *
     * `option` is the standard choice: the shipping method set on the
     * gateway settings page when there is one, otherwise the cheapest
     * (fastest of equally cheap). `express` is the fastest by maximum
     * delivery days (cheapest of equally fast). Cached for a few hours so
     * checkout and the later order placement agree, and so repeated
     * checkout page loads don't each call AliExpress.
     *
     * @return array{option: array{code: string, fee: float, company: ?string, min_days: ?int, max_days: ?int}|null, express: array{code: string, fee: float, company: ?string, min_days: ?int, max_days: ?int}|null, error: ?string}
     */
    public function freightLookup(string $productId, string $skuId, int $quantity, string $countryCode = 'US'): array
    {
        $preferredCode = $this->logisticsServiceName();
        $cacheKey = 'aliexpress_freight_v2:'.md5(json_encode([$productId, $skuId, $quantity, $countryCode, $preferredCode]));

        $cached = Cache::get($cacheKey);

        if (is_array($cached) && array_key_exists('express', $cached)) {
            return $cached;
        }

        try {
            $result = $this->call('aliexpress.ds.freight.query', [
                'queryDeliveryReq' => json_encode([
                    'quantity' => $quantity,
                    'shipToCountry' => $countryCode,
                    'productId' => $productId,
                    'selectedSkuId' => $skuId,
                    'language' => 'en_US',
                    'locale' => 'en_US',
                    'currency' => 'USD',
                ]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AliExpress freight quote failed', ['product_id' => $productId, 'sku_id' => $skuId, 'message' => $e->getMessage()]);

            // Not cached: a connection or auth problem should clear as soon
            // as it's fixed.
            return ['option' => null, 'express' => null, 'error' => $e->getMessage()];
        }

        $outcome = $result['result'] ?? [];
        $succeeded = filter_var($outcome['success'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $options = $succeeded
            ? collect($this->listOf($outcome['delivery_options'] ?? null))
                ->filter(fn ($option) => is_array($option) && filled($option['code'] ?? null))
                ->map(fn ($option) => [
                    'code' => (string) $option['code'],
                    'fee' => $this->shippingFee($option),
                    'company' => $option['company'] ?? null,
                    'min_days' => isset($option['min_delivery_days']) ? (int) $option['min_delivery_days'] : null,
                    'max_days' => isset($option['max_delivery_days']) ? (int) $option['max_delivery_days'] : null,
                ])
                ->filter(fn ($option) => $option['fee'] !== null)
            : collect();

        $chosen = filled($preferredCode)
            ? $options->firstWhere('code', $preferredCode)
            : $options->sortBy([['fee', 'asc'], [fn ($a, $b) => ($a['max_days'] ?? PHP_INT_MAX) <=> ($b['max_days'] ?? PHP_INT_MAX)]])->first();

        $error = match (true) {
            $chosen !== null => null,
            ! $succeeded => 'AliExpress: '.($outcome['msg'] ?? 'no delivery options').(isset($outcome['code']) ? " (code {$outcome['code']})" : ''),
            filled($preferredCode) && $options->isNotEmpty() => "Shipping method {$preferredCode} isn't offered for this item (offered: ".$options->pluck('code')->implode(', ').')',
            default => 'AliExpress returned no usable delivery options',
        };

        if ($error !== null) {
            Log::warning('AliExpress freight quote unavailable', ['product_id' => $productId, 'sku_id' => $skuId, 'message' => $error]);
        }

        $fastest = $options
            ->sortBy([[fn ($a, $b) => ($a['max_days'] ?? PHP_INT_MAX) <=> ($b['max_days'] ?? PHP_INT_MAX)], ['fee', 'asc']])
            ->first();

        $lookup = ['option' => $chosen, 'express' => $chosen ? $fastest : null, 'error' => $error];

        // A failed lookup is remembered briefly too, so an undeliverable
        // item doesn't cost an API call on every checkout page load.
        Cache::put($cacheKey, $lookup, $chosen ? now()->addHours(6) : now()->addMinutes(10));

        return $lookup;
    }

    /**
     * AliExpress's documented free-shipping rule; a threshold-based free
     * shipping offer is treated as paid, since whether it applies depends
     * on AliExpress's own order total. Despite its name, shipping_fee_cent
     * is in currency units ("172.71" = $172.71).
     *
     * @param  array<string, mixed>  $option
     */
    private function shippingFee(array $option): ?float
    {
        if (filter_var($option['free_shipping'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return 0.0;
        }

        if (filter_var($option['mayHavePFS'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && is_numeric($option['free_shipping_threshold'] ?? null)
            && (float) $option['free_shipping_threshold'] == 0.0) {
            return 0.0;
        }

        if (is_numeric($option['shipping_fee_cent'] ?? null)) {
            return round((float) $option['shipping_fee_cent'], 2);
        }

        if (preg_match('/(\d+(?:\.\d+)?)/', str_replace(',', '', (string) ($option['shipping_fee_format'] ?? '')), $matches)) {
            return round((float) $matches[1], 2);
        }

        return null;
    }

    /**
     * There's no lookup of a DS order by our own reference — instead every
     * order carries it as `out_order_id`, which AliExpress uses to refuse a
     * duplicate placement (REPEATED_ORDER_ERROR) for 24 hours.
     *
     * @return array<string, mixed>|null
     */
    public function findOrderByExternalId(string $internalReference): ?array
    {
        return null;
    }

    /**
     * Places the order unpaid (`try_to_pay = false`). Each item's stored
     * vendor_sku is the AliExpress sku_id; it's resolved to the sku_attr
     * the order call needs from a fresh product lookup, which also catches
     * a SKU that has since sold out or been removed before anything is
     * placed.
     *
     * An item with `options` (see orderOptionsFor()) is ordered from the
     * first listing that still has enough of it, so a SKU that sold out on
     * the primary since the last stock check goes to a backup instead. The
     * listing each item was ordered from is returned in `sources`.
     *
     * AliExpress splits one request into one order per seller, so the
     * returned `id` is every created order ID, comma-separated.
     *
     * @param  array<int, array{vendor_sku: ?string, quantity: int, product_id?: ?string, label?: ?string, options?: array<int, array{product_id: string, vendor_sku: string}>}>  $items
     * @param  array{name: string, address1: string, address2: ?string, city: string, state_code: string, zip: ?string, country_code: string, phone?: ?string, shipping_method?: ?string}  $shippingAddress
     * @return array{id: string, order_ids: array<int, string>, sources: array<string, string>}
     */
    public function createOrder(string $internalReference, array $items, array $shippingAddress): array
    {
        $isExpress = ($shippingAddress['shipping_method'] ?? 'standard') === 'express';
        $products = [];
        $productItems = [];
        $sourcesUsed = [];

        foreach ($items as $item) {
            $label = $item['label'] ?? $item['vendor_sku'] ?? 'item';
            $options = array_values(array_filter(
                $item['options'] ?? [],
                fn (array $option) => filled($option['product_id'] ?? null) && filled($option['vendor_sku'] ?? null),
            ));

            if ($options === []) {
                if (blank($item['product_id'] ?? null)) {
                    throw new VendorApiException("\"{$label}\" has no AliExpress item ID — check the product's AliExpress source link.");
                }

                if (blank($item['vendor_sku'] ?? null)) {
                    throw new VendorApiException("\"{$label}\" isn't linked to an AliExpress SKU yet — open the product and click \"Sync from AliExpress API\", then Force Retry.");
                }

                $options = [['product_id' => (string) $item['product_id'], 'vendor_sku' => (string) $item['vendor_sku']]];
            }

            $sku = null;
            $productId = null;
            $firstProblem = null;

            foreach ($options as $option) {
                try {
                    $products[$option['product_id']] ??= $this->getProduct($option['product_id']);
                    $found = collect($products[$option['product_id']]['skus'])->firstWhere('sku_id', $option['vendor_sku']);

                    if ($found === null) {
                        throw new VendorApiException("\"{$label}\" no longer exists on AliExpress (SKU {$option['vendor_sku']}). Re-sync the product or refund/substitute this item.");
                    }

                    if ($found['stock'] < $item['quantity']) {
                        throw new VendorApiException("\"{$label}\" has only {$found['stock']} left on AliExpress (needs {$item['quantity']}).");
                    }
                } catch (\Throwable $e) {
                    $firstProblem ??= $e;

                    continue;
                }

                $sku = $found;
                $productId = $option['product_id'];
                break;
            }

            if ($sku === null) {
                throw count($options) > 1
                    ? new VendorApiException($firstProblem->getMessage().' No backup listing has enough either.', previous: $firstProblem)
                    : $firstProblem;
            }

            $sourcesUsed[$label] = "item {$productId}, SKU {$sku['sku_id']}".($productId !== $options[0]['product_id'] ? ' (backup listing)' : '');

            $productItems[] = array_filter([
                'product_id' => (int) $productId,
                'product_count' => $item['quantity'],
                'sku_attr' => $sku['sku_attr'],
                // The same delivery option checkout quoted the customer for
                // (cached): the fastest one for an express order, otherwise
                // the configured method or the cheapest. Only a method
                // AliExpress offers for this item is sent; with none, the
                // field is left out and AliExpress picks its default.
                'logistics_service_name' => $this->deliveryOption($productId, (string) $item['vendor_sku'], $item['quantity'], $shippingAddress['country_code'], express: $isExpress)['code'] ?? null,
            ], fn ($value) => $value !== null);
        }

        $nameProblem = FullName::problem((string) $shippingAddress['name']);

        if ($nameProblem !== null) {
            throw new VendorApiException("AliExpress won't accept the recipient name \"{$shippingAddress['name']}\": {$nameProblem} Edit the customer's name on this order, then Force Retry.");
        }

        $phoneDigits = preg_replace('/\D+/', '', (string) ($shippingAddress['phone'] ?? ''));

        if ($shippingAddress['country_code'] === 'US' && strlen($phoneDigits) === 11 && str_starts_with($phoneDigits, '1')) {
            $phoneDigits = substr($phoneDigits, 1);
        }

        $result = $this->call('aliexpress.ds.order.create', [
            'ds_extend_request' => json_encode([
                'payment' => ['try_to_pay' => 'false', 'pay_currency' => 'USD'],
            ]),
            'param_place_order_request4_open_api_d_t_o' => json_encode([
                'out_order_id' => $internalReference,
                'logistics_address' => array_filter([
                    'full_name' => $shippingAddress['name'],
                    'contact_person' => $shippingAddress['name'],
                    'address' => $shippingAddress['address1'],
                    'address2' => $shippingAddress['address2'] ?? null,
                    'city' => $shippingAddress['city'],
                    'province' => $this->provinceName($shippingAddress['state_code'], $shippingAddress['country_code']),
                    'zip' => $shippingAddress['zip'] ?? null,
                    'country' => $shippingAddress['country_code'],
                    'mobile_no' => $phoneDigits !== '' ? $phoneDigits : null,
                    'phone_country' => $phoneDigits !== '' && $shippingAddress['country_code'] === 'US' ? '+1' : null,
                    'locale' => 'en_US',
                ], fn ($value) => filled($value)),
                'product_items' => $productItems,
            ]),
        ]);

        $outcome = $result['result'] ?? [];
        $orderIds = collect($this->listOf($outcome['order_list'] ?? null))->map(fn ($id) => (string) $id)->filter()->values()->all();

        if (! filter_var($outcome['is_success'] ?? false, FILTER_VALIDATE_BOOLEAN) || $orderIds === []) {
            $code = $outcome['error_code'] ?? null;

            if ($code === 'REPEATED_ORDER_ERROR') {
                throw new VendorApiException("AliExpress already has an order for {$internalReference} — find it under My Orders on aliexpress.com and enter its tracking by hand instead of retrying.");
            }

            throw VendorApiException::requestRejected('AliExpress', $outcome['error_msg'] ?? 'order was not created', $code);
        }

        return ['id' => implode(',', $orderIds), 'order_ids' => $orderIds, 'sources' => $sourcesUsed];
    }

    /**
     * Status + tracking via aliexpress.trade.ds.order.get, for every order
     * ID one submission was split into. Null when AliExpress can't be
     * reached or knows none of them.
     *
     * @return array{vendor_status: ?string, packages: list<array{external_order_id: ?string, tracking_number: string, carrier: ?string, tracking_url: ?string, product_ids: list<string>}>}|null
     */
    public function getTracking(string $internalReference, ?string $externalOrderId = null): ?array
    {
        $orderIds = array_values(array_filter(array_map('trim', explode(',', (string) $externalOrderId))));

        if ($orderIds === []) {
            return null;
        }

        $statuses = [];
        $packages = [];
        $hasUnreadOrder = false;

        foreach ($orderIds as $orderId) {
            try {
                $result = $this->call('aliexpress.trade.ds.order.get', [
                    'single_order_query' => json_encode(['order_id' => $orderId]),
                ]);
            } catch (\Throwable) {
                $hasUnreadOrder = true;

                continue;
            }

            $order = $result['result'] ?? null;

            if (! is_array($order)) {
                $hasUnreadOrder = true;

                continue;
            }

            $statuses[] = $order['order_status'] ?? null;

            $logistics = collect($this->listOf($order['logistics_info_list'] ?? null))
                ->filter(fn ($info) => filled($info['logistics_no'] ?? null))
                ->unique('logistics_no');

            // An order sent in several packages doesn't say what is in which.
            $productIds = $logistics->count() === 1
                ? collect($this->listOf($order['child_order_list'] ?? null))->pluck('product_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all()
                : [];

            foreach ($logistics as $info) {
                $packages[] = [
                    'external_order_id' => $orderId,
                    'tracking_number' => trim((string) $info['logistics_no']),
                    'carrier' => filled($info['logistics_service'] ?? null) ? (string) $info['logistics_service'] : null,
                    'tracking_url' => null,
                    'product_ids' => $productIds,
                ];
            }
        }

        if ($statuses === []) {
            return null;
        }

        // Every split order has to be finished for the whole submission to
        // count as finished; otherwise report the first still open.
        $statuses = array_values(array_unique(array_filter($statuses)));
        $status = collect($statuses)->first(fn ($status) => $status !== 'FINISH') ?? $statuses[0] ?? null;

        return [
            // A finished order is never checked again, so don't call it that
            // while one of its parts couldn't be read.
            'vendor_status' => $status === 'FINISH' && $hasUnreadOrder ? null : $status,
            'packages' => $packages,
        ];
    }

    private function appKey(): ?string
    {
        return AppSetting::get('aliexpress.app_key') ?: config('services.aliexpress.app_key');
    }

    private function appSecret(): ?string
    {
        return AppSetting::get('aliexpress.app_secret') ?: config('services.aliexpress.app_secret');
    }

    private function logisticsServiceName(): ?string
    {
        return AppSetting::get('aliexpress.logistics_service_name') ?: config('services.aliexpress.logistics_service_name') ?: null;
    }

    /**
     * AliExpress validates US addresses against full state names
     * ("New Jersey"), while checkout stores the two-letter code.
     */
    private function provinceName(string $stateCode, string $countryCode): string
    {
        if ($countryCode !== 'US') {
            return $stateCode;
        }

        return TaxRate::where('state_code', strtoupper($stateCode))->value('state_name') ?? $stateCode;
    }

    /**
     * A business ("sync") API call, signed with HMAC-SHA256 over the
     * sorted parameters, unwrapped to its `{method}_response` body.
     *
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     */
    private function call(string $method, array $params): array
    {
        if (! $this->credentialsConfigured()) {
            throw VendorApiException::notConfigured('AliExpress');
        }

        $params = array_merge($params, [
            'method' => $method,
            'app_key' => $this->appKey(),
            'access_token' => $this->accessToken(),
            'timestamp' => (string) now()->getTimestampMs(),
            'sign_method' => 'sha256',
        ]);
        $params['sign'] = $this->sign($params);

        $json = Http::asForm()->timeout(20)->post(self::GATEWAY.'/sync', $params)->throw()->json() ?? [];

        if (isset($json['error_response'])) {
            $error = $json['error_response'];

            $code = (string) ($error['sub_code'] ?? $error['code'] ?? '');
            $message = $error['sub_msg'] ?? $error['msg'] ?? 'unknown error';

            if (self::saysProductMissing($message)) {
                throw VendorApiException::productMissing('AliExpress', $message);
            }

            $exception = VendorApiException::requestRejected('AliExpress', $message, $code !== '' ? $code : null);
            // Token, signature, permission and call-limit errors.
            $exception->sourceWide = preg_match('/token|sign|permission|limit|app.?key|session|^isp\./i', $code) === 1;

            throw $exception;
        }

        $body = $json[str_replace('.', '_', $method).'_response'] ?? null;

        if (! is_array($body)) {
            throw VendorApiException::requestRejected('AliExpress', $json['message'] ?? 'unexpected response', $json['code'] ?? null);
        }

        return $body;
    }

    /**
     * A system ("rest") API call — the token endpoints — whose signature
     * is prefixed with the API path and which needs no access token.
     *
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     */
    private function systemCall(string $path, array $params): array
    {
        if (! $this->credentialsConfigured()) {
            throw VendorApiException::notConfigured('AliExpress');
        }

        $params = array_merge($params, [
            'app_key' => $this->appKey(),
            'timestamp' => (string) now()->getTimestampMs(),
            'sign_method' => 'sha256',
        ]);
        $params['sign'] = $this->sign($params, $path);

        $json = Http::asForm()->timeout(20)->post(self::GATEWAY.'/rest'.$path, $params)->throw()->json() ?? [];

        if ((string) ($json['code'] ?? '0') !== '0' || blank($json['access_token'] ?? null)) {
            throw VendorApiException::requestRejected('AliExpress', $json['message'] ?? 'no access token returned', $json['code'] ?? null);
        }

        return $json;
    }

    /**
     * @param  array<string, scalar>  $params
     */
    private function sign(array $params, string $apiPath = ''): string
    {
        ksort($params, SORT_STRING);

        $payload = $apiPath;

        foreach ($params as $key => $value) {
            $payload .= $key.$value;
        }

        return strtoupper(hash_hmac('sha256', $payload, (string) $this->appSecret()));
    }

    /**
     * The stored access token, refreshed first when it's within 30 minutes
     * of expiring (AliExpress's own recommendation) and still refreshable.
     */
    private function accessToken(): string
    {
        $token = $this->storedToken();

        if (blank($token['access_token'] ?? null)) {
            throw VendorApiException::sourceUnavailable('AliExpress is not connected yet — click "Connect AliExpress" on the Gateway Settings page.');
        }

        if ($this->refreshWindowExpired($token)) {
            throw VendorApiException::sourceUnavailable('The AliExpress connection has expired — click "Connect AliExpress" on the Gateway Settings page to sign in again.');
        }

        $expiresAt = $this->millisToDate($token['expire_time'] ?? null);

        if ($expiresAt && $expiresAt->lte(now()->addMinutes(30)) && filled($token['refresh_token'] ?? null)) {
            $token = Cache::lock('aliexpress_token_refresh', 30)->block(20, function () use ($token) {
                $current = $this->storedToken();

                if (($current['access_token'] ?? null) !== ($token['access_token'] ?? null)) {
                    return $current;
                }

                $refreshed = $this->systemCall('/auth/token/refresh', ['refresh_token' => $token['refresh_token']]);
                $this->storeToken($refreshed);

                return $refreshed;
            });
        }

        return (string) $token['access_token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedToken(): array
    {
        $raw = AppSetting::get(self::TOKEN_SETTING);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $token
     */
    private function storeToken(array $token): void
    {
        AppSetting::set(self::TOKEN_SETTING, json_encode(Arr::only($token, [
            'access_token', 'refresh_token', 'expire_time', 'refresh_token_valid_time',
            'expires_in', 'refresh_expires_in', 'user_nick', 'account', 'user_id', 'havana_id',
        ])));
    }

    /**
     * @param  array<string, mixed>  $token
     */
    private function refreshWindowExpired(array $token): bool
    {
        $accessExpiresAt = $this->millisToDate($token['expire_time'] ?? null);
        $refreshExpiresAt = $this->millisToDate($token['refresh_token_valid_time'] ?? null);

        if ($accessExpiresAt === null || $accessExpiresAt->isFuture()) {
            return false;
        }

        return $refreshExpiresAt === null || $refreshExpiresAt->isPast() || blank($token['refresh_token'] ?? null);
    }

    private function millisToDate(mixed $milliseconds): ?Carbon
    {
        return is_numeric($milliseconds) && (int) $milliseconds > 0
            ? Carbon::createFromTimestampMs((int) $milliseconds)
            : null;
    }

    private function parsePrice(mixed $raw): ?float
    {
        return is_numeric($raw) && (float) $raw > 0 ? round((float) $raw, 2) : null;
    }

    /**
     * AliExpress's TOP responses wrap lists in a one-key object
     * (`{"order_list": {"number": [1, 2]}}`) and send a lone element as a
     * bare object — this flattens every shape to a plain list.
     *
     * @return array<int, mixed>
     */
    private function listOf(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            return [$value];
        }

        if (array_is_list($value)) {
            return $value;
        }

        if (count($value) === 1) {
            $inner = reset($value);

            if (is_array($inner) && array_is_list($inner)) {
                return $inner;
            }

            return [$inner];
        }

        return [$value];
    }
}
