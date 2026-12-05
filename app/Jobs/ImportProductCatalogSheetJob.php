<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Services\GoogleSheets\ProductCatalogSheetImporter;
use App\Services\GoogleSheets\ProductSheetImportStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The products page's "Import from Google Sheet", run off the web request:
 * a big sheet (or a CJ sheet, at about one CJ request a second) takes
 * longer than shared hosting lets a page load run, which killed the
 * request with a bare 500.
 *
 * Each run imports for RUN_SECONDS, then queues the next run from the row
 * where it stopped — the cron worker (routes/console.php) gets about 50
 * seconds a minute and kills a job after 60. The import skips rows already
 * imported, so a run that dies part-way and is retried just redoes its
 * own rows harmlessly.
 */
class ImportProductCatalogSheetJob implements ShouldQueue
{
    use Queueable;

    /** Seconds of importing per run, leaving room under the worker's 60s job timeout for one last slow CJ call. */
    public const RUN_SECONDS = 35;

    public int $tries = 3;

    public function __construct(
        public string $runId,
        public string $sheetUrl,
        public int $startRow = 0,
    ) {}

    public function handle(ProductCatalogSheetImporter $importer, ProductSheetImportStatus $status): void
    {
        if (! $status->isCurrentRun($this->runId)) {
            return;
        }

        try {
            $result = $importer->import($this->sheetUrl, startRow: $this->startRow, stopAt: microtime(true) + self::RUN_SECONDS);
        } catch (RuntimeException $e) {
            // The sheet stopped being readable (unshared, deleted, Google
            // down) — an admin-readable reason, so it's shown, not retried.
            $status->fail($this->runId, $e->getMessage());

            return;
        }

        $state = $status->recordRun($this->runId, $result);

        if ($state === null) {
            return;
        }

        if ($result['next_row'] !== null) {
            self::dispatch($this->runId, $this->sheetUrl, $result['next_row']);

            return;
        }

        AuditLog::create([
            'user_id' => $state['user_id'],
            'action' => 'Products Imported from Google Sheet',
            'details' => $state['message'],
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Product sheet import failed.', ['sheet' => $this->sheetUrl, 'row' => $this->startRow, 'error' => $exception?->getMessage()]);

        app(ProductSheetImportStatus::class)->fail(
            $this->runId,
            'The import stopped unexpectedly'.($exception ? " ({$exception->getMessage()})" : '').'. Products imported so far are kept — start the import again to carry on.'
        );
    }
}
