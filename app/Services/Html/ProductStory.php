<?php

namespace App\Services\Html;

use App\Models\AppSetting;
use App\Models\Product;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The full-width sections under a product's details. One template, edited by
 * an admin, is shared by every product; each product stores only its content,
 * written in the rich-text editor: every heading (h3) starts a new section.
 * The template's HTML is repeated per section with its placeholders filled
 * in, while its CSS and JavaScript are printed once.
 */
class ProductStory
{
    /** How many sections the AI writes. */
    public const SECTION_COUNT = 3;

    public const MAX_HEADING_LENGTH = 80;

    public const MAX_TEXT_LENGTH = 400;

    /** Bootstrap Icons a section can have, the first being the default. */
    public const ICONS = [
        'stars', 'heart', 'check2-circle', 'shield-check', 'feather', 'droplet', 'lightning-charge', 'brightness-high',
        'moon-stars', 'house-heart', 'cup-hot', 'gift', 'balloon', 'palette', 'flower1', 'tools', 'rulers', 'box-seam',
        'bicycle', 'car-front', 'music-note', 'phone', 'person-arms-up', 'recycle',
    ];

    /** Every piece of sample text is in here, so none of it can reach shoppers. */
    private const SAMPLES = [
        'heading' => '[Your section heading]',
        'text' => '[Write two or three sentences about this benefit.]',
        'point' => '[A short point about it]',
        'highlight' => '[One thing worth pointing out, such as a tip or what makes it different.]',
        'name' => '[Detail]',
        'value' => '[Value]',
        'banner' => '[A short closing line]',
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
     * content was sanitized when saved. Null when there is nothing to show.
     */
    public static function render(Product $product): ?string
    {
        $sections = self::sections($product->page_sections);

        if ($sections === []) {
            return null;
        }

        $template = self::template();

        if (blank($template['html'])) {
            return null;
        }

        $images = array_values(array_filter($product->images ?? []));
        $html = '';

        foreach ($sections as $i => $section) {
            // The first photo is already the big one at the top of the page.
            $image = $section['image'] ?? ($images === [] ? '' : $images[($i + 1) % count($images)]);

            $html .= strtr($template['html'], [
                '{{heading}}' => $section['heading'],
                '{{text}}' => $section['text'],
                '{{icon}}' => 'bi-'.$section['icon'],
                '{{image}}' => e($image),
                '{{image_alt}}' => e($section['image_alt'] ?: $product->title),
                '{{product}}' => e($product->title),
                '{{number}}' => (string) ($i + 1),
            ]);
        }

        return "<style>{$template['css']}</style><div class=\"product-story\">{$html}</div><script>{$template['js']}</script>";
    }

    /**
     * What the editor holds for a product that has no sections yet: one of
     * each kind of content, ready to be written over.
     */
    public static function sampleTemplate(): string
    {
        $sample = self::SAMPLES;
        $section = ['heading' => $sample['heading'], 'text' => $sample['text']];

        return self::toHtml([
            ['icon' => 'stars', ...$section, 'points' => array_fill(0, 3, $sample['point'])],
            ['icon' => 'heart', ...$section, 'highlight' => $sample['highlight']],
            ['icon' => 'rulers', ...$section, 'specifications' => array_fill(0, 3, ['name' => $sample['name'], 'value' => $sample['value']]), 'banner' => $sample['banner']],
        ]);
    }

    /**
     * The plain section added by the editor's "Add a section" button.
     */
    public static function sampleSection(): string
    {
        return self::toHtml([['icon' => self::ICONS[0], 'heading' => self::SAMPLES['heading'], 'text' => self::SAMPLES['text']]]);
    }

    /**
     * The editor's content as it can be saved, without the sections that
     * hold nothing but sample text.
     */
    public static function clean(?string $html): ?string
    {
        $sections = preg_split('/(?=<h3\b)/i', (string) DescriptionSanitizer::sanitizeRich($html)) ?: [];

        $clean = trim(implode('', array_filter($sections, function (string $section): bool {
            $text = DescriptionSanitizer::toPlainText($section);
            $hasSample = Str::contains($text, self::SAMPLES);
            $isOnlySample = $hasSample && trim(str_replace(self::SAMPLES, '', $text)) === '' && ! str_contains($section, '<img');

            return ! $isOnlySample;
        })));

        return $clean !== '' ? $clean : null;
    }

    /**
     * Validation for the editor: half-written samples must not reach shoppers.
     *
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:60000', function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && Str::contains(DescriptionSanitizer::toPlainText(self::clean($value)), self::SAMPLES)) {
                $fail('A page section still has sample text in [brackets]. Write over it, or delete it.');
            }
        }];
    }

    /**
     * @param  array<int, array{icon: string, heading: string, text: string, points?: array<int, string>, highlight?: string, specifications?: array<int, array{name: string, value: string}>, banner?: string}>  $sections  plain text
     */
    public static function toHtml(array $sections): string
    {
        $html = '';

        foreach ($sections as $section) {
            $html .= '<h3 class="bi-'.e($section['icon']).'">'.e($section['heading']).'</h3><p>'.e($section['text']).'</p>';

            if (filled($section['points'] ?? null)) {
                $html .= '<ul>'.implode('', array_map(fn (string $point) => '<li>'.e($point).'</li>', $section['points'])).'</ul>';
            }

            if (filled($section['highlight'] ?? null)) {
                $html .= '<p class="rte-card">'.e($section['highlight']).'</p>';
            }

            if (filled($section['specifications'] ?? null)) {
                $html .= '<table><tbody>'
                    .implode('', array_map(fn (array $row) => '<tr><th>'.e($row['name']).'</th><td>'.e($row['value']).'</td></tr>', $section['specifications']))
                    .'</tbody></table>';
            }

            if (filled($section['banner'] ?? null)) {
                $html .= '<p class="rte-banner"><strong>'.e($section['banner']).'</strong></p>';
            }
        }

        return $html;
    }

    /**
     * Splits saved content at its headings. A section's first picture is
     * taken out of its text to fill the template's photo.
     *
     * @return list<array{icon: string, heading: string, text: string, image: ?string, image_alt: string}>
     */
    private static function sections(?string $html): array
    {
        if (blank($html)) {
            return [];
        }

        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $sections = [];

        foreach (iterator_to_array($dom->getElementsByTagName('div')->item(0)->childNodes) as $node) {
            $isHeading = $node->nodeName === 'h3';

            if ($isHeading || $sections === []) {
                $sections[] = ['icon' => self::ICONS[0], 'heading' => '', 'text' => '', 'image' => null, 'image_alt' => ''];
            }

            $section = &$sections[array_key_last($sections)];

            if ($isHeading) {
                $section['icon'] = self::iconOf($node) ?? $section['icon'];
                $section['heading'] = self::headingHtml($node);
            } else {
                $image = $node->nodeName === 'img' ? $node : ($node instanceof \DOMElement ? $node->getElementsByTagName('img')->item(0) : null);

                if ($image !== null && $section['image'] === null) {
                    $section['image'] = $image->getAttribute('src');
                    $section['image_alt'] = $image->getAttribute('alt');
                    $image->parentNode->removeChild($image);

                    if ($image === $node || ($node->nodeName === 'p' && trim($node->textContent) === '' && $node->getElementsByTagName('img')->length === 0)) {
                        unset($section);

                        continue;
                    }
                }

                $section['text'] .= $dom->saveHTML($node);
            }

            unset($section);
        }

        return array_values(array_filter(
            $sections,
            fn (array $section) => trim(strip_tags($section['heading'].$section['text'], '<img><table><hr>')) !== '' || $section['image'] !== null,
        ));
    }

    private static function iconOf(\DOMElement $heading): ?string
    {
        foreach (self::ICONS as $icon) {
            if (preg_match('/(^|\s)bi-'.preg_quote($icon, '/').'(\s|$)/', $heading->getAttribute('class'))) {
                return $icon;
            }
        }

        return null;
    }

    /**
     * The heading's content; its own color, alignment and animation move to
     * a span, since the template supplies the heading element itself.
     */
    private static function headingHtml(\DOMElement $heading): string
    {
        $html = implode('', array_map(fn (\DOMNode $child) => $heading->ownerDocument->saveHTML($child), iterator_to_array($heading->childNodes)));
        $style = $heading->getAttribute('style');
        $class = trim((string) preg_replace('/(^|\s)bi-[\w-]+/', '', $heading->getAttribute('class')));

        return $style === '' && $class === ''
            ? $html
            : '<span class="'.e($class).'" style="display: block; '.e($style).'">'.$html.'</span>';
    }
}
