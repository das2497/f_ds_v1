<?php

namespace App\Services\Html;

use Illuminate\Support\Str;

/**
 * Allow-list HTML sanitizer shared by anything that stores a rich-text
 * product description. sanitize() is for vendor-supplied HTML (CJ, AliExpress,
 * spreadsheets): a small set of text-formatting tags and no attributes.
 * sanitizeRich() is for admin-authored HTML from the rich-text editor, and
 * also keeps images, tables, links and a short list of checked styles.
 */
class DescriptionSanitizer
{
    private const ALLOWED_TAGS = ['p', 'br', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'u', 'h3', 'h4', 'h5'];

    private const DROP_TAGS = ['script', 'style', 'noscript', 'iframe', 'object', 'embed', 'svg', 'form', 'input', 'button'];

    private const RICH_TAGS = [
        ...self::ALLOWED_TAGS, 's', 'strike', 'sub', 'sup', 'span', 'blockquote', 'hr', 'a', 'img',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
    ];

    private const RICH_CLASSES = [
        'rte-img-left', 'rte-img-center', 'rte-img-right',
        'rte-w-25', 'rte-w-33', 'rte-w-50', 'rte-w-75', 'rte-w-100',
        'rte-table-plain', 'rte-table-striped',
    ];

    /** Ready-made looks and animations from theme.css, usable on any rich tag. */
    private const EFFECT_CLASSES = ['rte-fade-up', 'rte-zoom-in', 'rte-bounce', 'rte-wiggle', 'rte-card', 'rte-banner'];

    private const COLOR_PATTERN = '/^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]+\)|[a-z]+)$/i';

    /** @var array<string, string> style property => pattern its value must match */
    private const RICH_STYLES = [
        'text-align' => '/^(left|center|right|justify)$/i',
        'color' => self::COLOR_PATTERN,
        'background-color' => self::COLOR_PATTERN,
        'line-height' => '/^\d(\.\d+)?$/',
        'margin-bottom' => '/^\d{1,2}px$/',
        'font-weight' => '/^(bold|normal|[1-9]00)$/i',
        'font-style' => '/^(italic|normal)$/i',
        'text-decoration' => '/^(underline|line-through|none)$/i',
        'text-decoration-line' => '/^(underline|line-through|none)$/i',
    ];

    private const BLOCK_TAGS = ['p', 'div', 'ul', 'ol', 'table', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'hr', 'section', 'article'];

    public static function sanitize(?string $html): ?string
    {
        return self::clean($html, rich: false);
    }

    public static function sanitizeRich(?string $html): ?string
    {
        return self::clean($html, rich: true);
    }

