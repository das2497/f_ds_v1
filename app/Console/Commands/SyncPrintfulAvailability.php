<?php

namespace App\Console\Commands;

use App\Models\PrintfulAvailability;
use App\Services\Vendor\PrintfulService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;

/**
 * Keeps the research grid's US shipping badges fresh. Printful only reports
 * regions one product at a time, so each run checks a small batch: it stays
 * far below Printful's 120 requests a minute (which live checkout shares)
 * and doesn't hold up the other scheduled tasks.
 */
#[Signature('app:sync-printful-availability {--all : Check every outdated product now instead of one batch}')]
#[Description('Refresh which Printful catalog products ship to the US.')]
class SyncPrintfulAvailability extends Command
{
    private const BATCH = 25;

    private const MAX_SECONDS = 40;

    private const REFRESH_AFTER_HOURS = 24;

    public function handle(PrintfulService $printful): int
    {
        if (! $printful->configured()) {
            $this->info('Printful is not configured.');

            return self::SUCCESS;
        }

        try {
            $catalogIds = $printful->catalogProductIds();
        } catch (\Throwable $e) {
            $this->error('Could not load the Printful catalog: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($catalogIds === []) {
            return self::SUCCESS;
        }

        PrintfulAvailability::whereNotIn('vendor_external_id', $catalogIds)->delete();

        $fresh = PrintfulAvailability::where('checked_at', '>', now()->subHours(self::REFRESH_AFTER_HOURS))->pluck('vendor_external_id');

        // Shuffled so products that keep failing can't starve the rest.
        $outdated = collect($catalogIds)->diff($fresh)->shuffle();
        $batch = $this->option('all') ? $outdated : $outdated->take(self::BATCH);

        $startedAt = microtime(true);
        $checked = 0;

        foreach ($batch as $externalId) {
            if (! $this->option('all') && microtime(true) - $startedAt > self::MAX_SECONDS) {
                break;
            }

            try {
                $printful->refreshAvailability($externalId);
                $checked++;
            } catch (RequestException $e) {
                $this->warn("Product {$externalId}: HTTP {$e->response->status()}");

                if ($e->response->status() === 429) {
                    break;
                }
            } catch (\Throwable $e) {
                $this->warn("Product {$externalId}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$checked} product(s); ".($outdated->count() - $checked).' still to check.');

        return self::SUCCESS;
    }
}
