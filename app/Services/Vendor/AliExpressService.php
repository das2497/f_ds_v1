<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\TaxRate;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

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
    private const GATEWAY = 'https://api-sg.aliexpress.com';

    private const TOKEN_SETTING = 'aliexpress.token';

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
     * @return array{product_id: string, title: ?string, skus: array<int, array{sku_id: string, sku_attr: string, price: ?float, stock: int, values: array<int, string>, image: ?string}>}
     */
    public function getProduct(string $productId): array
    {
        $result = $this->call('aliexpress.ds.product.get', [
            'product_id' => $productId,
            'ship_to_country' => 'US',
            'target_currency' => 'USD',
            'target_language' => 'en',
        ]);

        $product = $result['result'] ?? null;

        if (! is_array($product)) {
            throw VendorApiException::requestRejected('AliExpress', $result['rsp_msg'] ?? 'product not found', $result['rsp_code'] ?? null);
        }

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
                    'image' => $properties->pluck('sku_image')->first(fn ($image) => filled($image)),
                ];
            })
            ->values()
            ->all();

        return [
            'product_id' => $productId,
            'title' => $product['ae_item_base_info_dto']['subject'] ?? null,
            'skus' => $skus,
        ];
    }

    /**
     * The AliExpress item ID behind one of our products: the import
     * candidate's external ID, or the /item/{id}.html source link.
     */
    public static function productIdFor(?Product $product): ?string
    {
        if (! $product) {
            return null;
        }

        $candidateId = $product->vendorProductCandidate?->vendor_external_id;

        if (filled($candidateId) && ctype_digit((string) $candidateId)) {
            return (string) $candidateId;
        }

        if (filled($product->source_url) && preg_match('~/item/(\d+)\.html~', $product->source_url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Links each of the product's variants to its AliExpress SKU (stored as
     * vendor_sku = sku_id) and refreshes cost and stock from the API. A
     * variant is matched when every option value of exactly one AliExpress
     * SKU appears in its color, size or option label. Retail prices are
     * never changed — only cost, so the admin decides on any repricing.
     *
     * @return array{matched: int, unmatched: array<int, string>, cost_changes: array<int, string>, out_of_stock: array<int, string>}
     */
    public function syncProductVariants(Product $product): array
    {
        $productId = self::productIdFor($product);

        if ($productId === null) {
            throw new VendorApiException('This product has no AliExpress item link (…/item/{id}.html) to sync from.');
        }

        $skus = collect($this->getProduct($productId)['skus']);
        $summary = ['matched' => 0, 'unmatched' => [], 'cost_changes' => [], 'out_of_stock' => []];

        foreach ($product->variants as $variant) {
            $sku = $this->matchSku($variant->vendor_sku, [$variant->color, $variant->size, $variant->option_label], $skus->all(), $product->variants->count());

            if ($sku === null) {
                $summary['unmatched'][] = $variant->option_label;

                continue;
            }

            $updates = [
                'vendor_sku' => $sku['sku_id'],
                'stock_status' => $sku['stock'] > 0 ? 'in_stock' : 'out_of_stock',
            ];

            if ($sku['price'] !== null) {
                if ((float) $variant->cost_price !== $sku['price']) {
                    $summary['cost_changes'][] = "{$variant->option_label}: \${$variant->cost_price} → \${$sku['price']}";
                }

                $updates['cost_price'] = $sku['price'];
            }

            if ($sku['stock'] <= 0) {
                $summary['out_of_stock'][] = $variant->option_label;
            }

            $variant->update($updates);
            $summary['matched']++;
        }

        return $summary;
    }

    /**
     * @param  array<int, ?string>  $localValues
     * @param  array<int, array{sku_id: string, sku_attr: string, price: ?float, stock: int, values: array<int, string>, image: ?string}>  $skus
     * @return array{sku_id: string, sku_attr: string, price: ?float, stock: int, values: array<int, string>, image: ?string}|null
     */
    private function matchSku(?string $currentSkuId, array $localValues, array $skus, int $localVariantCount): ?array
    {
        if (filled($currentSkuId)) {
            foreach ($skus as $sku) {
                if ($sku['sku_id'] === $currentSkuId) {
                    return $sku;
                }
            }
        }

        if (count($skus) === 1 && $localVariantCount === 1) {
            return $skus[0];
        }

        $tokens = collect($localValues)
            ->filter(fn ($value) => filled($value))
            ->flatMap(fn ($value) => [(string) $value, ...preg_split('~\s*(?:\s/\s|,|\(|\))\s*~', (string) $value)])
            ->map(fn ($value) => $this->normalizeOption($value))
            ->filter()
            ->unique()
            ->all();

        $candidates = array_values(array_filter($skus, function ($sku) use ($tokens) {
            $values = array_map(fn ($value) => $this->normalizeOption($value), $sku['values']);

            return $values !== [] && array_diff($values, $tokens) === [];
        }));

        if (count($candidates) <= 1) {
            return $candidates[0] ?? null;
        }

        // Several SKUs fit (e.g. one has a subset of another's values) —
        // the one using the most of this variant's options wins, if unique.
        usort($candidates, fn ($a, $b) => count($b['values']) <=> count($a['values']));

        return count($candidates[0]['values']) > count($candidates[1]['values']) ? $candidates[0] : null;
    }

    private function normalizeOption(?string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower((string) $value)));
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
     * AliExpress splits one request into one order per seller, so the
     * returned `id` is every created order ID, comma-separated.
     *
     * @param  array<int, array{vendor_sku: ?string, quantity: int, product_id?: ?string, label?: ?string}>  $items
     * @param  array{name: string, address1: string, address2: ?string, city: string, state_code: string, zip: ?string, country_code: string, phone?: ?string}  $shippingAddress
     * @return array{id: string, order_ids: array<int, string>}
     */
    public function createOrder(string $internalReference, array $items, array $shippingAddress): array
    {
        $products = [];
        $productItems = [];

        foreach ($items as $item) {
            $label = $item['label'] ?? $item['vendor_sku'] ?? 'item';
            $productId = $item['product_id'] ?? null;

            if (blank($productId)) {
                throw new VendorApiException("\"{$label}\" has no AliExpress item ID — check the product's AliExpress source link.");
            }

            if (blank($item['vendor_sku'] ?? null)) {
                throw new VendorApiException("\"{$label}\" isn't linked to an AliExpress SKU yet — open the product and click \"Sync from AliExpress API\", then Force Retry.");
            }

            $products[$productId] ??= $this->getProduct($productId);
            $sku = collect($products[$productId]['skus'])->firstWhere('sku_id', (string) $item['vendor_sku']);

            if ($sku === null) {
                throw new VendorApiException("\"{$label}\" no longer exists on AliExpress (SKU {$item['vendor_sku']}). Re-sync the product or refund/substitute this item.");
            }

            if ($sku['stock'] < $item['quantity']) {
                throw new VendorApiException("\"{$label}\" has only {$sku['stock']} left on AliExpress (needs {$item['quantity']}).");
            }

            $productItems[] = array_filter([
                'product_id' => (int) $productId,
                'product_count' => $item['quantity'],
                'sku_attr' => $sku['sku_attr'],
                'logistics_service_name' => $this->logisticsServiceName(),
            ], fn ($value) => $value !== null);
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

        return ['id' => implode(',', $orderIds), 'order_ids' => $orderIds];
    }

    /**
     * Status + tracking via aliexpress.trade.ds.order.get, for every order
     * ID one submission was split into. Null when AliExpress can't be
     * reached or knows none of them.
     *
     * @return array{vendor_status: ?string, tracking_number: ?string, carrier: ?string, tracking_url: ?string}|null
     */
    public function getTracking(string $internalReference, ?string $externalOrderId = null): ?array
    {
        $orderIds = array_values(array_filter(array_map('trim', explode(',', (string) $externalOrderId))));

        if ($orderIds === []) {
            return null;
        }

        $statuses = [];
        $trackingNumbers = [];
        $carriers = [];

        foreach ($orderIds as $orderId) {
            try {
                $result = $this->call('aliexpress.trade.ds.order.get', [
                    'single_order_query' => json_encode(['order_id' => $orderId]),
                ]);
            } catch (\Throwable) {
                continue;
            }

            $order = $result['result'] ?? null;

            if (! is_array($order)) {
                continue;
            }

            $statuses[] = $order['order_status'] ?? null;

            foreach ($this->listOf($order['logistics_info_list'] ?? null) as $logistics) {
                $trackingNumbers[] = $logistics['logistics_no'] ?? null;
                $carriers[] = $logistics['logistics_service'] ?? null;
            }
        }

        if ($statuses === []) {
            return null;
        }

        $statuses = array_values(array_unique(array_filter($statuses)));
        $trackingNumbers = array_values(array_unique(array_filter($trackingNumbers)));
        $carriers = array_values(array_unique(array_filter($carriers)));

        return [
            // Every split order has to be finished for the whole submission
            // to count as finished; otherwise report the first still open.
            'vendor_status' => count($statuses) === 1 ? $statuses[0] : (collect($statuses)->first(fn ($status) => $status !== 'FINISH') ?? 'FINISH'),
            'tracking_number' => $trackingNumbers !== [] ? implode(',', $trackingNumbers) : null,
            'carrier' => $carriers !== [] ? implode(', ', $carriers) : null,
            'tracking_url' => null,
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

            throw VendorApiException::requestRejected('AliExpress', $error['sub_msg'] ?? $error['msg'] ?? 'unknown error', $error['sub_code'] ?? $error['code'] ?? null);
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
            throw new VendorApiException('AliExpress is not connected yet — click "Connect AliExpress" on the Gateway Settings page.');
        }

        if ($this->refreshWindowExpired($token)) {
            throw new VendorApiException('The AliExpress connection has expired — click "Connect AliExpress" on the Gateway Settings page to sign in again.');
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
