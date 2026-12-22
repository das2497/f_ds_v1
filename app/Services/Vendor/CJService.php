<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Services\Html\DescriptionSanitizer;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Wraps the CJ Dropshipping API (https://developers.cjdropshipping.com).
 *
 * The API Key is read from admin/settings-gateways.html (stored encrypted
 * in app_settings) first, falling back to CJ_API_KEY in .env. CJ's current
 * API2.0 auth takes a single API Key (generated from the CJ dashboard's
 * "API" app, Settings > API > Add API) — there is no email/password step.
 * Access tokens are cached (not stored in the database, per the
 * credential-service approach in 1_0.txt) and re-requested once they
 * expire.
 */
class CJService
{
    private const BASE_URL = 'https://developers.cjdropshipping.com/api2.0/v1';

    private const OPEN_ID_SETTING = 'cj.open_id';

    public function configured(): bool
    {
        return filled($this->apiKey());
    }

    private function apiKey(): ?string
    {
        return AppSetting::get('cj.api_key') ?: config('services.cj.api_key');
    }

    private function logisticName(): ?string
    {
        return AppSetting::get('cj.logistic_name') ?: config('services.cj.logistic_name');
    }

    private function fromCountryCode(): string
    {
        return AppSetting::get('cj.from_country_code') ?: config('services.cj.from_country_code', 'CN');
    }

    private const PER_PAGE = 20;

    /**
     * Uses CJ's current `listV2` search (Elasticsearch-backed `keyWord`
     * matching — the same engine behind CJ's own dashboard search). The
     * older `/product/list` + `productNameEn` combo this used to call is
     * deprecated and only does a weak per-word fuzzy match, which is why a
     * search like "rc car" used to come back with generic "car" products
     * instead of actual RC cars.
     *
     * CJ doesn't expose a product-count-by-category endpoint we can filter
     * `keyWord` results by server-side with a free-text category name, so
     * the `$category` filter is applied client-side against the category
     * names already included in each hit (requires `enable_category`).
     *
     * `$trendingOnly` maps to CJ's `productFlag=0` filter — "Trending
     * Products" as CJ's own catalog classifies them, not a local estimate.
     * `$sort === 'popularity'` maps to `orderBy=1`, CJ's "sort by listing
     * count" — the closest signal CJ's API exposes to a bestseller rank (no
     * dedicated bestseller/sales-volume endpoint exists as of their current
     * API2.0 docs).
     *
     * @return array{items: array<int, array<string, mixed>>, total_pages: int|null, total_records: int|null}
     */
    public function searchCatalog(?string $query = null, ?string $category = null, int $page = 1, ?string $sort = null, bool $trendingOnly = false): array
    {
        [$orderBy, $sortDir] = match ($sort) {
            'price_asc' => [2, 'asc'],
            'price_desc' => [2, 'desc'],
            'popularity' => [1, 'desc'],
            default => [0, 'desc'],
        };

        $params = [
            'page' => max(1, $page),
            'size' => self::PER_PAGE,
            'orderBy' => $orderBy,
            'sort' => $sortDir,
            'features' => ['enable_category'],
        ];

        if ($trendingOnly) {
            $params['productFlag'] = 0;
        }

        if (filled($query)) {
            $params['keyWord'] = $query;
        }

        $response = $this->client()->get('/product/listV2', $params);

        $items = collect($response->json('data.content', []))
            ->flatMap(fn ($group) => $group['productList'] ?? []);

        if (filled($category)) {
            $items = $items->filter(function ($item) use ($category) {
                $haystack = collect([
                    $item['oneCategoryName'] ?? null,
                    $item['twoCategoryName'] ?? null,
                    $item['threeCategoryName'] ?? null,
                ])->filter()->implode(' ');

                return str_contains(strtolower($haystack), strtolower($category));
            });
        }

        $mapped = $items->map(fn ($item) => [
            'vendor_external_id' => (string) ($item['id'] ?? ''),
            'title' => $item['nameEn'] ?? 'Untitled Product',
            'base_cost' => $this->parsePrice($item['sellPrice'] ?? null),
            'preview_image_url' => $this->firstImage($item['bigImage'] ?? null),
            'category_hint' => $item['threeCategoryName'] ?? $item['twoCategoryName'] ?? $item['oneCategoryName'] ?? null,
            'variant_count' => 0,
        ]);

        // CJ's `orderBy`/`sort` params are honored when browsing (no
        // `keyWord`), but silently ignored once a keyword search is active
        // — keyword results always come back relevance-ranked. Re-sort the
        // fetched page client-side so the "Sort by" control still does
        // something visible during a keyword search. Popularity has no
        // client-side equivalent (the listing-count value isn't in this
        // payload), so a keyword search with that sort just stays
        // relevance-ranked — only price sorting degrades gracefully here.
        if (filled($query) && in_array($sort, ['price_asc', 'price_desc'], true)) {
            $mapped = $sort === 'price_asc'
                ? $mapped->sortBy('base_cost')
                : $mapped->sortByDesc('base_cost');
        }

        return [
            'items' => $mapped->values()->all(),
            'total_pages' => $response->json('data.totalPages'),
            'total_records' => $response->json('data.totalRecords'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getProduct(string $externalId): array
    {
        $response = $this->client()->get('/product/query', ['pid' => $externalId]);
        $product = $response->json('data', []);
        $variants = collect($product['variants'] ?? []);

        $images = $this->productImages($product);
        $fallbackImage = $images[0] ?? null;
        $description = $this->parseDescription($product['description'] ?? null);
        $inventoryByVid = $this->fetchInventoryByVid($externalId);

        return [
            'vendor_external_id' => (string) ($product['pid'] ?? $externalId),
            'vendor_sku' => $product['productSku'] ?? null,
            'title' => $product['productNameEn'] ?? 'Untitled Product',
            'description' => $description['description_html'],
            'specifications' => $description['specs'],
            'preview_image_url' => $fallbackImage,
            'image_gallery' => $images,
            'category_hint' => $product['categoryName'] ?? null,
            'base_cost' => (float) ($variants->first()['variantSellPrice'] ?? $product['sellPrice'] ?? 0),
            'suggested_sell_price' => $product['suggestSellPrice'] ?? null,
            'listed_count' => isset($product['listedNum']) ? (int) $product['listedNum'] : null,
            'material' => $this->joinStringList($product['materialNameEnSet'] ?? null),
            'free_shipping' => (int) ($product['addMarkStatus'] ?? 0) === 1,
            'product_weight_lb' => isset($product['productWeight']) ? round(((float) $product['productWeight']) / 453.592, 2) : null,
            'supplier_name' => filled($product['supplierName'] ?? null) ? $product['supplierName'] : null,
            'variants' => $variants->map(function ($variant) use ($fallbackImage, $product, $inventoryByVid) {
                $options = $this->splitVariantOptions((string) ($variant['variantKey'] ?? ''), $product['productKeyEn'] ?? null);
                $stockQty = $this->variantInventory($variant, $inventoryByVid);

                return [
                    'vendor_sku' => (string) ($variant['variantSku'] ?? $variant['vid'] ?? ''),
                    'barcode' => $variant['barcode'] ?? null,
                    'option_label' => $variant['variantNameEn'] ?? trim(($variant['variantKey'] ?? '')),
                    'color' => $options['color'],
                    'size' => $options['size'],
                    'dimensions_in' => $this->variantDimensions($variant),
                    'cost_price' => (float) ($variant['variantSellPrice'] ?? 0),
                    'weight_lb' => isset($variant['variantWeight']) ? round(((float) $variant['variantWeight']) / 453.592, 2) : null,
                    'image' => $this->firstImage($variant['variantImage'] ?? null) ?? $fallbackImage,
                    'in_stock' => $stockQty > 0,
                    'stock_qty' => $stockQty,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Current stock per vendor SKU. Unlike getProduct(), a failed or empty
     * inventory answer is an error here, never "0 in stock", because the
     * stock check takes products off sale based on it.
     *
     * @return array<string, int> vendor SKU => total inventory across warehouses
     */
    public function stockByVendorSku(string $pid): array
    {
        $variants = collect($this->stockRequest('/product/query', $pid)['variants'] ?? []);

        if ($variants->isEmpty()) {
            throw VendorApiException::productMissing('CJ Dropshipping');
        }

        $inventoryByVid = $this->inventoryByVid($this->stockRequest('/product/stock/getInventoryByPid', $pid));

        if ($inventoryByVid === [] && $variants->every(fn ($variant) => ! is_array($variant['inventories'] ?? null))) {
            throw VendorApiException::requestRejected('CJ Dropshipping', 'no stock information was returned');
        }

        // Stock webhooks only name the variant.
        Cache::putMany($variants->filter(fn ($variant) => filled($variant['vid'] ?? null))
            ->mapWithKeys(fn ($variant) => ["cj_pid_for_vid:{$variant['vid']}" => $pid])
            ->all(), now()->addDays(30));

        return $variants
            ->mapWithKeys(fn ($variant) => [
                (string) ($variant['variantSku'] ?? $variant['vid'] ?? '') => max(0, $this->variantInventory($variant, $inventoryByVid)),
            ])
            ->all();
    }

    /**
     * CJ reports most problems in the response body, sometimes with HTTP
     * 200 and sometimes with an error status.
     *
     * @return array<string, mixed>
     */
    private function stockRequest(string $path, string $pid): array
    {
        try {
            $body = $this->client()->get($path, ['pid' => $pid])->json();
        } catch (RequestException $e) {
            $body = $e->response->json();

            if (! isset($body['code'], $body['message'])) {
                throw $e;
            }
        }

        if (is_array($body['data'] ?? null) && ($body['result'] ?? true) !== false) {
            return $body['data'];
        }

        $code = (string) ($body['code'] ?? '');
        $message = (string) ($body['message'] ?? 'empty response');

        if (preg_match('/product.*(not found|not exist|removed|off.?shel|deleted)/i', $message) === 1) {
            throw VendorApiException::productMissing('CJ Dropshipping', $message);
        }

        $exception = VendorApiException::requestRejected('CJ Dropshipping', $message, $code !== '' ? $code : null);
        // 1600xxx: API key, token, quota and rate-limit errors.
        $exception->sourceWide = str_starts_with($code, '1600');

        throw $exception;
    }

    /**
     * CJ's `/product/query` response carries an `inventories` field per
     * variant in its docs, but in practice it comes back `null` — stock has
     * to be fetched separately via `/product/stock/getInventoryByPid`,
     * which returns a `variantInventories` list keyed by `vid`. One extra
     * call per product-detail view; failures degrade to "unknown stock"
     * rather than breaking the page, since `/product/query` already
     * succeeded.
     *
     * @return array<string, int> vid => total inventory across warehouses
     */
    private function fetchInventoryByVid(string $pid): array
    {
        try {
            $response = $this->client()->get('/product/stock/getInventoryByPid', ['pid' => $pid]);
        } catch (\Throwable) {
            return [];
        }

        return $this->inventoryByVid($response->json('data') ?? []);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int> vid => total inventory across warehouses
     */
    private function inventoryByVid(array $data): array
    {
        return collect($data['variantInventories'] ?? [])
            ->mapWithKeys(fn ($item) => [
                (string) ($item['vid'] ?? '') => (int) collect($item['inventory'] ?? [])
                    ->sum(fn ($inventory) => (int) ($inventory['totalInventory'] ?? 0)),
            ])
            ->all();
    }

    /**
     * CJ's main-image field has varied across accounts/API versions —
     * current docs name it `bigImage` (plus a `productImageSet` gallery),
     * while this integration has also seen it come back as `productImage`.
     * Accept all of them and merge into one deduped gallery, main image
     * first.
     *
     * @return array<int, string>
     */
    private function productImages(array $product): array
    {
        $gallery = collect();

        $main = $this->firstImage($product['bigImage'] ?? $product['productImage'] ?? null);

        if ($main) {
            $gallery->push($main);
        }

        if (is_array($product['productImageSet'] ?? null)) {
            $gallery = $gallery->merge($product['productImageSet']);
        }

        return $gallery->filter()->unique()->values()->all();
    }

    /**
     * CJ joins a variant's option values into `variantKey` (e.g.
     * "Black-XXL") and names the option types in the product's
     * `productKeyEn` (e.g. "Color-Size"), joined the same way. Zip them
     * back together so "Color"/"Size" can be shown as their own columns
     * instead of one opaque dash-joined string.
     *
     * @return array{color: ?string, size: ?string}
     */
    private function splitVariantOptions(string $variantKey, ?string $productKeyEn): array
    {
        $keys = filled($productKeyEn) ? array_map('trim', explode('-', $productKeyEn)) : [];
        $values = array_map('trim', explode('-', $variantKey));

        if ($keys === [] || count($keys) !== count($values)) {
            return ['color' => $variantKey !== '' ? $variantKey : null, 'size' => null];
        }

        $pairs = array_combine(array_map('strtolower', $keys), $values);

        return [
            'color' => $pairs['color'] ?? null,
            'size' => $pairs['size'] ?? null,
        ];
    }

    /**
     * Variant L/W/H come back in millimeters (consistent with
     * `variantVolume` = L * W * H in mm^3 in CJ's own example) — convert to
     * a human-readable inches string for display.
     */
    private function variantDimensions(array $variant): ?string
    {
        if (! isset($variant['variantLength'], $variant['variantWidth'], $variant['variantHeight'])) {
            return null;
        }

        $toInches = fn ($mm) => round(((float) $mm) / 25.4, 2);

        return $toInches($variant['variantLength']).' x '.$toInches($variant['variantWidth']).' x '.$toInches($variant['variantHeight']).' in';
    }

    private function joinStringList(mixed $list): ?string
    {
        if (! is_array($list)) {
            return null;
        }

        $joined = collect($list)->filter()->implode(', ');

        return $joined !== '' ? $joined : null;
    }

    /**
     * CJ's `/product/query` doesn't return a flat `variantStock` field (that
     * field doesn't exist in their API) — stock comes back nested as
     * `variants[].inventories[]`, one entry per warehouse/country, each
     * with its own `totalInventory`. Sum across every warehouse so a
     * variant counts as in stock if it's available anywhere.
     */
    /**
     * @param  array<string, int>  $inventoryByVid  from fetchInventoryByVid()
     */
    private function variantInventory(array $variant, array $inventoryByVid): int
    {
        $vid = (string) ($variant['vid'] ?? '');

        if (isset($inventoryByVid[$vid])) {
            return $inventoryByVid[$vid];
        }

        // Fallback for the rare case CJ does inline the field on this
        // endpoint (it's documented, just unreliable in practice).
        return (int) collect($variant['inventories'] ?? [])
            ->sum(fn ($inventory) => (int) ($inventory['totalInventory'] ?? 0));
    }

    /**
     * CJ's `productImage`/`variantImage` fields are sometimes a single URL
     * and sometimes a JSON-encoded array of URLs — normalize to one URL so
     * it fits the `preview_image_url` column instead of overflowing it.
     */
    private function firstImage(mixed $raw): ?string
    {
        if (is_array($raw)) {
            return $raw[0] ?? null;
        }

        if (is_string($raw) && str_starts_with(ltrim($raw), '[')) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                return $decoded[0] ?? null;
            }
        }

        return filled($raw) ? $raw : null;
    }

    /**
     * CJ's `description` field is raw, loosely-formed HTML: a flat run of
     * `<p>` paragraphs repeating per-variant dimensions/weight/product code
     * under a literal "specifications" label (no real `<table>`), followed
     * by a "Description:" marker and the actual marketing copy. Rendered
     * as-is (escaped or not) it's unreadable, so split it into a structured
     * spec table and sanitized description HTML.
     *
     * @return array{specs: array<int, array{code: ?string, spec: ?string, dimensions: ?string, package_dimensions: ?string, weight_lb: ?string}>, description_html: ?string}
     */
    private function parseDescription(?string $raw): array
    {
        if (blank($raw)) {
            return ['specs' => [], 'description_html' => null];
        }

        $marker = stripos($raw, 'Description:');

        if ($marker === false) {
            return ['specs' => [], 'description_html' => DescriptionSanitizer::sanitize($raw)];
        }

        $specsHtml = substr($raw, 0, $marker);
        $descriptionHtml = substr($raw, $marker + strlen('Description:'));

        return [
            'specs' => $this->extractSpecRows($specsHtml),
            'description_html' => DescriptionSanitizer::sanitize($descriptionHtml),
        ];
    }

    /**
     * @return array<int, array{code: ?string, spec: ?string, dimensions: ?string, package_dimensions: ?string, weight_lb: ?string}>
     */
    private function extractSpecRows(string $html): array
    {
        $specs = [];

        foreach (preg_split('/<p>\s*specifications\s*<\/p>/i', $html) as $block) {
            if (! preg_match('/Product Code:\s*([A-Za-z0-9\-]+)\s*Specification:\s*([^<]+)/i', $block, $code)) {
                continue;
            }

            preg_match('/Length\s*\*\s*Width\s*\*\s*Height:\s*([^<]+?)\s*Length\s*\*\s*Width\s*\*\s*Height\s*\(Package\)/i', $block, $dimensions);
            preg_match('/\(Package\):\s*([^<]+)/i', $block, $packageDimensions);
            preg_match('/Weight:\s*([\d.]+\s*lb)\b/i', $block, $weight);

            $specs[] = [
                'code' => trim($code[1]),
                'spec' => trim($code[2]),
                'dimensions' => isset($dimensions[1]) ? trim($dimensions[1]) : null,
                'package_dimensions' => isset($packageDimensions[1]) ? trim($packageDimensions[1]) : null,
                'weight_lb' => isset($weight[1]) ? trim($weight[1]) : null,
            ];
        }

        return $specs;
    }

    /**
     * CJ's `sellPrice` is sometimes a plain number and sometimes a range
     * string like "1.90 -- 2.28" (when variants differ in price) — take the
     * lowest value so the research grid shows a real starting price.
     */
    private function parsePrice(mixed $raw): float
    {
        if (is_numeric($raw)) {
            return (float) $raw;
        }

        if (is_string($raw) && preg_match('/[\d.]+/', $raw, $matches)) {
            return (float) $matches[0];
        }

        return 0.0;
    }

    /**
     * CJ's order API doesn't support a client-supplied idempotency key the
     * way Printful does, so our own vendor_orders.status guard (never
     * re-submit a VendorOrder already marked "submitted") is the primary
     * duplicate-prevention mechanism for this vendor — this lookup by our
     * own internal_reference (stored as CJ's "remark"/order list filter)
     * is a best-effort secondary check once live credentials exist.
     *
     * CJ's `/shopping/order/list` does not reliably filter by `orderNum` —
     * it can hand back the account's latest orders regardless. Blindly
     * taking `list.0` (the prior behavior) treated some *other* order as
     * "already submitted", so a brand-new order was marked Recovered and
     * never actually created at CJ. Only an exact `orderNum` match counts.
     *
     * @return array<string, mixed>|null
     */
    public function findOrderByExternalId(string $internalReference): ?array
    {
        try {
            $response = $this->client()->get('/shopping/order/list', [
                'orderNum' => $internalReference,
                'pageNum' => 1,
                'pageSize' => 50,
            ]);
        } catch (\Throwable) {
            return null;
        }

        return collect($response->json('data.list', []))
            ->first(fn ($order) => is_array($order) && ($order['orderNum'] ?? $order['orderNumber'] ?? null) === $internalReference);
    }

    /**
     * CJ's createOrderV2 (developers.cjdropshipping.com/en/api/api2/api/shopping.html
     * §1.1) takes a flat body of its own field names — not the generic
     * {name, address1, address2, city, state_code, zip, country_code} shape
     * FulfillmentEngine builds (that shape is Printful's `recipient`
     * object), and it also requires `logisticName` and `fromCountryCode`,
     * which that shared shape has no equivalent for at all. Sending the
     * generic shape as-is (the prior behavior) is exactly what produced
     * CJ's "Request body ... must contain valid JSON with correctly typed
     * field" 400s — this remaps it to CJ's real schema.
     *
     * payType is deliberately 3 ("create order only") rather than 2 (pay
     * from the CJ account balance immediately) — this service must never
     * authorize a real payment on its own; that stays a deliberate, manual
     * step in the CJ dashboard (or CJ's "Pay Balance V2" call, wired up
     * separately, behind its own explicit confirmation) once the order
     * looks right.
     *
     * @param  array<int, array{vendor_sku: string, quantity: int}>  $items
     * @param  array{name: string, address1: string, address2: ?string, city: string, state_code: string, zip: ?string, country_code: string}  $shippingAddress
     * @return array<string, mixed>
     */
    public function createOrder(string $internalReference, array $items, array $shippingAddress): array
    {
        $logisticName = $this->logisticName();

        if (blank($logisticName)) {
            throw VendorApiException::missingSetting('CJ Dropshipping', 'CJ_LOGISTIC_NAME');
        }

        $response = $this->client()->post('/shopping/order/createOrderV2', array_filter([
            'orderNumber' => $internalReference,
            'shippingCustomerName' => $shippingAddress['name'],
            'shippingAddress' => $shippingAddress['address1'],
            // Nullable in our schema; omitted entirely rather than sent as
            // JSON null, since it's an optional CJ field.
            'shippingAddress2' => $shippingAddress['address2'],
            'shippingCity' => $shippingAddress['city'],
            'shippingProvince' => $shippingAddress['state_code'],
            'shippingZip' => $shippingAddress['zip'],
            'shippingCountryCode' => $shippingAddress['country_code'],
            'shippingCountry' => $shippingAddress['country_code'] === 'US' ? 'United States' : $shippingAddress['country_code'],
            'logisticName' => $logisticName,
            'fromCountryCode' => $this->fromCountryCode(),
            'payType' => 3,
            // getProduct() (above, `'vendor_sku' => $variant['variantSku'] ?? $variant['vid']`)
            // stores CJ's variantSku string here, not CJ's own vid (an
            // internal UUID) — so this must be sent as CJ's `sku` field,
            // never `vid` (CJ's "100202: Invalid products" is it correctly
            // rejecting a SKU string it was told was a vid).
            'products' => collect($items)->map(fn ($item) => [
                'sku' => $item['vendor_sku'],
                'quantity' => $item['quantity'],
            ])->all(),
        ], fn ($value) => ! is_null($value)));

        // CJ returns HTTP 200 even for a rejected order — `result: false`
        // and `data: null` — so `->throw()` on the client never catches
        // this; left unchecked, the null `data` trips createOrder()'s own
        // `: array` return type with an opaque TypeError instead of CJ's
        // actual reason.
        if ($response->json('result') !== true) {
            throw VendorApiException::requestRejected('CJ Dropshipping', $response->json('message') ?? 'unknown error', $response->json('code'));
        }

        return $response->json('data', []);
    }

    /**
     * Status + tracking for one submitted order, via CJ's
     * `/shopping/order/getOrderDetail` — its `orderId` param takes either
     * CJ's own order ID or our custom order number, so orders submitted
     * before we stored CJ's ID (the empty "External Ref" ones) still
     * resolve by internal_reference. Null when CJ can't be reached or
     * doesn't know the order.
     *
     * @return array{vendor_status: ?string, packages: list<array{external_order_id: ?string, tracking_number: string, carrier: ?string, tracking_url: ?string}>}|null
     */
    public function getTracking(string $internalReference, ?string $externalOrderId = null): ?array
    {
        try {
            $response = $this->client()->get('/shopping/order/getOrderDetail', [
                'orderId' => filled($externalOrderId) ? $externalOrderId : $internalReference,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $order = $response->json('data');

        if ($response->json('result') !== true || ! is_array($order)) {
            return null;
        }

        return [
            'vendor_status' => filled($order['orderStatus'] ?? null) ? (string) $order['orderStatus'] : null,
            'packages' => blank($order['trackNumber'] ?? null) ? [] : [[
                'external_order_id' => filled($externalOrderId) ? $externalOrderId : null,
                'tracking_number' => trim((string) $order['trackNumber']),
                'carrier' => collect([$order['trackingProvider'] ?? null, $order['logisticName'] ?? null])->first(fn ($value) => filled($value)),
                'tracking_url' => filled($order['trackingUrl'] ?? null) ? (string) $order['trackingUrl'] : null,
            ]],
        ];
    }

    /**
     * Known for variants whose stock was checked in the last 30 days.
     *
     * @param  list<string>  $vids
     * @return list<string>
     */
    public function productIdsForVariants(array $vids): array
    {
        if ($vids === []) {
            return [];
        }

        return array_values(array_unique(array_filter(Cache::many(array_map(fn (string $vid) => "cj_pid_for_vid:{$vid}", $vids)))));
    }

    /**
     * Checks a webhook's "sign" header, an HMAC keyed with the account's
     * openId.
     */
    public function hasSigned(string $body, string $signature): bool
    {
        $openId = AppSetting::get(self::OPEN_ID_SETTING);

        return filled($openId) && hash_equals(base64_encode(hash_hmac('sha256', $body, (string) $openId, true)), $signature);
    }

    /**
     * CJ only accepts product subscriptions while product messages are on,
     * and wants the two unused topics named as well.
     */
    public function registerStockWebhook(string $url): void
    {
        // The openId only comes with a new access token.
        if (blank(AppSetting::get(self::OPEN_ID_SETTING))) {
            Cache::forget('cj_access_token');
            $this->accessToken();
        }

        if (blank(AppSetting::get(self::OPEN_ID_SETTING))) {
            throw VendorApiException::requestRejected('CJ Dropshipping', 'no openId was returned, which is needed to verify webhooks');
        }

        $topic = fn (string $type) => ['type' => $type, 'callbackUrls' => [$url]];

        $this->webhookRequest('/webhook/set', [
            'product' => $topic('ENABLE'),
            'stock' => $topic('ENABLE'),
            'order' => $topic('CANCEL'),
            'logistics' => $topic('CANCEL'),
        ]);
    }

    /**
     * Lasts 30 days, and starts over when repeated.
     *
     * @param  list<string>  $pids  at most 100
     */
    public function subscribeToProducts(array $pids): void
    {
        $this->webhookRequest('/webhook/product/subscribe', ['productIds' => $pids]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webhookRequest(string $path, array $data): void
    {
        $response = $this->client()->post($path, $data);

        if ($response->json('result') !== true) {
            throw VendorApiException::requestRejected('CJ Dropshipping', (string) ($response->json('message') ?? 'unknown error'));
        }
    }

    /**
     * Live freight quote for the configured logisticName (the same method
     * createOrder() submits with), via CJ's `/logistic/freightCalculate`.
     * That endpoint only accepts CJ's own `vid`, while we store CJ's
     * variantSku — so each SKU is resolved to its vid first (cached for
     * good, since a SKU's vid never changes). Quotes are cached for a few
     * hours per cart contents + ZIP, because every CJ call costs a full
     * second under CJ's 1 req/s limit.
     *
     * Returns null when no quote can be had (CJ not configured, a SKU
     * that can't be resolved, the configured method not offered for this
     * route, or any API failure) — the caller falls back to a flat rate
     * rather than blocking checkout.
     *
     * @param  array<int, array{vendor_sku: string, quantity: int}>  $items
     */
    public function quoteFreight(array $items, string $destinationCountryCode, ?string $zip = null): ?float
    {
        $logisticName = $this->logisticName();

        if (! $this->configured() || blank($logisticName) || $items === []) {
            return null;
        }

        $cacheKey = 'cj_freight_quote:'.md5(json_encode([$items, $destinationCountryCode, $zip, $logisticName, $this->fromCountryCode()]));

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $products = [];

            foreach ($items as $item) {
                $vid = $this->resolveVariantId($item['vendor_sku']);

                if ($vid === null) {
                    return null;
                }

                $products[] = ['vid' => $vid, 'quantity' => $item['quantity']];
            }

            $response = $this->client()->post('/logistic/freightCalculate', array_filter([
                'startCountryCode' => $this->fromCountryCode(),
                'endCountryCode' => $destinationCountryCode,
                'zip' => $zip,
                'products' => $products,
            ], fn ($value) => filled($value)));
        } catch (\Throwable) {
            return null;
        }

        if ($response->json('result') !== true) {
            return null;
        }

        $option = collect($response->json('data', []))
            ->first(fn ($option) => strcasecmp((string) ($option['logisticName'] ?? ''), $logisticName) === 0);

        if ($option === null || ! isset($option['logisticPrice'])) {
            return null;
        }

        $price = round((float) $option['logisticPrice'], 2);
        Cache::put($cacheKey, $price, now()->addHours(6));

        return $price;
    }

    /**
     * Maps a stored vendor_sku (CJ's variantSku) to CJ's internal vid via
     * `/product/query?variantSku=`. getProduct() falls back to storing the
     * vid itself when a variant has no SKU, so a value that already looks
     * like a vid (a UUID) is used as-is.
     */
    private function resolveVariantId(string $vendorSku): ?string
    {
        if (preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/i', $vendorSku)) {
            return $vendorSku;
        }

        $cacheKey = 'cj_vid_for_sku:'.$vendorSku;

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $response = $this->client()->get('/product/query', ['variantSku' => $vendorSku]);

        $vid = collect($response->json('data.variants', []))
            ->first(fn ($variant) => ($variant['variantSku'] ?? null) === $vendorSku)['vid'] ?? null;

        if (blank($vid)) {
            return null;
        }

        Cache::forever($cacheKey, (string) $vid);

        return (string) $vid;
    }

    /**
     * CJ enforces a hard 1 request/second limit per API key (HTTP 429,
     * code 1600200, "QPS limit is 1 time/1second") — a single page like the
     * product detail view already fires two calls back-to-back
     * (`/product/query` then `/product/stock/getInventoryByPid`), which is
     * enough to trip it on its own. `throttle()` spaces every outgoing call
     * at least 1.1s apart via a cached last-call timestamp, and `retry()` is
     * a safety net for the cases that still race past it (concurrent admins,
     * other processes sharing the same key).
     */
    private function client()
    {
        $this->throttle();

        return Http::baseUrl(self::BASE_URL)
            ->withHeaders(['CJ-Access-Token' => $this->accessToken()])
            ->timeout(15)
            ->retry(3, 1200, function (\Throwable $exception) {
                return $exception instanceof RequestException
                    && $exception->response->status() === 429;
            })
            ->throw();
    }

    private function throttle(): void
    {
        $minIntervalMs = 1100;
        $lastCallAt = Cache::get('cj_api_last_call_at');

        if ($lastCallAt !== null) {
            $elapsedMs = (microtime(true) - $lastCallAt) * 1000;

            if ($elapsedMs < $minIntervalMs) {
                usleep((int) (($minIntervalMs - $elapsedMs) * 1000));
            }
        }

        Cache::put('cj_api_last_call_at', microtime(true), now()->addSeconds(5));
    }

    private function accessToken(): string
    {
        if (! $this->configured()) {
            throw VendorApiException::notConfigured('CJ Dropshipping');
        }

        return Cache::remember('cj_access_token', now()->addDays(14), function () {
            $response = Http::baseUrl(self::BASE_URL)
                ->timeout(15)
                ->throw()
                ->post('/authentication/getAccessToken', [
                    'apiKey' => $this->apiKey(),
                ]);

            if (filled($response->json('data.openId'))) {
                AppSetting::set(self::OPEN_ID_SETTING, (string) $response->json('data.openId'));
            }

            return $response->json('data.accessToken');
        });
    }
}
