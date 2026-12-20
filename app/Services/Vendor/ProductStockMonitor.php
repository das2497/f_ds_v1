<?php

namespace App\Services\Vendor;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\Alerts\AdminAlerts;
use App\Services\Alerts\StockChanges;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Keeps each vendor product's stock current and, when the admin has turned
 * it on, takes products off sale that their source can't supply. It never
 * puts one back: that is always an admin's decision.
 *
 * A failed check means one of two things. If the source still answers for
 * another product, the problem is this product and it comes off sale at
 * once. If it doesn't, the whole source is down, and its products stay on
 * sale for OUTAGE_GRACE_HOURS in case it recovers.
 *
 * An error of this site itself, such as a database change that was not
 * migrated, says nothing about the product and never takes it off sale.
 */
class ProductStockMonitor
{
    public const VENDORS = ['printful' => 'Printful', 'cj' => 'CJDropshipping', 'aliexpress' => 'AliExpress'];

    public const REASONS = [
        'out_of_stock' => 'Out of stock',
        'not_available' => 'Not available',
        'api_error' => 'API error',
    ];

    public const OUTAGE_GRACE_HOURS = 24;

    /** Just under a day, so two daily checks in a row are enough. */
    private const MISSING_CONFIRM_HOURS = 22;

    private const ENABLED_SETTING = 'stock_monitor.auto_deactivate';

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly AliExpressService $aliExpress,
        private readonly CJService $cj,
        private readonly PrintfulService $printful,
        private readonly AdminAlerts $alerts,
        private readonly StockChanges $changes,
    ) {}

    public static function enabled(): bool
    {
        return AppSetting::get(self::ENABLED_SETTING) === '1';
    }

    public static function setEnabled(bool $enabled): void
    {
        AppSetting::set(self::ENABLED_SETTING, $enabled ? '1' : '0');
    }

    public function configured(string $vendor): bool
    {
        return match ($vendor) {
            'aliexpress' => $this->aliExpress->configured(),
            'cj' => $this->cj->configured(),
            'printful' => $this->printful->configured(),
            default => false,
        };
    }

    /**
     * Checks one product against its source and applies the result. What
     * changed is added to StockChanges, for the caller to send.
     *
     * @return string in_stock, out_of_stock, missing, error, outage, internal or unlinked
     */
    public function check(Product $product): string
    {
        $before = $this->changes->snapshot($product);
        $result = $this->runCheck($product);
        $this->changes->compare($product, $before);

        return $result;
    }

    private function runCheck(Product $product): string
    {
        $product->load('variants', 'vendorProductCandidate');

        if ($this->externalId($product) === null) {
            $this->saveCheck($product, ['stock_checked_at' => now(), 'stock_check_error' => 'No link to the source product, so its stock can\'t be checked.']);

            return 'unlinked';
        }

        try {
            retry(self::ATTEMPTS, fn () => $this->refreshStock($product), 1000, fn (\Throwable $e) => ! $this->isProductMissing($e) && ! $this->isSourceWide($e) && ! $this->isOwnFault($e));
        } catch (\Throwable $e) {
            if ($this->isOwnFault($e)) {
                return $this->handleOwnFault($product, $e);
            }

            return $this->isProductMissing($e) ? $this->handleMissing($product, $e) : $this->handleFailure($product, $e);
        }

        $this->clearOutage($product->source_vendor);

        if ($product->variants()->whereNotNull('vendor_sku')->where('vendor_sku', '!=', '')->doesntExist()) {
            $this->saveCheck($product, [
                'stock_checked_at' => now(),
                'stock_check_error' => 'None of its variants are linked to '.self::VENDORS[$product->source_vendor].', so their stock can\'t be checked.',
                'source_missing_since' => null,
            ]);

            return 'unlinked';
        }

        $this->saveCheck($product, ['stock_checked_at' => now(), 'stock_check_error' => null, 'source_missing_since' => null]);

        $activeVariants = $product->variants()->where('is_active', true);

        if ($activeVariants->doesntExist() || $product->hasStockInActiveVariant()) {
            return 'in_stock';
        }

        $this->deactivate($product, 'out_of_stock', 'every active variant is out of stock');

        return 'out_of_stock';
    }

    /**
     * Why an admin can't put this product on sale right now: the next check
     * would only take it down again. Null when it can be activated.
     */
    public function activationBlocker(Product $product): ?string
    {
        if (! self::enabled() || ! isset(self::VENDORS[$product->source_vendor])) {
            return null;
        }

        $source = self::VENDORS[$product->source_vendor];

        return match (true) {
            $this->outageExpired($product->source_vendor) => "\"{$product->title}\" can't be Active: {$source} hasn't been reachable for over ".self::OUTAGE_GRACE_HOURS.' hours.',
            $product->source_missing_since !== null => "\"{$product->title}\" can't be Active: {$source} no longer offers it.",
            $product->stock_check_error !== null && $product->auto_deactivated_reason === 'api_error' => "\"{$product->title}\" can't be Active: its last {$source} check failed ({$product->stock_check_error}). Use \"Check again\" first.",
            $product->hasActiveVariant() && ! $product->hasStockInActiveVariant() => "\"{$product->title}\" can't be Active: every active variant is out of stock at {$source}.",
            default => null,
        };
    }

    /**
     * @return array{since: Carbon, message: string}|null
     */
    public function outage(string $vendor): ?array
    {
        $outage = json_decode((string) AppSetting::get($this->outageKey($vendor)), true);

        return is_array($outage) ? ['since' => Carbon::parse($outage['since']), 'message' => $outage['message']] : null;
    }

    public function recordOutage(string $vendor, string $message): void
    {
        $since = $this->outage($vendor)['since'] ?? null;

        if ($since === null) {
            $since = now();
            AuditLog::record('Product Source Unreachable', self::VENDORS[$vendor].": {$message}");
            $this->alerts->vendorUnreachable($vendor, $message);
        }

        AppSetting::set($this->outageKey($vendor), json_encode(['since' => $since->toIso8601String(), 'message' => Str::limit($message, 500)]));
    }

    /**
     * Once an outage outlasts the grace period, nothing from that source
     * can be trusted to be in stock any more.
     */
    public function enforceOutage(string $vendor): int
    {
        if (! self::enabled() || ! $this->outageExpired($vendor)) {
            return 0;
        }

        $message = self::VENDORS[$vendor].' could not be reached for over '.self::OUTAGE_GRACE_HOURS.' hours: '.$this->outage($vendor)['message'];
        $count = 0;

        foreach (Product::where('source_vendor', $vendor)->where('is_active', true)->has('variants')->lazyById(100) as $product) {
            $this->saveCheck($product, ['stock_check_error' => $message]);
            $this->deactivate($product, 'api_error', $message);
            $count++;
        }

        return $count;
    }

    private function outageExpired(string $vendor): bool
    {
        $outage = $this->outage($vendor);

        return $outage !== null && $outage['since']->lte(now()->subHours(self::OUTAGE_GRACE_HOURS));
    }

    private function clearOutage(string $vendor): void
    {
        if ($this->outage($vendor) !== null) {
            AppSetting::set($this->outageKey($vendor), '');
            AuditLog::record('Product Source Reachable Again', self::VENDORS[$vendor]);
        }
    }

    private function outageKey(string $vendor): string
    {
        return "stock_monitor.outage.{$vendor}";
    }

    private function externalId(Product $product): ?string
    {
        if ($product->source_vendor === 'aliexpress') {
            return AliExpressService::productIdFor($product);
        }

        $candidate = $product->vendorProductCandidate;

        return $candidate?->vendor === $product->source_vendor && filled($candidate->vendor_external_id)
            ? (string) $candidate->vendor_external_id
            : null;
    }

    private function refreshStock(Product $product): void
    {
        if ($product->source_vendor === 'aliexpress') {
            $summary = $this->aliExpress->syncProductVariants($product);

            if ($summary['switched'] !== []) {
                AuditLog::record('Product Source Switched', "\"{$product->title}\" (#{$product->id}): ".implode('; ', $summary['switched']));
            }

            return;
        }

        $stock = $product->source_vendor === 'cj'
            ? $this->cj->stockByVendorSku($this->externalId($product))
            : $this->printful->stockByVendorSku($this->externalId($product));

        foreach ($product->variants as $variant) {
            if (blank($variant->vendor_sku)) {
                continue;
            }

            // A linked variant the source no longer lists can't be ordered.
            $available = $stock[$variant->vendor_sku] ?? 0;

            $variant->update([
                'stock_status' => $available > 0 ? 'in_stock' : 'out_of_stock',
                'stock_quantity' => is_int($available) && $product->source_vendor === 'cj' ? $available : null,
            ]);
        }
    }

    private function handleMissing(Product $product, \Throwable $e): string
    {
        // "Not found" is still an answer, so the source itself is up.
        $this->clearOutage($product->source_vendor);
        $this->saveCheck($product, [
            'stock_checked_at' => now(),
            'stock_check_error' => null,
            'source_missing_since' => $product->source_missing_since ?? now(),
        ]);

        if ($product->source_missing_since->lte(now()->subHours(self::MISSING_CONFIRM_HOURS))) {
            $this->deactivate($product, 'not_available', $e->getMessage());
        }

        return 'missing';
    }

    private function handleOwnFault(Product $product, \Throwable $e): string
    {
        report($e);

        // A QueryException's own message also holds the query and its values.
        $message = Str::limit(($e instanceof QueryException ? $e->getPrevious() : null)?->getMessage() ?? $e->getMessage(), 300);

        $this->saveCheck($product, ['stock_check_error' => "This site had an error of its own: {$message}"]);
        $this->alerts->stockChecksBroken($message);

        return 'internal';
    }

    private function handleFailure(Product $product, \Throwable $e): string
    {
        $message = Str::limit($e->getMessage(), 500);
        Log::warning('Product stock check failed', ['product_id' => $product->id, 'vendor' => $product->source_vendor, 'message' => $message]);

        if ($this->isSourceWide($e) || ! $this->sourceAnswers($product)) {
            $this->saveCheck($product, []);
            $this->recordOutage($product->source_vendor, $message);

            return 'outage';
        }

        $this->clearOutage($product->source_vendor);
        $this->saveCheck($product, ['stock_check_error' => $message]);
        $this->deactivate($product, 'api_error', $message);

        return 'error';
    }

    /**
     * Asks the source about another product that was fine last time.
     */
    private function sourceAnswers(Product $failed): bool
    {
        $control = Product::where('source_vendor', $failed->source_vendor)
            ->whereKeyNot($failed->id)
            ->whereNotNull('stock_checked_at')
            ->whereNull('stock_check_error')
            ->whereNull('source_missing_since')
            ->with('vendorProductCandidate')
            ->latest('stock_checked_at')
            ->first();

        if ($control === null) {
            return false;
        }

        try {
            $externalId = $this->externalId($control);

            match ($control->source_vendor) {
                'aliexpress' => $this->aliExpress->getProduct($externalId),
                'cj' => $this->cj->stockByVendorSku($externalId),
                'printful' => $this->printful->stockByVendorSku($externalId),
            };
        } catch (\Throwable $e) {
            return $this->isProductMissing($e);
        }

        return true;
    }

    private function isProductMissing(\Throwable $e): bool
    {
        return $e instanceof VendorApiException && $e->productMissing;
    }

    private function isOwnFault(\Throwable $e): bool
    {
        return $e instanceof \PDOException || $e instanceof \Error || $e instanceof \ErrorException;
    }

    private function isSourceWide(\Throwable $e): bool
    {
        return ($e instanceof VendorApiException && $e->sourceWide)
            || ($e instanceof RequestException && in_array($e->response->status(), [401, 403, 429], true));
    }

    /**
     * Saved without touching updated_at, which the sitemap reports to
     * search engines as the last time the page changed. An attempt later
     * than the last completed check means it failed.
     *
     * @param  array<string, mixed>  $values
     */
    private function saveCheck(Product $product, array $values): void
    {
        Product::withoutTimestamps(fn () => $product->update(['stock_attempted_at' => $values['stock_checked_at'] ?? now()] + $values));
    }

    /**
     * A product the monitor already took down only has its reason brought
     * up to date; one an admin turned off is left alone.
     */
    private function deactivate(Product $product, string $reason, string $details): void
    {
        if (! self::enabled() || (! $product->is_active && $product->auto_deactivated_reason === null)) {
            return;
        }

        if ($product->is_active) {
            $product->update(['is_active' => false, 'auto_deactivated_reason' => $reason, 'auto_deactivated_at' => now()]);
            AuditLog::record('Product Auto-Deactivated', "\"{$product->title}\" (#{$product->id}): ".self::REASONS[$reason]." — {$details}");
            $this->changes->deactivated($product, self::REASONS[$reason]);
        } elseif ($product->auto_deactivated_reason !== $reason) {
            $product->update(['auto_deactivated_reason' => $reason]);
        }
    }
}
