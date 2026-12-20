<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The store's public address: the one saved on the Gateway Settings page,
 * or else APP_URL.
 */
class SiteAddress
{
    public const SETTING = 'store.url';

    public static function url(): string
    {
        return rtrim(AppSetting::get(self::SETTING) ?: (string) config('app.url'), '/');
    }

    /**
     * For links made by scheduled commands and queued jobs, which have no
     * request to take the address from. Pages keep using the address they
     * were opened at, so a mistyped one can't break the site.
     */
    public static function useForConsoleLinks(): void
    {
        try {
            $url = AppSetting::get(self::SETTING);
        } catch (\Throwable) {
            // No database yet, e.g. during the first migration.
            return;
        }

        if (filled($url)) {
            URL::forceRootUrl($url);
            URL::forceScheme(Str::before($url, '://'));
        }
    }
}
