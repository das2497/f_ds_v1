<?php

namespace App\Services\Spreadsheets;

use App\Http\Controllers\Admin\PricingSettingsController;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subcategory;
use App\Models\VendorProductCandidate;
use App\Services\GoogleSheets\GoogleSheetsService;
use App\Services\Html\DescriptionSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imports an uploaded workbook laid out like the store's own sync Sheet: a
 * "Products" tab (GoogleSheetsService::PRODUCT_HEADERS) and a "Variants"
 * tab (VARIANT_HEADERS) whose "Product ID" points at a product row's "ID".
 * The IDs are the file's own (usually the vendor's item ID), not database
 * IDs, so every row becomes a new product with its variants.
 *
 * Products are created inactive whatever the "Active" column says — the
 * file carries no photos — so they're reviewed (and given photos, e.g.
 * with "Fetch from AliExpress") before going on sale. A product whose
 * vendor item is already in the store is skipped, so uploading the same
 * file twice creates nothing new.
 */
class ProductSpreadsheetImporter
{
    private const ALIEXPRESS_LINK_PATTERN = '~https?://((?:[a-z0-9-]+\.)*aliexpress\.(?:com|us))/item/(\d+)\.html~i';

    private const CJ_LINK_PATTERN = '~https?://((?:www\.)?cjdropshipping\.com)/product/([^\s"?#]*)-p-([A-Za-z0-9-]+)\.html~i';

    /** @var array<string, string> vendor => SKU prefix for generated SKUs (same as the extension and CJ imports) */
    private const SKU_PREFIXES = ['aliexpress' => 'ALI', 'cj' => 'CJ'];

    /** @var array<string, Category> */
    private array $categoryCache = [];

    /** @var array<string, Subcategory> */
    private array $subcategoryCache = [];

    private int $newCategories = 0;

    public function __construct(
        private readonly XlsxReader $reader,
        private readonly GoogleSheetsService $sheets,
    ) {}

    /**
     * @return array{created: int, variants: int, existing: int, skipped: int, new_categories: int}
     *
     * @throws RuntimeException with an admin-readable reason when the file can't be used
     */
    public function import(string $path): array
    {
        $tabs = $this->reader->readAllTabs($path);
        $products = $this->tab($tabs, 'Products', 'Title');

        if ($products === null) {
            throw new RuntimeException('No "Products" tab with a "Title" column was found in that file. Use the same layout as the store\'s product sheet: a Products tab and a Variants tab.');
        }

        $variantsByProduct = [];

        foreach ($this->tab($tabs, 'Variants', 'Product ID') ?? [] as $variant) {
            if (($variant['product id'] ?? '') !== '') {
                $variantsByProduct[$variant['product id']][] = $variant;
            }
        }

        $this->categoryCache = [];
        $this->subcategoryCache = [];
        $this->newCategories = 0;

        $summary = ['created' => 0, 'variants' => 0, 'existing' => 0, 'skipped' => 0];
        $createdIds = [];

        // The sync Sheet observers would push every row one API call at a
        // time; muted here and pushed in bulk afterwards, as the Google
        // Sheet import does.
        Model::withoutEvents(function () use ($products, $variantsByProduct, &$summary, &$createdIds) {
            $seen = [];

            foreach ($products as $row) {
                $title = Str::limit($row['title'] ?? '', 255, '');

                if ($title === '') {
                    $summary['skipped']++;

                    continue;
                }

                $source = $this->source($row);
                $variantRows = $variantsByProduct[$row['id'] ?? ''] ?? [];
                $seenKey = $source['external_id'] !== null
                    ? "{$source['vendor']}:{$source['external_id']}"
                    : 'title:'.Str::lower($title);

                if (isset($seen[$seenKey]) || $this->alreadyImported($source, $title, $variantRows)) {
                    $summary['existing']++;

                    continue;
                }

                $seen[$seenKey] = true;

                $product = $this->createProduct($row, $title, $source, $variantRows);

                $createdIds[] = $product->id;
                $summary['created']++;
                $summary['variants'] += count($variantRows);
            }
        });

        if ($createdIds !== []) {
            $this->pushToSyncSheet($createdIds);
        }

        return $summary + ['new_categories' => $this->newCategories];
    }

