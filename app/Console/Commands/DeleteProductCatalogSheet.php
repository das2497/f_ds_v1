<?php

namespace App\Console\Commands;

use App\Services\GoogleSheets\ProductCatalogSheetDeleter;
use Illuminate\Console\Command;
use RuntimeException;

class DeleteProductCatalogSheet extends Command
{
    protected $signature = 'products:delete-sheet
                            {sheet : Google Sheets link or spreadsheet ID}
                            {--include-active : Also delete products that are currently Active}
                            {--dry-run : Only show how many products would be deleted}
                            {--force : Delete without asking for confirmation}';

    protected $description = 'Delete the products a product catalog Google Sheet import created (inactive ones only, unless --include-active).';

    public function handle(ProductCatalogSheetDeleter $deleter): int
    {
        try {
            $matches = $deleter->matches($this->argument('sheet'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $includeActive = (bool) $this->option('include-active');
        $productIds = $includeActive ? [...$matches['inactive'], ...$matches['active']] : $matches['inactive'];

        $this->line(count($matches['inactive']).' inactive and '.count($matches['active']).' active products were imported from this sheet.');

        if (! $includeActive && $matches['active'] !== []) {
            $this->line('Active ones are kept — pass --include-active to delete them too.');
        }

        if ($productIds === []) {
            $this->info('Nothing to delete.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info('[Dry run] Would delete '.count($productIds).' products.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete '.count($productIds).' products? This cannot be undone.')) {
            $this->line('Cancelled — nothing was deleted.');

            return self::SUCCESS;
        }

        $this->info('Deleted '.$deleter->delete($productIds).' products.');

        return self::SUCCESS;
    }
}
