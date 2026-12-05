<?php

namespace App\Console\Commands;

use App\Services\GoogleSheets\ProductCatalogSheetImporter;
use Illuminate\Console\Command;
use RuntimeException;

class ImportProductCatalogSheet extends Command
{
    protected $signature = 'products:import-sheet
                            {sheet : Google Sheets link or spreadsheet ID}
                            {--dry-run : Show what would be imported without saving anything}';

    protected $description = 'Create inactive draft products for every AliExpress- or CJ-linked row of a product catalog Google Sheet.';

    public function handle(ProductCatalogSheetImporter $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $result = $importer->import($this->argument('sheet'), $dryRun);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['tabs'] as $tab => $count) {
            $this->line(sprintf('  %-40s %d', trim($tab), $count));
        }

        if ($result['new_categories'] !== []) {
            $this->line(($dryRun ? 'Would create' : 'Created').' (inactive): '.implode(', ', $result['new_categories']));
        }

        $this->info(($dryRun ? '[Dry run] Would import ' : 'Imported ')
            ."{$result['created']} draft products ({$result['created_by_vendor']['aliexpress']} AliExpress, {$result['created_by_vendor']['cj']} CJ); "
            ."{$result['existing']} already imported; {$result['skipped']} rows skipped (no AliExpress or CJ link).");

        if ($result['cj_unfetched'] > 0) {
            $this->warn("{$result['cj_unfetched']} CJ products have no photos or variants yet — "
                .($result['cj_configured'] ? 'CJ Dropshipping couldn\'t be reached' : 'CJ Dropshipping isn\'t connected (Gateway Settings)')
                .'. Run the import again to retry them.');
        }

        return self::SUCCESS;
    }
}