    /**
     * @param  array{created: int, variants: int, existing: int, skipped: int, new_categories: int}  $summary
     */
    public static function summaryMessage(array $summary): string
    {
        $message = "Imported {$summary['created']} draft products (inactive) with {$summary['variants']} variants; {$summary['existing']} were already in the store";
        $message .= $summary['skipped'] > 0 ? ", {$summary['skipped']} rows had no title." : '.';

        if ($summary['new_categories'] > 0) {
            $message .= " New inactive categories: {$summary['new_categories']} — activate them under Categories when ready.";
        }

        return $message;
    }

    /**
     * The tab's rows keyed by lowercased header, found by tab name (case
     * and spacing ignored) or, failing that, by having the given header.
     *
     * @param  array<string, array<int, array<int, string>>>  $tabs
     * @return array<int, array<string, string>>|null
     */
    private function tab(array $tabs, string $name, string $requiredHeader): ?array
    {
        $required = Str::lower($requiredHeader);
        $candidates = collect($tabs)->sortBy(fn ($rows, $title) => Str::lower(trim($title)) === Str::lower($name) ? 0 : 1);

        foreach ($candidates as $title => $rows) {
            if (Str::lower(trim($title)) !== Str::lower($name) && $name === 'Variants') {
                continue;
            }

            $headers = array_map(fn ($label) => Str::lower(trim(preg_replace('/\s+/', ' ', $label))), $rows[0] ?? []);

            if (! in_array($required, $headers, true)) {
                continue;
            }

            $keyed = [];

            foreach (array_slice($rows, 1) as $row) {
                $values = [];

                foreach ($headers as $i => $header) {
                    if ($header !== '' && ! isset($values[$header])) {
                        $values[$header] = trim($row[$i] ?? '');
                    }
                }

                if (array_filter($values, fn ($value) => $value !== '') !== []) {
                    $keyed[] = $values;
                }
            }

            return $keyed;
        }

        return null;
    }

    /**
     * Vendor, vendor item ID and canonical link of a product row. The link
     * decides the item ID when it has one (the same key the Chrome
     * extension and the Google Sheet import use); the row's "ID" is the
     * fallback.
     *
     * @param  array<string, string>  $row
     * @return array{vendor: string, external_id: string|null, sheet_id: string|null, url: string|null}
     */
    private function source(array $row): array
    {
        $url = $row['source url'] ?? '';
        $sheetId = ($row['id'] ?? '') !== '' ? $row['id'] : null;

        if (preg_match(self::ALIEXPRESS_LINK_PATTERN, $url, $matches)) {
            return ['vendor' => 'aliexpress', 'external_id' => $matches[2], 'sheet_id' => $sheetId, 'url' => "https://{$matches[1]}/item/{$matches[2]}.html"];
        }

        if (preg_match(self::CJ_LINK_PATTERN, $url, $matches)) {
            return ['vendor' => 'cj', 'external_id' => $matches[3], 'sheet_id' => $sheetId, 'url' => "https://{$matches[1]}/product/{$matches[2]}-p-{$matches[3]}.html"];
        }

        $vendor = Str::lower($row['source vendor'] ?? '');
        $vendor = match (true) {
            str_contains($vendor, 'aliexpress') => 'aliexpress',
            str_contains($vendor, 'cj') => 'cj',
            default => 'manual',
        };

        return [
            'vendor' => $vendor,
            'external_id' => $vendor !== 'manual' ? $sheetId : null,
            'sheet_id' => $sheetId,
            'url' => filter_var($url, FILTER_VALIDATE_URL) ? Str::limit($url, 2048, '') : null,
        ];
    }

