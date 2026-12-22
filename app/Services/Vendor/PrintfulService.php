<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\PrintfulAvailability;
use App\Services\Design\DesignCanvasService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wraps the Printful Catalog API (https://api.printful.com).
 *
 * The API key is read from admin/settings-gateways.html (stored encrypted
 * in app_settings) first, falling back to PRINTFUL_API_KEY in .env. Field
 * names below follow Printful's documented v1 Catalog API; re-verify
 * against a live response once real credentials are available.
 */
class PrintfulService
{
    private const BASE_URL = 'https://api.printful.com';

    /**
     * Used when `/mockup-generator/printfiles` can't be reached (vendor not
     * configured, API error) so the design canvas still has a sane size to
     * work with instead of failing outright.
     */
    private const DEFAULT_PLACEMENTS = [
        'front' => ['width' => 1800, 'height' => 2400, 'dpi' => 300],
    ];

    /**
     * This app's own placement names → the `type` key Printful's order
     * `files` entries expect. `front` is Printful's primary/"default" print
     * area; everything else (currently just `back`) passes through as-is,
     * which covers most apparel product types — a handful of product types
     * use different placement keys Printful-side.
     */
    private const PLACEMENT_FILE_TYPES = ['front' => 'default', 'back' => 'back'];

    public function configured(): bool
    {
        return filled($this->apiKey());
    }

    private function apiKey(): ?string
    {
        return AppSetting::get('printful.api_key') ?: config('services.printful.api_key');
    }

    /**
     * An account-level Printful token can reach several stores, so
     * store-scoped endpoints (orders, store products) reject it with
     * "This endpoint requires store_id!" unless the store is named in the
     * X-PF-Store-Id header. Store-scoped tokens don't need it.
     */
    private function storeId(): ?string
    {
        return AppSetting::get('printful.store_id') ?: config('services.printful.store_id');
    }

    private const PER_PAGE = 20;

    /**
     * Printful's `/products` endpoint returns its whole catalog in one
     * shot (no server-side keyword search), so `$query`/`$category` are
     * matched client-side and the catalog is paginated in memory to keep
     * the same shape the view expects from CJService.
     *
     * `$trendingOnly` is accepted only to keep this signature interchangeable
     * with CJService (the research UI calls whichever vendor's service via
     * a shared `PrintfulService|CJService` type) — Printful's catalog is
     * print-on-demand blanks, not a marketplace with a "trending" concept,
     * so it's ignored here.
     *
     * @param  array<int, string>  $excludeIds  Products to leave out; `excluded` says how many matches that removed.
     * @return array{items: array<int, array<string, mixed>>, total_pages: int|null, total_records: int|null, excluded: int}
     */
    public function searchCatalog(?string $query = null, ?string $category = null, int $page = 1, ?string $sort = null, bool $trendingOnly = false, array $excludeIds = []): array
    {
        $response = $this->client()->get('/products');

        $items = collect($response->json('result', []));

        if (filled($query)) {
            $items = $items->filter(fn ($item) => str_contains(
                strtolower($item['title'] ?? ''),
                strtolower($query)
            ));
        }

        if (filled($category)) {
            $items = $items->filter(fn ($item) => str_contains(
                strtolower($item['type_name'] ?? ''),
                strtolower($category)
            ));
        }

        $matchCount = $items->count();
        $excludeLookup = array_flip($excludeIds);
        $items = $items->reject(fn ($item) => isset($excludeLookup[$item['id']]))->values();
        $totalRecords = $items->count();

        return [
            'items' => $items->slice((max(1, $page) - 1) * self::PER_PAGE, self::PER_PAGE)
                ->map(fn ($item) => [
                    'vendor_external_id' => (string) $item['id'],
                    'title' => $item['title'] ?? 'Untitled Product',
                    'preview_image_url' => $item['image'] ?? null,
                    'category_hint' => $item['type_name'] ?? null,
                    'variant_count' => $item['variant_count'] ?? 0,
                ])->values()->all(),
            'total_pages' => $totalRecords > 0 ? (int) ceil($totalRecords / self::PER_PAGE) : 1,
            'total_records' => $totalRecords,
            'excluded' => $matchCount - $totalRecords,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getProduct(string $externalId): array
    {
        $response = $this->client()->get("/products/{$externalId}");
        $result = $response->json('result', []);

        $product = $result['product'] ?? [];
        $allVariants = collect($result['variants'] ?? []);

        // Only the variants we can actually sell. A product with none keeps
        // its full list so the research page can still show what it is, but
        // 'ships_to_us' stops it from being imported.
        $usVariants = $allVariants->filter(fn ($variant) => $this->variantShipsToUs($variant));
        $variants = $usVariants->isEmpty() ? $allVariants : $usVariants;

        return [
            'vendor_external_id' => (string) ($product['id'] ?? $externalId),
            'title' => $product['title'] ?? 'Untitled Product',
            'description' => $product['description'] ?? null,
            'preview_image_url' => $product['image'] ?? null,
            'category_hint' => $product['type_name'] ?? null,
            'base_cost' => (float) ($variants->first()['price'] ?? 0),
            'ships_to_us' => $allVariants->isEmpty() || $usVariants->isNotEmpty(),
            'variants' => $variants->map(fn ($variant) => [
                'vendor_sku' => (string) ($variant['sku'] ?? $variant['id']),
                'option_label' => trim(($variant['color'] ?? '').' / '.($variant['size'] ?? ''), ' /'),
                'color' => $variant['color'] ?? null,
                'size' => $variant['size'] ?? null,
                'cost_price' => (float) ($variant['price'] ?? 0),
                'weight_lb' => isset($variant['weight']) ? round(((float) $variant['weight']) / 453.592, 2) : null,
                'image' => $variant['image'] ?? ($product['image'] ?? null),
                'in_stock' => (bool) ($variant['in_stock'] ?? true),
            ])->values()->all(),
        ];
    }

    /**
     * Whether each variant can be produced right now, keyed by vendor SKU.
     * Printful prints on demand and gives no quantities.
     *
     * @return array<string, bool>
     */
    public function stockByVendorSku(string $externalId): array
    {
        try {
            $result = $this->client()->get("/products/{$externalId}")->json('result') ?? [];
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                throw VendorApiException::productMissing('Printful');
            }

            throw $e;
        }

        $variants = collect($result['variants'] ?? []);

        if ($variants->isEmpty() || ($result['product']['is_discontinued'] ?? false)) {
            throw VendorApiException::productMissing('Printful');
        }

        return $variants
            ->mapWithKeys(function (array $variant) {
                $usStatus = collect($variant['availability_status'] ?? [])->firstWhere('region', 'US')['status'] ?? null;

                return [(string) ($variant['sku'] ?? $variant['id']) => $usStatus !== null
                    ? in_array($usStatus, ['in_stock', 'stocked_on_demand'], true)
                    : (bool) ($variant['in_stock'] ?? true)];
            })
            ->all();
    }

    /**
     * Some Printful products are region-locked (e.g. Japan only) and their
     * orders are rejected for a US address, so only variants Printful
     * lists for the US count. Missing region data is treated as available;
     * an empty list means Printful offers the variant nowhere.
     *
     * @param  array<string, mixed>  $variant
     */
    private function variantShipsToUs(array $variant): bool
    {
        return ! isset($variant['availability_regions'])
            || array_key_exists('US', $variant['availability_regions']);
    }

    /**
     * Every product id in Printful's catalog.
     *
     * @return array<int, string>
     */
    public function catalogProductIds(): array
    {
        $key = 'printful:catalog-ids';

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        $ids = collect($this->client()->get('/products')->json('result', []))
            ->map(fn ($item) => (string) $item['id'])
            ->all();

        if ($ids !== []) {
            Cache::put($key, $ids, now()->addHours(6));
        }

        return $ids;
    }

    /**
     * Asks Printful where a catalog product ships and saves the answer for
     * the research grid.
     */
    public function refreshAvailability(string $externalId): PrintfulAvailability
    {
        $variants = collect($this->client()->get("/products/{$externalId}")->json('result.variants', []));

        $regions = $variants
            ->flatMap(fn ($variant) => $variant['availability_regions'] ?? [])
            // EU_LV, EU_ES... are warehouses within the EU entry.
            ->reject(fn ($name, $code) => str_starts_with((string) $code, 'EU_'))
            ->unique()
            ->values()
            ->all();

        return PrintfulAvailability::updateOrCreate(['vendor_external_id' => $externalId], [
            'us_variants' => $variants->filter(fn ($variant) => $this->variantShipsToUs($variant))->count(),
            'total_variants' => $variants->count(),
            'regions' => $regions,
            'checked_at' => now(),
        ]);
    }

    /**
     * Which of a catalog product's variants ship to the US, keyed by
     * vendor SKU. Cached because the storefront asks on every add-to-cart
     * and checkout. When Printful can't be reached the result is empty
     * (unknown) for a few minutes, so an outage there never stops sales.
     *
     * @return array<string, bool>
     */
    public function usAvailability(string $externalId): array
    {
        if (! $this->configured()) {
            return [];
        }

        $key = "printful:us-availability:{$externalId}";

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        try {
            $availability = collect($this->client()->timeout(5)->get("/products/{$externalId}")->json('result.variants', []))
                ->mapWithKeys(fn ($variant) => [(string) ($variant['sku'] ?? $variant['id']) => $this->variantShipsToUs($variant)])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Printful US availability check failed', ['product' => $externalId, 'message' => $e->getMessage()]);
            $availability = [];
        }

        Cache::put($key, $availability, $availability === [] ? now()->addMinutes(5) : now()->addHours(6));

        return $availability;
    }

    /**
     * The real print-area pixel size per placement (front/back/...), so the
     * admin design canvas matches what Printful will actually print instead
     * of a generic guess. All variants of a given catalog product share the
     * same printfile layout, so the first `variant_printfiles` entry is
     * representative of the whole product.
     *
     * @return array<string, array{width: int, height: int, dpi: int}>
     */
    public function getPrintfileTemplate(string $externalId): array
    {
        try {
            $response = $this->client()->get("/mockup-generator/printfiles/{$externalId}");
        } catch (\Throwable) {
            return self::DEFAULT_PLACEMENTS;
        }

        $result = $response->json('result', []);
        $placements = array_keys($result['available_placements'] ?? []);
        $printfiles = collect($result['printfiles'] ?? [])->keyBy('printfile_id');
        $variantPlacements = $result['variant_printfiles'][0]['placements'] ?? [];

        if ($placements === [] || $variantPlacements === []) {
            return self::DEFAULT_PLACEMENTS;
        }

        $templates = [];

        foreach ($placements as $placement) {
            // Only placements the design save endpoint and order mapping
            // support (see DesignCanvasService::PLACEMENTS) — offering e.g.
            // a sleeve tab in the editor would just fail on save.
            if (! in_array($placement, DesignCanvasService::PLACEMENTS, true)) {
                continue;
            }

            $printfile = $printfiles->get($variantPlacements[$placement] ?? null);

            if (! $printfile) {
                continue;
            }

            $templates[$placement] = [
                'width' => (int) $printfile['width'],
                'height' => (int) $printfile['height'],
                'dpi' => (int) ($printfile['dpi'] ?? 300),
            ];
        }

        return $templates !== [] ? $templates : self::DEFAULT_PLACEMENTS;
    }

    /**
     * Maps this app's `design_data` (keyed by our own placement names) to
     * the `files` array Printful's order items expect. Pure/static-shaped
     * on purpose — no HTTP call — so fulfillment can attach a listing's
     * saved artwork to an order without needing a live API round trip.
     *
     * @param  array<string, array{print_file_url?: string|null}>  $designData
     * @return array<int, array{type: string, url: string}>
     */
    public function buildOrderFiles(array $designData): array
    {
        $files = [];

        foreach ($designData as $placement => $data) {
            $url = $data['print_file_url'] ?? null;

            if (blank($url)) {
                continue;
            }

            $files[] = [
                'type' => self::PLACEMENT_FILE_TYPES[$placement] ?? $placement,
                'url' => $url,
            ];
        }

        return $files;
    }

    /**
     * Idempotent pre-check: Printful orders are created with our internal
     * reference as their `external_id`, so this looks the order up by that
     * value before ever creating a new one — the core duplicate-submission
     * guard required by 1_0.txt §5.
     *
     * @return array<string, mixed>|null
     */
    public function findOrderByExternalId(string $internalReference): ?array
    {
        try {
            $response = $this->client()->get("/orders/@{$internalReference}");
        } catch (\Throwable) {
            return null;
        }

        return $response->json('result');
    }

    /**
     * Status + tracking for each of the order's shipments. Printful orders
     * are looked up by our internal reference (their `external_id`).
     *
     * @return array{vendor_status: ?string, packages: list<array{external_order_id: ?string, tracking_number: string, carrier: ?string, tracking_url: ?string}>}|null
     */
    public function getTracking(string $internalReference, ?string $externalOrderId = null): ?array
    {
        $order = $this->findOrderByExternalId($internalReference);

        if (! is_array($order)) {
            return null;
        }

        return [
            'vendor_status' => filled($order['status'] ?? null) ? strtoupper((string) $order['status']) : null,
            'packages' => collect($order['shipments'] ?? [])
                ->filter(fn ($shipment) => filled($shipment['tracking_number'] ?? null))
                ->map(fn ($shipment) => [
                    'external_order_id' => filled($externalOrderId) ? $externalOrderId : null,
                    'tracking_number' => trim((string) $shipment['tracking_number']),
                    'carrier' => $shipment['carrier'] ?? null,
                    'tracking_url' => $shipment['tracking_url'] ?? null,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Items carry a catalog `variant_id` (via `vendor_sku` — this app only
     * ever fetches Printful's Catalog API, never creates Store/Sync
     * products), plus an optional `files` array with any artwork saved
     * against the listing. Printful prints straight onto the catalog blank
     * using those files — no Sync Product step needed.
     *
     * @param  array<int, array{vendor_sku: string, quantity: int, files?: array<int, array{type: string, url: string}>}>  $items
     * @return array<string, mixed>
     */
    public function createOrder(string $internalReference, array $items, array $shippingAddress): array
    {
        $response = $this->client()->post('/orders', [
            'external_id' => $internalReference,
            'recipient' => $shippingAddress,
            'items' => collect($items)->map(fn ($item) => array_filter([
                'variant_id' => $item['vendor_sku'],
                'quantity' => $item['quantity'],
                'files' => $item['files'] ?? [],
            ], fn ($value, $key) => $key !== 'files' || $value !== [], ARRAY_FILTER_USE_BOTH))->all(),
        ]);

        return $response->json('result', []);
    }

    /**
     * Printful's mockup layout templates for a catalog product — a product
     * photo plus where its print area sits on it — so the storefront
     * studio can composite a live mockup in the browser without a
     * (heavily rate-limited) mockup task per change.
     *
     * Returns templates keyed by template id, and which template each
     * Printful variant uses per placement. Empty when Printful can't be
     * reached, in which case the storefront just has no live mockup.
     *
     * @return array{templates: array<int, array<string, mixed>>, variants: array<string, array<string, int>>}
     */
    public function getMockupTemplates(string $catalogProductId): array
    {
        try {
            $result = $this->client()->get("/mockup-generator/templates/{$catalogProductId}")->json('result', []);
        } catch (\Throwable) {
            return ['templates' => [], 'variants' => []];
        }

        $templates = [];
        foreach ($result['templates'] ?? [] as $template) {
            if (empty($template['template_id']) || empty($template['image_url']) || empty($template['template_width']) || empty($template['print_area_width'])) {
                continue;
            }

            $templates[(int) $template['template_id']] = [
                'image_url' => (string) $template['image_url'],
                'background_url' => $template['background_url'] ?? null,
                'background_color' => $template['background_color'] ?? null,
                'template_width' => (int) $template['template_width'],
                'template_height' => (int) $template['template_height'],
                'print_area_width' => (int) $template['print_area_width'],
                'print_area_height' => (int) $template['print_area_height'],
                'print_area_top' => (int) ($template['print_area_top'] ?? 0),
                'print_area_left' => (int) ($template['print_area_left'] ?? 0),
                'is_template_on_front' => (bool) ($template['is_template_on_front'] ?? true),
            ];
        }

        $variants = [];
        foreach ($result['variant_mapping'] ?? [] as $mapping) {
            foreach ($mapping['templates'] ?? [] as $entry) {
                // Some products call their only print area "default"; this
                // app calls it "front" (see PLACEMENT_FILE_TYPES).
                $placement = ($entry['placement'] ?? '') === 'default' ? 'front' : (string) ($entry['placement'] ?? '');

                if (in_array($placement, DesignCanvasService::PLACEMENTS, true) && isset($templates[(int) ($entry['template_id'] ?? 0)])) {
                    $variants[(string) $mapping['variant_id']][$placement] ??= (int) $entry['template_id'];
                }
            }
        }

        // Only templates some variant actually uses are worth shipping to the page.
        $used = array_unique(array_merge([], ...array_map('array_values', array_values($variants))));

        return ['templates' => array_intersect_key($templates, array_flip($used)), 'variants' => $variants];
    }

    /**
     * Starts a Printful mockup-generator task rendering this variant with
     * its saved print files. Each print file already is exactly its
     * placement's print area (see design-studio.js), so it is positioned
     * to fill the whole area.
     *
     * Printful rate-limits this endpoint hard (2–10 tasks a minute), so
     * it is only called on an explicit admin request.
     *
     * @param  array<string, array{print_file_url?: string|null, width?: int, height?: int}>  $designData
     */
    public function createMockupTask(string $catalogProductId, string $variantId, array $designData): string
    {
        $files = [];

        foreach ($designData as $placement => $entry) {
            if (empty($entry['print_file_url']) || empty($entry['width']) || empty($entry['height'])) {
                continue;
            }

            $files[] = [
                'placement' => $placement,
                'image_url' => url($entry['print_file_url']),
                'position' => [
                    'area_width' => (int) $entry['width'],
                    'area_height' => (int) $entry['height'],
                    'width' => (int) $entry['width'],
                    'height' => (int) $entry['height'],
                    'top' => 0,
                    'left' => 0,
                ],
            ];
        }

        $response = $this->client()->post("/mockup-generator/create-task/{$catalogProductId}", [
            'variant_ids' => [(int) $variantId],
            'format' => 'jpg',
            'width' => 1000,
            'files' => $files,
        ]);

        $taskKey = $response->json('result.task_key');

        if (! $taskKey) {
            throw new VendorApiException('Printful did not return a mockup task.');
        }

        return (string) $taskKey;
    }

    /**
     * @return array{status: string, error: ?string, mockups: array<int, array{placement: string, title: string, url: string}>}
     */
    public function getMockupTask(string $taskKey): array
    {
        $result = $this->client()->get('/mockup-generator/task', ['task_key' => $taskKey])->json('result', []);

        $mockups = [];

        foreach ($result['mockups'] ?? [] as $mockup) {
            $placement = (string) ($mockup['placement'] ?? '');
            $label = $mockup['display_name'] ?? ucfirst(str_replace('_', ' ', $placement));

            // Printful's docs show the main image both as a top-level
            // `mockup_url` and only inside `extra[]` — accept either.
            if (! empty($mockup['mockup_url'])) {
                $mockups[] = ['placement' => $placement, 'title' => (string) $label, 'url' => (string) $mockup['mockup_url']];
            }

            foreach ($mockup['extra'] ?? [] as $extra) {
                if (! empty($extra['url'])) {
                    $mockups[] = ['placement' => $placement, 'title' => (string) ($extra['title'] ?? $label), 'url' => (string) $extra['url']];
                }
            }
        }

        return [
            'status' => (string) ($result['status'] ?? 'pending'),
            'error' => filled($result['error'] ?? null) ? (string) $result['error'] : null,
            'mockups' => $mockups,
        ];
    }

    /**
     * Where the store's webhooks go now, if anywhere.
     */
    public function webhookUrl(): ?string
    {
        try {
            return $this->client()->get('/webhooks')->json('result.url');
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Replaces the store's whole webhook configuration.
     *
     * @param  list<int>  $productIds  catalog product IDs
     */
    public function registerStockWebhook(string $url, array $productIds): void
    {
        $this->client()->post('/webhooks', [
            'url' => $url,
            'types' => ['stock_updated'],
            'params' => ['stock_updated' => ['product_ids' => $productIds]],
        ]);
    }

    private function client()
    {
        if (! $this->configured()) {
            throw VendorApiException::notConfigured('Printful');
        }

        return Http::baseUrl(self::BASE_URL)
            ->withToken($this->apiKey())
            ->withHeaders(array_filter(['X-PF-Store-Id' => (string) $this->storeId()], fn ($value) => $value !== ''))
            ->timeout(15)
            ->throw();
    }
}