    /**
     * Readable one-line text: neighbouring blocks and table cells stay
     * separate words, and entities are decoded.
     */
    public static function toPlainText(?string $html): string
    {
        $spaced = preg_replace('/<(?:br|hr|\/(?:p|div|li|h[1-6]|td|th|tr|blockquote))\b[^>]*>/i', '$0 ', (string) $html);

        return Str::squish(html_entity_decode(strip_tags((string) $spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function clean(?string $html, bool $rich): ?string
    {
        if (blank($html)) {
            return null;
        }

        libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        $container = $dom->getElementsByTagName('div')->item(0);

        if (! $container) {
            return null;
        }

        self::stripDisallowedNodes($container, $rich);

        $clean = '';
        foreach (iterator_to_array($container->childNodes) as $child) {
            $clean .= $dom->saveHTML($child);
        }

        $clean = preg_replace('/(?:<br\s*\/?>\s*){2,}/i', '<br>', $clean) ?? $clean;
        $clean = preg_replace('/<p>(\s|&nbsp;)*<\/p>/i', '', $clean) ?? $clean;
        $clean = preg_replace('/^(?:<br\s*\/?>\s*)+/i', '', $clean) ?? $clean;
        $clean = preg_replace('/(?:<br\s*\/?>\s*)+$/i', '', $clean) ?? $clean;

        if ($rich) {
            // The editor keeps a blank line after a table or image to type on.
            $clean = preg_replace('/(?:\s*<p[^>]*>(?:\s|&nbsp;|<br\s*\/?>)*<\/p>)+\s*$/i', '', $clean) ?? $clean;
        }

        $clean = trim($clean);

        return $clean !== '' ? $clean : null;
    }

    private static function stripDisallowedNodes(\DOMNode $node, bool $rich): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment) {
                $node->removeChild($child);

                continue;
            }

            if (! $child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_TAGS, true)) {
                $node->removeChild($child);

                continue;
            }

            self::stripDisallowedNodes($child, $rich);

            if ($rich) {
                $replacement = self::richReplacementTag($child, $tag);

                if ($replacement !== null) {
                    $child = self::renameElement($child, $replacement);
                    $tag = $replacement;
                }
            }

            if (! in_array($tag, $rich ? self::RICH_TAGS : self::ALLOWED_TAGS, true)) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }

            $kept = $rich ? self::richAttributes($child, $tag) : [];

            foreach (iterator_to_array($child->attributes ?? []) as $attribute) {
                $child->removeAttribute($attribute->name);
            }

            if ($tag === 'img' && ! isset($kept['src'])) {
                $node->removeChild($child);

                continue;
            }

            foreach ($kept as $name => $value) {
                $child->setAttribute($name, $value);
            }
        }
    }

    /**
     * Page headings above h3 belong to the product page itself, and a plain
     * div (what browsers insert for a new line) is a paragraph.
     */
    private static function richReplacementTag(\DOMElement $element, string $tag): ?string
    {
        if ($tag === 'h1' || $tag === 'h2') {
            return 'h3';
        }

        if ($tag === 'h6') {
            return 'h5';
        }

        if ($tag !== 'div') {
            return null;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && in_array(strtolower($child->tagName), self::BLOCK_TAGS, true)) {
                return null;
            }
        }

        return in_array(strtolower($element->parentNode?->nodeName ?? ''), ['p', 'li', 'td', 'th'], true) ? null : 'p';
    }

    private static function renameElement(\DOMElement $element, string $tag): \DOMElement
    {
        $renamed = $element->ownerDocument->createElement($tag);

        foreach (['style', 'class'] as $name) {
            if ($element->hasAttribute($name)) {
                $renamed->setAttribute($name, $element->getAttribute($name));
            }
        }

        while ($element->firstChild) {
            $renamed->appendChild($element->firstChild);
        }

        $element->parentNode->replaceChild($renamed, $element);

        return $renamed;
    }

    /**
     * @return array<string, string>
     */
    private static function richAttributes(\DOMElement $element, string $tag): array
    {
        $attributes = [];

        $allowedClasses = in_array($tag, ['img', 'table'], true) ? [...self::RICH_CLASSES, ...self::EFFECT_CLASSES] : self::EFFECT_CLASSES;
        // A page section's icon sits on its heading.
        if ($tag === 'h3') {
            $allowedClasses = [...$allowedClasses, ...array_map(fn (string $icon) => "bi-{$icon}", ProductStory::ICONS)];
        }
        $classes = array_intersect(preg_split('/\s+/', $element->getAttribute('class')) ?: [], $allowedClasses);
        if ($classes !== []) {
            $attributes['class'] = implode(' ', $classes);
        }

        $style = self::richStyle($element->getAttribute('style'));
        if ($style !== '') {
            $attributes['style'] = $style;
        }

        if ($tag === 'a') {
            $href = trim($element->getAttribute('href'));

            if (preg_match('/^(https?:\/\/|mailto:|tel:|\/|#)/i', $href)) {
                $attributes['href'] = $href;

                if ($element->getAttribute('target') === '_blank') {
                    $attributes['target'] = '_blank';
                    $attributes['rel'] = 'noopener';
                }
            }
        }

        if ($tag === 'img') {
            $src = trim($element->getAttribute('src'));

            if (preg_match('/^(https?:\/\/|\/)/i', $src)) {
                $attributes['src'] = $src;
                $attributes['alt'] = $element->getAttribute('alt');
                $attributes['loading'] = 'lazy';
            }
        }

        if ($tag === 'td' || $tag === 'th') {
            foreach (['colspan', 'rowspan'] as $span) {
                if (preg_match('/^[1-9]\d?$/', $element->getAttribute($span))) {
                    $attributes[$span] = $element->getAttribute($span);
                }
            }
        }

        return $attributes;
    }

    private static function richStyle(string $style): string
    {
        $kept = [];

        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
            $property = strtolower($property);

            if (isset(self::RICH_STYLES[$property]) && preg_match(self::RICH_STYLES[$property], $value)) {
                $kept[] = $property.': '.$value;
            }
        }

        return implode('; ', $kept);
    }
}