    /**
     * A vendor row is matched by its vendor item ID or link. A row with no
     * vendor item ID (a manual product) has nothing that identifies it for
     * sure, so it also counts as already imported when a manual product
     * has the same title or one of its variant SKUs is already taken.
     *
     * @param  array{vendor: string, external_id: string|null, sheet_id: string|null, url: string|null}  $source
     * @param  array<int, array<string, string>>  $variantRows
     */
    private function alreadyImported(array $source, string $title, array $variantRows): bool
    {
        if ($source['external_id'] !== null) {
            $ids = array_values(array_unique(array_filter([$source['external_id'], $source['sheet_id']])));

            $candidateExists = Product::whereHas('vendorProductCandidate', fn ($query) => $query
                ->where('vendor', $source['vendor'])
                ->whereIn('vendor_external_id', $ids)
            )->exists();

            if ($candidateExists) {
                return true;
            }
        }

        if ($source['url'] !== null && Product::where('source_url', $source['url'])->exists()) {
            return true;
        }

        if ($source['external_id'] !== null) {
            return false;
        }

        $titleExists = Product::where('source_vendor', 'manual')
            ->whereRaw('LOWER(title) = ?', [Str::lower($title)])
            ->exists();

        if ($titleExists) {
            return true;
        }

        $skus = array_values(array_filter(array_map(fn ($variant) => Str::limit(trim($variant['sku'] ?? ''), 100, ''), $variantRows)));

        return $skus !== [] && ProductVariant::whereIn('sku', $skus)->exists();
    }

    /**
     * @param  array<string, string>  $row
     * @param  array{vendor: string, external_id: string|null, sheet_id: string|null, url: string|null}  $source
     * @param  array<int, array<string, string>>  $variantRows
     */
    private function createProduct(array $row, string $title, array $source, array $variantRows): Product
    {
        [$category, $subcategory] = $this->categories($row['category'] ?? '', $row['subcategory'] ?? '');

        return DB::transaction(function () use ($row, $title, $source, $variantRows, $category, $subcategory) {
            $costs = array_filter(array_map(fn ($variant) => $this->amount($variant['cost price'] ?? ''), $variantRows));
            $candidate = null;

            if ($source['external_id'] !== null) {
                $candidate = VendorProductCandidate::updateOrCreate(
                    ['vendor' => $source['vendor'], 'vendor_external_id' => $source['external_id']],
                    [
                        'raw_payload' => ['source' => 'spreadsheet_upload', 'row' => $row],
                        'title' => $title,
                        'base_cost' => $costs !== [] ? min($costs) : 0,
                        'category_hint' => $category?->name,
                        'variant_count' => count($variantRows),
                        'status' => 'listed',
                    ]
                );
            }

            $product = Product::create([
                'category_id' => $category?->id,
                'subcategory_id' => $subcategory?->id,
                'vendor_product_candidate_id' => $candidate?->id,
                'source_vendor' => $source['vendor'],
                'source_url' => $source['url'],
                'title' => $title,
                'slug' => $this->uniqueSlug(Str::slug(Str::limit($title, 150, '')), fn ($slug) => Product::where('slug', $slug)->exists()),
                'description' => DescriptionSanitizer::sanitize(($row['description'] ?? '') !== '' ? nl2br(e($row['description'])) : null),
                'price' => $this->amount($row['price'] ?? '') ?? $this->priceFromVariants($variantRows),
                'compare_at_price' => $this->amount($row['compare at price'] ?? ''),
                'images' => [],
                'is_active' => false,
            ]);

            foreach ($variantRows as $i => $variant) {
                $cost = $this->amount($variant['cost price'] ?? '') ?? 0;

                $product->variants()->create([
                    'sku' => $this->variantSku($variant['sku'] ?? '', $source, $i),
                    'option_label' => Str::limit(($variant['option label'] ?? '') ?: trim(($variant['color'] ?? '').' '.($variant['size'] ?? '')) ?: $title, 255, ''),
                    'color' => Str::limit($variant['color'] ?? '', 100, '') ?: null,
                    'size' => Str::limit($variant['size'] ?? '', 100, '') ?: null,
                    'cost_price' => $cost,
                    'price' => $this->amount($variant['price'] ?? '') ?? $this->withMargin($cost),
                    'stock_status' => Str::lower(str_replace([' ', '-'], '_', $variant['stock status'] ?? '')) === 'out_of_stock' ? 'out_of_stock' : 'in_stock',
                    'is_active' => ! in_array(Str::upper($variant['active'] ?? ''), ['FALSE', 'NO', '0'], true),
                ]);
            }

            return $product;
        });
    }

