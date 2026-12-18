<?php

namespace App\Console\Commands;

use App\Services\Images\DescriptionImageCleaner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The description editor uploads an image as soon as it's inserted, so one
 * removed again before saving, or left in an abandoned form, belongs to no
 * product. ProductDescriptionImageObserver handles all the other cases.
 */
#[Signature('app:prune-description-images')]
#[Description('Delete uploaded description images that no product uses, past a grace window.')]
class PruneDescriptionImages extends Command
{
    private const GRACE_HOURS = 48;

    public function handle(DescriptionImageCleaner $cleaner): int
    {
        $count = $cleaner->pruneOlderThan(self::GRACE_HOURS);

        $this->info("Deleted {$count} unused description image(s).");

        return self::SUCCESS;
    }
}
