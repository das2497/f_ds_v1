<?php

namespace App\Services\GoogleSheets;

use App\Http\Controllers\Admin\PricingSettingsController;
use App\Models\Category;
use App\Models\Product;
use App\Models\Subcategory;
use App\Models\VendorProductCandidate;
use App\Services\Html\DescriptionSanitizer;
use App\Services\Vendor\CJService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a product-research spreadsheet (one tab per shop category, each
 * with a "Product Name" header row and an AliExpress or CJ Dropshipping
 * link somewhere in the row) into inactive draft Products.
 *
 * AliExpress drafts start with no photos or variants — those come
 * afterwards from the edit page's "Fetch from AliExpress" button, which
 * needs the Chrome extension to actually render the page. CJ has an API,
 * so CJ drafts get their photos, description and variant list straight
 * away; the admin then ticks the variants to sell under "Add More
 * Variants" on the edit page. A CJ row whose fetch fails is still created
 * and is fetched again the next time the same sheet is imported.
 *
 * Column positions differ from tab to tab, so headers are matched by
 * name and the link is taken from whichever cell holds one. Rows are
 * keyed by vendor item ID through VendorProductCandidate — the same key
 * the extension's one-click import and CJ Research use — so re-running an
 * import, or importing the same item another way, never creates a
 * duplicate.
 */
class ProductCatalogSheetImporter
{
    private const ALIEXPRESS_LINK_PATTERN = '~https?://((?:[a-z0-9-]+\.)*aliexpress\.(?:com|us))/item/(\d+)\.html~i';

    /**
     * CJ product pages end in "-p-{pid}.html", where the pid is either a
     * long number or (for older listings) a UUID — the greedy slug match
     * takes the last "-p-", so a slug containing "-p-" itself still works.
     */
    private const CJ_LINK_PATTERN = '~https?://((?:www\.)?cjdropshipping\.com)/product/([^\s"?#]*)-p-([A-Za-z0-9-]+)\.html~i';

    /** @var array<string, string> row field => regex its normalized header label must match */
    private const HEADER_PATTERNS = [
        'name' => '/^product name$/',
        'subcategory' => '/^subcategory$/',
        'product_category' => '/^product category$/',
        'average_price' => '/^average retail/',
        'low_price' => '/^retail low/',
        'high_price' => '/^retail high/',
        'cost' => '/^price \(usd\)$/',
    ];

    /** @var array<string, Category|null> lowercased name => category (null = would be created, dry run) */
    private array $categoryCache = [];

    /** @var array<string, Subcategory|null> */
    private array $subcategoryCache = [];

    /** @var array<string, true> "Category" or "Category › Subcategory" labels that didn't exist yet */
    private array $newCategoryLabels = [];

    /** Number of CJ rows (new or retried) left without CJ details after this import. */
    private int $cjUnfetched = 0;

    public function __construct(
        private readonly GoogleSheetsService $sheets,
        private readonly CJService $cj,
    ) {}

