<?php

namespace App\Services\Vendor;

use Illuminate\Support\Facades\Cache;

/**
 * The daily allowance for stock checks beyond each product's daily one.
 * Vendors limit API use per day and orders need it too.
 */
class ExtraStockChecks
{
    public const PER_DAY = 1000;

    /** Webhooks stop here, which leaves the rest for the scheduled checks. */
    public const WEBHOOKS_UP_TO = 600;

    /**
     * Uses one check, if fewer than $limit were used today.
     */
    public static function take(string $vendor, int $limit = self::PER_DAY): bool
    {
        $key = "stock-extra-checks:{$vendor}:".now()->toDateString();

        Cache::add($key, 0, now()->addDays(2));

        if ((int) Cache::get($key) >= $limit) {
            return false;
        }

        Cache::increment($key);

        return true;
    }
}
