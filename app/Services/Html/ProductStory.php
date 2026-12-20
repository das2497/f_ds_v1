<?php

namespace App\Services\Html;

use App\Models\AppSetting;
use App\Models\Product;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The full-width sections under a product's details. One template, edited by
 * an admin, is shared by every product; each product only stores the words.
 * The template's HTML is repeated per section with its placeholders filled
 * in, while its CSS and JavaScript are printed once.
 */
class ProductStory
{
    public const MAX_SECTIONS = 3;

    public const MAX_HEADING_LENGTH = 80;

    public const MAX_TEXT_LENGTH = 400;

    /** Bootstrap Icons a section can have, the first being the default. */
    public const ICONS = [
        'stars', 'heart', 'check2-circle', 'shield-check', 'feather', 'droplet', 'lightning-charge', 'brightness-high',
        'moon-stars', 'house-heart', 'cup-hot', 'gift', 'balloon', 'palette', 'flower1', 'tools', 'rulers', 'box-seam',
        'bicycle', 'car-front', 'music-note', 'phone', 'person-arms-up', 'recycle',
    ];

    /** Part of the template => the file holding its original version. */
    private const PARTS = ['html' => 'section.html', 'css' => 'style.css', 'js' => 'script.js'];

    /**
     * @return array{html: string, css: string, js: string}
     */
    public static function template(): array
    {
        return collect(self::PARTS)
            ->map(fn (string $file, string $part) => AppSetting::get("product_story.{$part}") ?? File::get(resource_path("product-story/{$file}")))
            ->all();
    }

    /**
     * @param  array{html: string, css: string, js: string}|null  $template  null goes back to the original
     */
    public static function saveTemplate(?array $template): void
    {
        foreach (array_keys(self::PARTS) as $part) {
            AppSetting::set("product_story.{$part}", $template[$part] ?? null);
        }
    }

    /**
     * Ready to print unescaped: the template is an admin's own code and the
     * product's words are escaped. Null when there is nothing to show.
     */
    public static function render(Product $product): ?string
    {
        if (blank($product->story_sections)) {
            return null;
        }

        $template = self::template();

        if (blank($template['html'])) {
            return null;
        }

        $images = array_values(array_filter($product->images ?? []));
        $html = '';

        foreach ($product->story_sections as $i => $section) {
            $html .= strtr($template['html'], array_map(e(...), [
                '{{heading}}' => $section['heading'],
                '{{text}}' => $section['text'],
                '{{icon}}' => 'bi-'.$section['icon'],
                // The first photo is already the big one at the top of the page.
                '{{image}}' => $images === [] ? '' : $images[($i + 1) % count($images)],
                '{{product}}' => $product->title,
                '{{number}}' => (string) ($i + 1),
            ]));
        }

        return "<style>{$template['css']}</style><div class=\"product-story\">{$html}</div><script>{$template['js']}</script>";
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'story_sections' => ['nullable', 'array', 'max:'.self::MAX_SECTIONS],
            'story_sections.*.icon' => ['nullable', Rule::in(self::ICONS)],
            'story_sections.*.heading' => ['nullable', 'required_with:story_sections.*.text', 'string', 'max:'.self::MAX_HEADING_LENGTH],
            'story_sections.*.text' => ['nullable', 'required_with:story_sections.*.heading', 'string', 'max:'.self::MAX_TEXT_LENGTH],
        ];
    }

    /**
     * Drops the sections left empty; null when none is filled in.
     *
     * @param  array<int, array{icon?: string|null, heading?: string|null, text?: string|null}>  $sections
     * @return list<array{icon: string, heading: string, text: string}>|null
     */
    public static function normalize(array $sections): ?array
    {
        $filled = [];

        foreach ($sections as $section) {
            $heading = Str::squish($section['heading'] ?? '');
            $text = Str::squish($section['text'] ?? '');

            if ($heading !== '' && $text !== '') {
                $filled[] = ['icon' => $section['icon'] ?? self::ICONS[0], 'heading' => $heading, 'text' => $text];
            }
        }

        return $filled ?: null;
    }
}