    public static function spreadsheetIdFrom(string $urlOrId): ?string
    {
        $urlOrId = trim($urlOrId);

        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_-]+)~', $urlOrId, $matches)) {
            return $matches[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{20,}$~', $urlOrId) ? $urlOrId : null;
    }

    /**
     * Imports the sheet's product rows from `$startRow` on (counted across
     * all tabs, in sheet order). With `$stopAt` (a microtime) it stops at
     * the first row reached after that time — always doing at least one —
     * and `next_row` says where to carry on; it's null once every row is
     * done. That's how ImportProductCatalogSheetJob splits a big sheet into
     * runs short enough for shared hosting's time limits.
     *
     * `cj_unfetched` counts CJ drafts still missing their photos and
     * variants (CJ unreachable or not connected) — importing the same
     * sheet again retries them.
     *
     * @return array{created: int, created_by_vendor: array{aliexpress: int, cj: int}, existing: int, skipped: int, tabs: array<string, int>, new_categories: array<int, string>, cj_unfetched: int, cj_configured: bool, next_row: int|null, total_rows: int}
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function import(string $urlOrId, bool $dryRun = false, int $startRow = 0, ?float $stopAt = null): array
    {
        $tabs = $this->readCatalog($urlOrId);
        $nextRow = null;

        $this->categoryCache = [];
        $this->subcategoryCache = [];
        $this->newCategoryLabels = [];
        $this->cjUnfetched = 0;

        $summary = ['created' => 0, 'created_by_vendor' => ['aliexpress' => 0, 'cj' => 0], 'existing' => 0, 'skipped' => 0, 'tabs' => []];
        /** @var array<int, int> new drafts plus CJ drafts filled in on retry — pushed to the sync Sheet together */
        $createdIds = [];

        // Observers would push every new row/category to the app's own
        // sync Sheet one API call at a time — thousands of calls for a
        // full catalog, far past Google's per-minute quota. Muted here and
        // pushed in bulk afterwards instead, the way sheets:backfill does.
        Model::withoutEvents(function () use ($tabs, $dryRun, $startRow, $stopAt, &$summary, &$createdIds, &$nextRow) {
            $seenItemIds = [];

            foreach ($this->productRows($tabs) as $index => ['tab' => $tabTitle, 'category' => $categoryName, 'columns' => $columns, 'row' => $row, 'title' => $title, 'link' => $link]) {
                if ($index < $startRow) {
                    continue;
                }

                if ($stopAt !== null && $index > $startRow && microtime(true) >= $stopAt) {
                    $nextRow = $index;

                    break;
                }

                $summary['tabs'][$tabTitle] ??= 0;

                if ($link === null) {
                    $summary['skipped']++;

                    continue;
                }

                $key = "{$link['vendor']}:{$link['item_id']}";

                if (isset($seenItemIds[$key])) {
                    $summary['existing']++;

                    continue;
                }

                $seenItemIds[$key] = true;

                if ($existing = $this->existingProduct($link)) {
                    if (! $dryRun && $this->retryCjFetch($existing, $link)) {
                        $createdIds[] = $existing->id;
                    }

                    $summary['existing']++;

                    continue;
                }

                $category = $this->category($categoryName, $dryRun);
                $subcategory = $this->subcategory($category, $categoryName, $this->cell($row, $columns['subcategory'] ?? null), $dryRun);

                if (! $dryRun) {
                    $createdIds[] = $this->createDraft($tabTitle, $row, $columns, $title, $link, $category, $subcategory)->id;
                }

                $summary['created']++;
                $summary['created_by_vendor'][$link['vendor']]++;
                $summary['tabs'][$tabTitle]++;
            }
        });

        if ($createdIds !== []) {
            $this->pushToSyncSheet($createdIds);
        }

        return $summary + [
            'new_categories' => array_keys($this->newCategoryLabels),
            'cj_unfetched' => $this->cjUnfetched,
            'cj_configured' => $this->cj->configured(),
            'next_row' => $nextRow,
            'total_rows' => iterator_count($this->productRows($tabs)),
        ];
    }

    /**
     * How many product rows the sheet has — read up front so the products
     * page can show a background import's progress.
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function productRowCount(string $urlOrId): int
    {
        return iterator_count($this->productRows($this->readCatalog($urlOrId)));
    }

    /**
     * The admin-facing one-paragraph result of an import (or of all the
     * runs of a background import, added together).
     *
     * @param  array{created: int, created_by_vendor: array{aliexpress: int, cj: int}, existing: int, skipped: int, new_categories: array<int, string>, cj_unfetched: int, cj_configured: bool}  $summary
     */
    public static function summaryMessage(array $summary): string
    {
        $vendors = array_filter([
            $summary['created_by_vendor']['aliexpress'] ? "{$summary['created_by_vendor']['aliexpress']} AliExpress" : null,
            $summary['created_by_vendor']['cj'] ? "{$summary['created_by_vendor']['cj']} CJ" : null,
        ]);

        $message = "Imported {$summary['created']} draft products (inactive)".($vendors !== [] ? ' — '.implode(', ', $vendors) : '')
            ."; {$summary['existing']} were already imported, {$summary['skipped']} rows had no AliExpress or CJ link.";

        if ($summary['cj_unfetched'] > 0) {
            $message .= " {$summary['cj_unfetched']} CJ products have no photos or variants yet because "
                .($summary['cj_configured'] ? "CJ Dropshipping couldn't be reached" : "CJ Dropshipping isn't connected under Super Admin > Gateway Settings")
                .' — import the same sheet again to retry them.';
        }

        if ($summary['new_categories'] !== []) {
            $message .= ' New inactive categories: '.count($summary['new_categories']).' — activate them under Categories when ready.';
        }

        return $message;
    }

    /**
     * The vendor item ID of every product row in the sheet, per vendor —
     * what ProductCatalogSheetDeleter matches products against.
     *
     * @return array{aliexpress: array<int, string>, cj: array<int, string>}
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function vendorItemIds(string $urlOrId): array
    {
        $itemIds = ['aliexpress' => [], 'cj' => []];

        foreach ($this->productRows($this->readCatalog($urlOrId)) as ['link' => $link]) {
            if ($link !== null) {
                $itemIds[$link['vendor']][$link['item_id']] = true;
            }
        }

        return array_map(fn ($ids) => array_map('strval', array_keys($ids)), $itemIds);
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     *
     * @throws RuntimeException
     */
    private function readCatalog(string $urlOrId): array
    {
        $spreadsheetId = self::spreadsheetIdFrom($urlOrId);

        if ($spreadsheetId === null) {
            throw new RuntimeException('That doesn\'t look like a Google Sheets link.');
        }

        if (! $this->sheets->canReadSpreadsheets()) {
            throw new RuntimeException('Google Sheets isn\'t configured yet — add the service account under Super Admin > Gateway Settings first.');
        }

        return $this->readTabs($spreadsheetId);
    }

    /**
     * Every row that names a product, on every tab that has a "Product
     * Name" header row; `link` is null when the row has no AliExpress or
     * CJ link.
     *
     * @param  array<string, array<int, array<int, string>>>  $tabs
     * @return \Generator<int, array{tab: string, category: string, columns: array<string, int>, row: array<int, string>, title: string, link: array{vendor: string, item_id: string, url: string}|null}>
     */
    private function productRows(array $tabs): \Generator
    {
        foreach ($tabs as $tabTitle => $rows) {
            $headerIndex = $this->headerRowIndex($rows);

            if ($headerIndex === null) {
                continue;
            }

            $columns = $this->columnIndexes($rows[$headerIndex]);
            $categoryName = $this->categoryName($tabTitle, $rows, $headerIndex);

            foreach (array_slice($rows, $headerIndex + 1) as $row) {
                $title = $this->cell($row, $columns['name'] ?? null);

                if ($title !== '') {
                    yield [
                        'tab' => $tabTitle,
                        'category' => $categoryName,
                        'columns' => $columns,
                        'row' => $row,
                        'title' => $title,
                        'link' => $this->vendorLink($row),
                    ];
                }
            }
        }
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     */
    private function readTabs(string $spreadsheetId): array
    {
        try {
            return $this->sheets->readAllTabs($spreadsheetId);
        } catch (RequestException $e) {
            $status = $e->response->status();

            if (in_array($status, [403, 404], true)) {
                throw new RuntimeException("Couldn't open that Google Sheet. Share it with {$this->sheets->serviceAccountEmail()} (Viewer access is enough) and try again.");
            }

            throw new RuntimeException("Google Sheets returned an error ({$status}) while reading that sheet — try again in a minute.");
        }
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    private function headerRowIndex(array $rows): ?int
    {
        foreach ($rows as $i => $row) {
            foreach ($row as $cell) {
                if ($this->normalizeHeader($cell) === 'product name') {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * First match wins: these tabs also carry a "Category Lists" lookup
     * grid further right with its own "Subcategory" header.
     *
     * @param  array<int, string>  $headerRow
     * @return array<string, int>
     */
    private function columnIndexes(array $headerRow): array
    {
        $columns = [];

        foreach ($headerRow as $i => $label) {
            $normalized = $this->normalizeHeader($label);

            foreach (self::HEADER_PATTERNS as $field => $pattern) {
                if (! isset($columns[$field]) && preg_match($pattern, $normalized)) {
                    $columns[$field] = $i;
                }
            }
        }

        return $columns;
    }

    private function normalizeHeader(string $label): string
    {
        return Str::lower(trim(preg_replace('/\s+/', ' ', $label)));
    }

    /**
     * Prefers the tab's own title cell ("Kitchen & Dining: Product Entry")
     * over the tab name, which in practice is a shortened or misspelled
     * version of it ("Kitchen and dining ").
     *
     * @param  array<int, array<int, string>>  $rows
     */
    private function categoryName(string $tabTitle, array $rows, int $headerIndex): string
    {
        $titleCell = $headerIndex > 0 ? trim($rows[0][0] ?? '') : '';
        $name = trim(preg_replace('/:\s*product entry\s*$/i', '', $titleCell));

        return $name !== '' ? $name : trim($tabTitle);
    }

    /**
     * @param  array<int, string>  $row
     */
    private function cell(array $row, ?int $index): string
    {
        return $index === null ? '' : trim($row[$index] ?? '');
    }

    /**
     * The first AliExpress or CJ link in the row. Tracking and warehouse
     * query strings are dropped — the item ID is all the page needs.
     *
     * @param  array<int, string>  $row
     * @return array{vendor: string, item_id: string, url: string}|null
     */
    private function vendorLink(array $row): ?array
    {
        foreach ($row as $cell) {
            if (preg_match(self::ALIEXPRESS_LINK_PATTERN, $cell, $matches)) {
                return ['vendor' => 'aliexpress', 'item_id' => $matches[2], 'url' => "https://{$matches[1]}/item/{$matches[2]}.html"];
            }

            if (preg_match(self::CJ_LINK_PATTERN, $cell, $matches)) {
                return ['vendor' => 'cj', 'item_id' => $matches[3], 'url' => "https://{$matches[1]}/product/{$matches[2]}-p-{$matches[3]}.html"];
            }
        }

        return null;
    }

    /**
     * @param  array{vendor: string, item_id: string, url: string}  $link
     */
    private function existingProduct(array $link): ?Product
    {
        return Product::with('vendorProductCandidate')
            ->whereHas('vendorProductCandidate', fn ($query) => $query
                ->where('vendor', $link['vendor'])
                ->where('vendor_external_id', $link['item_id'])
            )->first();
    }

    /**
     * New categories start inactive so the storefront menu doesn't fill
     * with empty categories before any of their products are published.
     */
    private function category(string $name, bool $dryRun): ?Category
    {
        $key = Str::lower($name);

        if (! array_key_exists($key, $this->categoryCache)) {
            $category = Category::whereRaw('LOWER(name) = ?', [$key])->first();

            if (! $category) {
                $this->newCategoryLabels[$name] = true;
                $category = $dryRun ? null : Category::create([
                    'name' => $name,
                    'slug' => $this->uniqueSlug(Str::slug($name), fn ($slug) => Category::where('slug', $slug)->exists()),
                    'sort_order' => (int) Category::max('sort_order') + 1,
                    'is_active' => false,
                ]);
            }

            $this->categoryCache[$key] = $category;
        }

        return $this->categoryCache[$key];
    }

    private function subcategory(?Category $category, string $categoryName, string $name, bool $dryRun): ?Subcategory
    {
        if ($name === '') {
            return null;
        }

        $key = Str::lower("{$categoryName}|{$name}");

        if (! array_key_exists($key, $this->subcategoryCache)) {
            $subcategory = $category?->subcategories()->whereRaw('LOWER(name) = ?', [Str::lower($name)])->first();

            if (! $subcategory) {
                $this->newCategoryLabels["{$categoryName} › {$name}"] = true;
                $subcategory = $dryRun || ! $category ? null : $category->subcategories()->create([
                    'name' => $name,
                    'slug' => $this->uniqueSlug(Str::slug($name), fn ($slug) => $category->subcategories()->where('slug', $slug)->exists()),
                    'sort_order' => (int) $category->subcategories()->max('sort_order') + 1,
                    'is_active' => false,
                ]);
            }

            $this->subcategoryCache[$key] = $subcategory;
        }

        return $this->subcategoryCache[$key];
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $columns
     * @param  array{vendor: string, item_id: string, url: string}  $link
     */
    private function createDraft(string $tabTitle, array $row, array $columns, string $title, array $link, ?Category $category, ?Subcategory $subcategory): Product
    {
        $title = Str::limit($title, 255, '');
        $sheetMarker = ['source' => 'google_sheet', 'tab' => $tabTitle, 'row' => $row];
        $categoryHint = Str::limit($this->cell($row, $columns['product_category'] ?? null), 255, '') ?: null;
        $cjDetails = $link['vendor'] === 'cj' ? $this->fetchCjDetails($link['item_id']) : null;

        return DB::transaction(function () use ($row, $columns, $title, $link, $category, $subcategory, $sheetMarker, $categoryHint, $cjDetails) {
            if ($link['vendor'] === 'cj') {
                // updateOrCreate (not firstOrCreate): a CJ Research pick
                // that was never published gets the sheet marker too, so
                // "Delete from Google Sheet" can find the product it backs.
                $candidate = VendorProductCandidate::updateOrCreate(
                    ['vendor' => 'cj', 'vendor_external_id' => $link['item_id']],
                    $this->cjCandidateAttributes($title, $categoryHint, $sheetMarker, $cjDetails, $this->sheetCost($row, $columns)),
                );
            } else {
                $candidate = VendorProductCandidate::firstOrCreate(
                    ['vendor' => 'aliexpress', 'vendor_external_id' => $link['item_id']],
                    [
                        'raw_payload' => $sheetMarker,
                        'title' => $title,
                        'base_cost' => 0,
                        'category_hint' => $categoryHint,
                        'variant_count' => 0,
                        'status' => 'listed',
                    ]
                );
                $candidate->update(['status' => 'listed']);
            }

            return Product::create([
                'category_id' => $category?->id,
                'subcategory_id' => $subcategory?->id,
                'vendor_product_candidate_id' => $candidate->id,
                'source_vendor' => $link['vendor'],
                'source_url' => $link['url'],
                'title' => $title,
                'slug' => $this->uniqueSlug(Str::slug(Str::limit($title, 150, '')), fn ($slug) => Product::where('slug', $slug)->exists()),
                'description' => DescriptionSanitizer::sanitize($cjDetails['description'] ?? null),
                'price' => $link['vendor'] === 'cj'
                    ? $this->cjPrice($cjDetails, $this->sheetCost($row, $columns))
                    // A placeholder only: the sheet's "average retail"
                    // figure is the AliExpress list price, not a selling
                    // price. The edit page's fetch replaces it with cost +
                    // the shop's margin.
                    : $this->placeholderPrice($row, $columns),
                'images' => $cjDetails['image_gallery'] ?? [],
                'is_active' => false,
            ]);
        });
    }

    /**
     * Fills in a CJ draft whose fetch failed on an earlier import. Only
     * empty fields are filled, so anything the admin already changed on
     * the edit page stays as it is.
     *
     * @param  array{vendor: string, item_id: string, url: string}  $link
     * @return bool whether the product was filled in
     */
    private function retryCjFetch(Product $product, array $link): bool
    {
        $candidate = $product->vendorProductCandidate;

        if ($link['vendor'] !== 'cj'
            || ($candidate->raw_payload['source'] ?? null) !== 'google_sheet'
            || array_key_exists('variants', $candidate->raw_payload ?? [])) {
            return false;
        }

        $cjDetails = $this->fetchCjDetails($link['item_id']);

        if ($cjDetails === null) {
            return false;
        }

        $sheetMarker = array_intersect_key($candidate->raw_payload, array_flip(['source', 'tab', 'row']));

        DB::transaction(function () use ($product, $candidate, $cjDetails, $sheetMarker) {
            $candidate->update($this->cjCandidateAttributes($candidate->title, $candidate->category_hint, $sheetMarker, $cjDetails, (float) $candidate->base_cost));

            $product->update(array_filter([
                'images' => empty($product->images) ? $cjDetails['image_gallery'] : null,
                'description' => blank($product->description) ? DescriptionSanitizer::sanitize($cjDetails['description']) : null,
                'price' => $product->variants()->doesntExist() ? $this->cjPrice($cjDetails, 0) : null,
            ], fn ($value) => $value !== null));
        });

        return true;
    }

    /**
     * The product as CJService::getProduct returns it, or null (counted
     * in cjUnfetched) when CJ isn't connected, can't be reached, or has
     * no variants for that pid.
     *
     * @return array<string, mixed>|null
     */
    private function fetchCjDetails(string $pid): ?array
    {
        if (! $this->cj->configured()) {
            $this->cjUnfetched++;

            return null;
        }

        try {
            $details = $this->cj->getProduct($pid);
        } catch (\Throwable $e) {
            Log::warning('Sheet import: CJ product fetch failed.', ['pid' => $pid, 'error' => $e->getMessage()]);
            $details = null;
        }

        if (empty($details['variants'])) {
            $this->cjUnfetched++;

            return null;
        }

        return $details;
    }

    /**
     * Without CJ details the payload is just the sheet marker — no
     * `variants` key, which is how a later import knows to fetch again.
     *
     * @param  array<string, mixed>  $sheetMarker
     * @param  array<string, mixed>|null  $cjDetails
     * @return array<string, mixed>
     */
    private function cjCandidateAttributes(string $title, ?string $categoryHint, array $sheetMarker, ?array $cjDetails, float $sheetCost): array
    {
        return [
            'raw_payload' => ($cjDetails ?? []) + $sheetMarker,
            'title' => $title,
            'base_cost' => $cjDetails['base_cost'] ?? $sheetCost,
            'preview_image_url' => $cjDetails['preview_image_url'] ?? null,
            'category_hint' => $categoryHint ?? ($cjDetails['category_hint'] ?? null),
            'variant_count' => count($cjDetails['variants'] ?? []),
            'status' => 'listed',
        ];
    }

    /**
     * The cheapest variant's cost plus the shop's margin — the same
     * starting price the edit page suggests. Falls back to the sheet's
     * "Price (USD)" column, which on CJ sheets is CJ's cost price.
     *
     * @param  array<string, mixed>|null  $cjDetails
     */
    private function cjPrice(?array $cjDetails, float $sheetCost): float
    {
        $costs = array_filter(array_map(fn ($variant) => (float) ($variant['cost_price'] ?? 0), $cjDetails['variants'] ?? []));
        $cost = $costs !== [] ? min($costs) : $sheetCost;

        return round($cost * (1 + PricingSettingsController::profitMarginPercent() / 100), 2);
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $columns
     */
    private function sheetCost(array $row, array $columns): float
    {
        $amount = preg_replace('/[^0-9.]/', '', $this->cell($row, $columns['cost'] ?? null));

        return is_numeric($amount) ? round((float) $amount, 2) : 0;
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $columns
     */
    private function placeholderPrice(array $row, array $columns): float
    {
        foreach (['average_price', 'low_price', 'high_price'] as $field) {
            $amount = preg_replace('/[^0-9.]/', '', $this->cell($row, $columns[$field] ?? null));

            if (is_numeric($amount)) {
                return round((float) $amount, 2);
            }
        }

        return 0;
    }

    /**
     * @param  callable(string): bool  $taken
     */
    private function uniqueSlug(string $base, callable $taken): string
    {
        $base = $base !== '' ? $base : 'item';
        $slug = $base;
        $i = 1;

        while ($taken($slug)) {
            $slug = "{$base}-".++$i;
        }

        return $slug;
    }

    /**
     * @param  array<int, int>  $productIds
     */
    private function pushToSyncSheet(array $productIds): void
    {
        if (! $this->sheets->configured()) {
            return;
        }

        try {
            if ($this->newCategoryLabels !== []) {
                $this->sheets->syncCategoryLookup();
            }

            Product::with(['category', 'subcategory'])
                ->whereIn('id', $productIds)
                ->chunkById(200, fn ($products) => $this->sheets->bulkUpsertProducts($products));
        } catch (\Throwable $e) {
            Log::error('Google Sheets sync: failed to push imported catalog products.', [
                'count' => count($productIds),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
