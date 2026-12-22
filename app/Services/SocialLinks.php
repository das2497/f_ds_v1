<?php

namespace App\Services;

use App\Models\AppSetting;

/**
 * The store's social media profiles, shown in the footer and listed as the
 * Organization's `sameAs` entries. Super admins edit them under
 * Admin → Social Media; until they save once, config/store.php's defaults
 * apply. A blank URL hides that network.
 */
class SocialLinks
{
    public const SETTING = 'store.social_links';

    /**
     * @var array<string, array{label: string, icon: string, placeholder: string}>
     */
    public const NETWORKS = [
        'facebook' => ['label' => 'Facebook', 'icon' => 'bi-facebook', 'placeholder' => 'https://www.facebook.com/yourpage'],
        'instagram' => ['label' => 'Instagram', 'icon' => 'bi-instagram', 'placeholder' => 'https://www.instagram.com/yourname/'],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bi-tiktok', 'placeholder' => 'https://www.tiktok.com/@yourname'],
        'youtube' => ['label' => 'YouTube', 'icon' => 'bi-youtube', 'placeholder' => 'https://www.youtube.com/@yourchannel'],
        'twitter' => ['label' => 'X (Twitter)', 'icon' => 'bi-twitter-x', 'placeholder' => 'https://x.com/yourname'],
    ];

    /**
     * Every network's URL, blank ones included, in NETWORKS order.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        $saved = AppSetting::get(self::SETTING);
        $urls = is_string($saved) ? (json_decode($saved, true) ?: []) : config('store.social', []);

        return collect(self::NETWORKS)
            ->map(fn ($meta, string $network) => trim((string) ($urls[$network] ?? '')))
            ->all();
    }

    /**
     * Only the networks with a URL.
     *
     * @return array<string, string>
     */
    public static function active(): array
    {
        return array_filter(self::all(), 'filled');
    }

    /**
     * @param  array<string, string|null>  $urls
     */
    public static function save(array $urls): void
    {
        $clean = collect(self::NETWORKS)
            ->map(fn ($meta, string $network) => trim((string) ($urls[$network] ?? '')))
            ->all();

        AppSetting::set(self::SETTING, json_encode($clean, JSON_UNESCAPED_SLASHES));
    }
}
