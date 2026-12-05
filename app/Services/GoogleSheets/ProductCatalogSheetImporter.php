<?php

namespace App\Services\GoogleSheets;

use App\Models\Category;
use App\Models\Product;
use App\Models\Subcategory;
use App\Models\VendorProductCandidate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a product-research spreadsheet (one tab per shop category, each
 * with a "Product Name" header row and an AliExpress link somewhere in
 * the row) into inactive draft Products with no photos or variants yet —
 * those come afterwards from the edit page's "Fetch from AliExpress"
 * button, which needs the Chrome extension to actually render the page.
 *
 * Column positions differ from tab to tab, so headers are matched by
 * name and the AliExpress link is taken from whichever cell holds one.
 * Rows are keyed by AliExpress item ID through VendorProductCandidate —
 * the same key the extension's one-click import uses — so re-running an
 * import, or importing the same item from the extension, never creates a
 * duplicate.
 */
class ProductCatalogSheetImporter
{
    private const ALIEXPRESS_LINK_PATTERN = '~https?://((?:[a-z0-9-]+\.)*aliexpress\.(?:com|us))/item/(\d+)\.html~i';

    /** @var array<string, string> row field => regex its normalized header label must match */
    private const HEADER_PATTERNS = [
        'name' => '/^product name$/',
        'subcategory' => '/^subcategory$/',
        'product_category' => '/^product category$/',
        'average_price' => '/^average retail/',
        'low_price' => '/^retail low/',
        'high_price' => '/^retail high/',
    ];

    /** @var array<string, Category|null> lowercased name => category (null = would be created, dry run) */
    private array $categoryCache = [];

    /** @var array<string, Subcategory|null> */
    private array $subcategoryCache = [];

    /** @var array<string, true> "Category" or "Category › Subcategory" labels that didn't exist yet */
    private array $newCategoryLabels = [];

    public function __construct(private readonly GoogleSheetsService $sheets) {}

    public static function spreadsheetIdFrom(string $urlOrId): ?string
    {
        $urlOrId = trim($urlOrId);

        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_-]+)~', $urlOrId, $matches)) {
            return $matches[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{20,}$~', $urlOrId) ? $urlOrId : null;
    }

    /**
     * @return array{created: int, existing: int, skipped: int, tabs: array<string, int>, new_categories: array<int, string>}
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function import(string $urlOrId, bool $dryRun = false): array
    {
        $tabs = $this->readCatalog($urlOrId);

        $this->categoryCache = [];
        $this->subcategoryCache = [];
        $this->newCategoryLabels = [];

        $summary = ['created' => 0, 'existing' => 0, 'skipped' => 0, 'tabs' => []];
        $createdIds = [];

        // Observers would push every new row/category to the app's own
        // sync Sheet one API call at a time — thousands of calls for a
        // full catalog, far past Google's per-minute quota. Muted here and
        // pushed in bulk afterwards instead, the way sheets:backfill does.
        Model::withoutEvents(function () use ($tabs, $dryRun, &$summary, &$createdIds) {
            $seenItemIds = [];

            foreach ($this->productRows($tabs) as ['tab' => $tabTitle, 'category' => $categoryName, 'columns' => $columns, 'row' => $row, 'title' => $title, 'link' => $link]) {
                $summary['tabs'][$tabTitle] ??= 0;

                if ($link === null) {
                    $summary['skipped']++;

                    continue;
                }

                if (isset($seenItemIds[$link['item_id']]) || $this->alreadyImported($link['item_id'])) {
                    $summary['existing']++;

                    continue;
                }

                $seenItemIds[$link['item_id']] = true;

                $category = $this->category($categoryName, $dryRun);
                $subcategory = $this->subcategory($category, $categoryName, $this->cell($row, $columns['subcategory'] ?? null), $dryRun);

                if (! $dryRun) {
                    $createdIds[] = $this->createDraft($tabTitle, $row, $columns, $title, $link, $category, $subcategory)->id;
                }

                $summary['created']++;
                $summary['tabs'][$tabTitle]++;
            }
        });

        if ($createdIds !== []) {
            $this->pushToSyncSheet($createdIds);
        }

        return $summary + ['new_categories' => array_keys($this->newCategoryLabels)];
    }

    /**
     * The AliExpress item ID of every product row in the sheet — what
     * ProductCatalogSheetDeleter matches products against.
     *
     * @return array<int, string>
     *
     * @throws RuntimeException with an admin-readable reason when the sheet can't be read
     */
    public function aliExpressItemIds(string $urlOrId): array
    {
        $itemIds = [];

        foreach ($this->productRows($this->readCatalog($urlOrId)) as ['link' => $link]) {
            if ($link !== null) {
                $itemIds[$link['item_id']] = true;
            }
        }

        return array_map('strval', array_keys($itemIds));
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
     * Name" header row; `link` is null when the row has no AliExpress link.
     *
     * @param  array<string, array<int, array<int, string>>>  $tabs
     * @return \Generator<int, array{tab: string, category: string, columns: array<string, int>, row: array<int, string>, title: string, link: array{item_id: string, url: string}|null}>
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
                        'link' => $this->aliExpressLink($row),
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
     * @param  array<int, string>  $row
     * @return array{item_id: string, url: string}|null
     */
    private function aliExpressLink(array $row): ?array
    {
        foreach ($row as $cell) {
            if (preg_match(self::ALIEXPRESS_LINK_PATTERN, $cell, $matches)) {
                // The tracking query string is dropped — the item ID is
                // all the page (and the extension) needs.
                return ['item_id' => $matches[2], 'url' => "https://{$matches[1]}/item/{$matches[2]}.html"];
            }
        }

        return null;
    }

    private function alreadyImported(string $itemId): bool
    {
        return Product::whereHas('vendorProductCandidate', fn ($query) => $query
            ->where('vendor', 'aliexpress')
            ->where('vendor_external_id', $itemId)
        )->exists();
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
     * @param  array{item_id: string, url: string}  $link
     */
    private function createDraft(string $tabTitle, array $row, array $columns, string $title, array $link, ?Category $category, ?Subcategory $subcategory): Product
    {
        $title = Str::limit($title, 255, '');

        return DB::transaction(function () use ($tabTitle, $row, $columns, $title, $link, $category, $subcategory) {
            $candidate = VendorProductCandidate::firstOrCreate(
                ['vendor' => 'aliexpress', 'vendor_external_id' => $link['item_id']],
                [
                    'raw_payload' => ['source' => 'google_sheet', 'tab' => $tabTitle, 'row' => $row],
                    'title' => $title,
                    'base_cost' => 0,
                    'category_hint' => Str::limit($this->cell($row, $columns['product_category'] ?? null), 255, '') ?: null,
                    'variant_count' => 0,
                    'status' => 'listed',
                ]
            );
            $candidate->update(['status' => 'listed']);

            return Product::create([
                'category_id' => $category?->id,
                'subcategory_id' => $subcategory?->id,
                'vendor_product_candidate_id' => $candidate->id,
                'source_vendor' => 'aliexpress',
                'source_url' => $link['url'],
                'title' => $title,
                'slug' => $this->uniqueSlug(Str::slug(Str::limit($title, 150, '')), fn ($slug) => Product::where('slug', $slug)->exists()),
                // A placeholder only: the sheet's "average retail" figure is
                // the AliExpress list price, not a selling price. The edit
                // page's fetch replaces it with cost + the shop's margin.
                'price' => $this->placeholderPrice($row, $columns),
                'images' => [],
                'is_active' => false,
            ]);
        });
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
