<?php

namespace Tests\Feature;

use App\Jobs\ImportProductCatalogSheetJob;
use App\Models\User;
use App\Services\GoogleSheets\ProductCatalogSheetImporter;
use App\Services\GoogleSheets\ProductSheetImportStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProductSheetImportJobTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET_URL = 'https://docs.google.com/spreadsheets/d/job-sheet-id-0123456789/edit';

    /**
     * @return array<string, mixed>
     */
    private function runResult(int $created, ?int $nextRow, array $newCategories = []): array
    {
        return [
            'created' => $created,
            'created_by_vendor' => ['aliexpress' => 0, 'cj' => $created],
            'existing' => 1,
            'skipped' => 0,
            'tabs' => [],
            'new_categories' => $newCategories,
            'cj_unfetched' => 0,
            'cj_configured' => true,
            'next_row' => $nextRow,
            'total_rows' => 10,
        ];
    }

    public function test_an_unfinished_run_queues_the_next_one_from_where_it_stopped_and_the_last_one_reports(): void
    {
        Queue::fake();
        $admin = User::factory()->create();
        $status = app(ProductSheetImportStatus::class);
        $runId = $status->start(self::SHEET_URL, 10, $admin->id);

        $importer = Mockery::mock(ProductCatalogSheetImporter::class);
        $importer->shouldReceive('import')
            ->with(self::SHEET_URL, false, 0, Mockery::type('float'))
            ->once()
            ->andReturn($this->runResult(4, 6, ['Pet']));
        $importer->shouldReceive('import')
            ->with(self::SHEET_URL, false, 6, Mockery::type('float'))
            ->once()
            ->andReturn($this->runResult(3, null, ['Pet', 'Pet › Dog Beds']));

        (new ImportProductCatalogSheetJob($runId, self::SHEET_URL))->handle($importer, $status);

        Queue::assertPushed(ImportProductCatalogSheetJob::class, fn ($job) => $job->runId === $runId && $job->startRow === 6);
        $this->assertSame('running', $status->current()['status']);
        $this->assertSame(6, $status->current()['rows_done']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Products Imported from Google Sheet']);

        (new ImportProductCatalogSheetJob($runId, self::SHEET_URL, 6))->handle($importer, $status);

        $state = $status->current();
        $this->assertSame('completed', $state['status']);
        $this->assertSame(10, $state['rows_done']);
        $this->assertSame(7, $state['summary']['created']);
        $this->assertSame(2, $state['summary']['existing']);
        $this->assertSame(['Pet', 'Pet › Dog Beds'], $state['summary']['new_categories']);
        $this->assertStringContainsString('Imported 7 draft products (inactive) — 7 CJ', $state['message']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Products Imported from Google Sheet', 'user_id' => $admin->id]);
        Queue::assertPushed(ImportProductCatalogSheetJob::class, 1);
    }

    public function test_a_sheet_that_stops_being_readable_fails_the_import_with_its_reason(): void
    {
        $status = app(ProductSheetImportStatus::class);
        $runId = $status->start(self::SHEET_URL, 10, null);

        $importer = Mockery::mock(ProductCatalogSheetImporter::class);
        $importer->shouldReceive('import')->andThrow(new RuntimeException("Couldn't open that Google Sheet."));

        (new ImportProductCatalogSheetJob($runId, self::SHEET_URL))->handle($importer, $status);

        $this->assertSame('failed', $status->current()['status']);
        $this->assertSame("Couldn't open that Google Sheet.", $status->current()['error']);
    }

    public function test_a_job_left_over_from_a_replaced_import_does_nothing(): void
    {
        $status = app(ProductSheetImportStatus::class);
        $oldRunId = $status->start(self::SHEET_URL, 10, null);
        $status->start(self::SHEET_URL, 10, null);

        $importer = Mockery::mock(ProductCatalogSheetImporter::class);
        $importer->shouldNotReceive('import');

        (new ImportProductCatalogSheetJob($oldRunId, self::SHEET_URL))->handle($importer, $status);

        $this->assertSame('queued', $status->current()['status']);
    }

    public function test_a_crash_after_all_retries_marks_the_import_stopped(): void
    {
        $status = app(ProductSheetImportStatus::class);
        $runId = $status->start(self::SHEET_URL, 10, null);

        (new ImportProductCatalogSheetJob($runId, self::SHEET_URL, 4))->failed(new RuntimeException('Lock wait timeout'));

        $this->assertSame('failed', $status->current()['status']);
        $this->assertStringContainsString('start the import again to carry on', $status->current()['error']);
    }
}