    /**
     * Matched by name, case ignored; missing ones are created inactive so
     * the storefront menu doesn't fill with empty categories.
     *
     * @return array{0: Category|null, 1: Subcategory|null}
     */
    private function categories(string $categoryName, string $subcategoryName): array
    {
        $categoryName = trim($categoryName);
        $subcategoryName = trim($subcategoryName);

        if ($categoryName === '') {
            return [null, null];
        }

        $key = Str::lower($categoryName);

        $this->categoryCache[$key] ??= Category::whereRaw('LOWER(name) = ?', [$key])->first() ?? $this->createCategory($categoryName);
        $category = $this->categoryCache[$key];

        if ($subcategoryName === '') {
            return [$category, null];
        }

        $subKey = $category->id.'|'.Str::lower($subcategoryName);

        $this->subcategoryCache[$subKey] ??= $category->subcategories()->whereRaw('LOWER(name) = ?', [Str::lower($subcategoryName)])->first()
            ?? $this->createSubcategory($category, $subcategoryName);

        return [$category, $this->subcategoryCache[$subKey]];
    }

    private function createCategory(string $name): Category
    {
        $this->newCategories++;

        return Category::create([
            'name' => $name,
            'slug' => $this->uniqueSlug(Str::slug($name), fn ($slug) => Category::where('slug', $slug)->exists()),
            'sort_order' => (int) Category::max('sort_order') + 1,
            'is_active' => false,
        ]);
    }

    private function createSubcategory(Category $category, string $name): Subcategory
    {
        $this->newCategories++;

        return $category->subcategories()->create([
            'name' => $name,
            'slug' => $this->uniqueSlug(Str::slug($name), fn ($slug) => $category->subcategories()->where('slug', $slug)->exists()),
            'sort_order' => (int) $category->subcategories()->max('sort_order') + 1,
            'is_active' => false,
        ]);
    }

    /**
     * The file's own SKU when it's free, otherwise one generated the way
     * the extension and CJ imports do.
     *
     * @param  array{vendor: string, external_id: string|null, sheet_id: string|null, url: string|null}  $source
     */
    private function variantSku(string $sheetSku, array $source, int $index): string
    {
        $sheetSku = Str::limit(trim($sheetSku), 100, '');

        if ($sheetSku !== '' && ! ProductVariant::where('sku', $sheetSku)->exists()) {
            return $sheetSku;
        }

        $prefix = self::SKU_PREFIXES[$source['vendor']] ?? 'SKU';
        $id = preg_replace('/[^A-Za-z0-9]/', '', $source['external_id'] ?? $source['sheet_id'] ?? '') ?: Str::upper(Str::random(8));

        return $this->uniqueSlug("{$prefix}-{$id}-".($index + 1), fn ($sku) => ProductVariant::where('sku', $sku)->exists());
    }

    /**
     * @param  array<int, array<string, string>>  $variantRows
     */
    private function priceFromVariants(array $variantRows): float
    {
        $prices = array_filter(array_map(fn ($variant) => $this->amount($variant['price'] ?? '') ?? $this->withMargin($this->amount($variant['cost price'] ?? '') ?? 0), $variantRows));

        return $prices !== [] ? min($prices) : 0;
    }

    private function withMargin(float $cost): float
    {
        return round($cost * (1 + PricingSettingsController::profitMarginPercent() / 100), 2);
    }

    /** "$68.98999999999999" => 68.99, blank or text => null */
    private function amount(string $value): ?float
    {
        $number = preg_replace('/[^0-9.]/', '', $value);

        return is_numeric($number) ? round((float) $number, 2) : null;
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
            if ($this->newCategories > 0) {
                $this->sheets->syncCategoryLookup();
            }

            Product::with(['category', 'subcategory'])
                ->whereIn('id', $productIds)
                ->chunkById(200, fn ($products) => $this->sheets->bulkUpsertProducts($products));

            ProductVariant::whereIn('product_id', $productIds)
                ->chunkById(500, fn ($variants) => $this->sheets->bulkUpsertVariants($variants));
        } catch (\Throwable $e) {
            Log::error('Google Sheets sync: failed to push products imported from an uploaded file.', [
                'count' => count($productIds),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
