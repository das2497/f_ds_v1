<?php

namespace App\Services\Alerts;

use Carbon\CarbonInterface;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Counts failed Google Sheets syncs per day for the daily summary. Every
 * place that syncs already logs its failures, so this listens to the log
 * rather than being called from each of them.
 */
class SheetSyncErrors
{
    private const LOG_PREFIXES = ['Google Sheets sync:', 'Product sheet import failed'];

    public function handle(MessageLogged $event): void
    {
        if ($event->level !== 'error' || ! Str::startsWith($event->message, self::LOG_PREFIXES)) {
            return;
        }

        try {
            Cache::add(self::key(now()), 0, now()->addDays(3));
            Cache::increment(self::key(now()));
        } catch (\Throwable) {
            // Logging must keep working when the cache doesn't.
        }
    }

    public static function countOn(CarbonInterface $day): int
    {
        return (int) Cache::get(self::key($day), 0);
    }

    private static function key(CarbonInterface $day): string
    {
        return 'sheet-sync-errors:'.$day->toDateString();
    }
}
