<?php

namespace App\Services\GoogleSheets;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Progress of the one background "Import from Google Sheet" run, kept in
 * the cache so the products page can show it. Only one import runs at a
 * time; a newer one replaces the old record, and any job still queued for
 * the old run sees the id change and stops.
 *
 * @phpstan-type Summary array{created: int, created_by_vendor: array{aliexpress: int, cj: int}, existing: int, skipped: int, new_categories: array<int, string>, cj_unfetched: int, cj_configured: bool}
 * @phpstan-type State array{id: string, sheet_url: string, user_id: int|null, status: string, total_rows: int, rows_done: int, summary: Summary, message: string|null, error: string|null, started_at: string, updated_at: string}
 */
class ProductSheetImportStatus
{
    private const CACHE_KEY = 'products.sheet_import';

    /** With the cron worker running every minute, a live import updates well within this. */
    public const STALE_AFTER_MINUTES = 10;

    /**
     * @return State|null
     */
    public function current(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    /**
     * Queued or running, and still making progress.
     */
    public function isRunning(): bool
    {
        $state = $this->current();

        return $state !== null && $this->isActive($state) && ! $this->isStale($state);
    }

    /**
     * @param  State  $state
     */
    public function isActive(array $state): bool
    {
        return in_array($state['status'], ['queued', 'running'], true);
    }

    /**
     * @param  State  $state
     */
    public function isStale(array $state): bool
    {
        return $this->isActive($state)
            && now()->diffInMinutes($state['updated_at'], true) >= self::STALE_AFTER_MINUTES;
    }

    public function start(string $sheetUrl, int $totalRows, ?int $userId): string
    {
        $id = (string) Str::uuid();

        $this->put([
            'id' => $id,
            'sheet_url' => $sheetUrl,
            'user_id' => $userId,
            'status' => 'queued',
            'total_rows' => $totalRows,
            'rows_done' => 0,
            'summary' => [
                'created' => 0,
                'created_by_vendor' => ['aliexpress' => 0, 'cj' => 0],
                'existing' => 0,
                'skipped' => 0,
                'new_categories' => [],
                'cj_unfetched' => 0,
                'cj_configured' => false,
            ],
            'message' => null,
            'error' => null,
            'started_at' => now()->toIso8601String(),
        ]);

        return $id;
    }

    public function isCurrentRun(string $id): bool
    {
        $state = $this->current();

        return $state !== null && $state['id'] === $id && $this->isActive($state);
    }

    /**
     * Adds one run's counts to the totals; marks the import completed once
     * the importer reports no rows left.
     *
     * @param  array{created: int, created_by_vendor: array{aliexpress: int, cj: int}, existing: int, skipped: int, new_categories: array<int, string>, cj_unfetched: int, cj_configured: bool, next_row: int|null, total_rows: int}  $result
     * @return State|null null when this run has been replaced by a newer import
     */
    public function recordRun(string $id, array $result): ?array
    {
        if (! $this->isCurrentRun($id)) {
            return null;
        }

        $state = $this->current();
        $summary = $state['summary'];

        foreach (['created', 'existing', 'skipped', 'cj_unfetched'] as $field) {
            $summary[$field] += $result[$field];
        }
        foreach (['aliexpress', 'cj'] as $vendor) {
            $summary['created_by_vendor'][$vendor] += $result['created_by_vendor'][$vendor];
        }
        $summary['new_categories'] = array_values(array_unique([...$summary['new_categories'], ...$result['new_categories']]));
        $summary['cj_configured'] = $result['cj_configured'];

        $done = $result['next_row'] === null;

        $state = array_merge($state, [
            'status' => $done ? 'completed' : 'running',
            'total_rows' => $result['total_rows'],
            'rows_done' => $result['next_row'] ?? $result['total_rows'],
            'summary' => $summary,
            'message' => $done ? ProductCatalogSheetImporter::summaryMessage($summary) : null,
        ]);

        $this->put($state);

        return $state;
    }

    public function fail(string $id, string $error): void
    {
        if ($this->isCurrentRun($id)) {
            $this->put(array_merge($this->current(), ['status' => 'failed', 'error' => $error]));
        }
    }

    /**
     * Clears a finished (or stuck) import's message from the products
     * page. A live import is left alone.
     */
    public function dismiss(): void
    {
        if (! $this->isRunning()) {
            Cache::forget(self::CACHE_KEY);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function put(array $state): void
    {
        Cache::put(self::CACHE_KEY, ['updated_at' => now()->toIso8601String()] + $state, now()->addDays(7));
    }
}
