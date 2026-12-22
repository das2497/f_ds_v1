<?php

namespace App\Services\Html;

use App\Models\Policy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * A storefront policy page: a super admin's saved version, or the original
 * text from resources/policies until there is one. Every heading (h3) in the
 * content becomes a section listed under "On this page".
 */
class PolicyPage
{
    /** When the original texts were last changed. */
    private const ORIGINAL_UPDATED = '2026-12-22';

    /** @var array<string, array{heading: string, description: string}> */
    private const ORIGINALS = [
        'privacy' => [
            'heading' => 'Privacy Policy',
            'description' => 'What personal information {{store_name}} collects, how we use it, the cookies and analytics we set, who we share data with, and the choices and rights you have.',
        ],
        'terms' => [
            'heading' => 'Terms of Service',
            'description' => 'The terms that apply when you use {{store_name}} — accounts, orders and pricing, payment, shipping, cancellations, acceptable use and liability.',
        ],
        'shipping-refund' => [
            'heading' => 'Shipping & Refund Policy',
            'description' => 'How {{store_name}} ships orders across the USA, our delivery estimates, the 2-hour free cancellation window, and how returns and refunds work.',
        ],
    ];

    /**
     * Sections the product page links to. Found by their wording, so the
     * links still work after a heading is reworded or renumbered.
     *
     * @var array<string, array<string, string>>
     */
    private const LINKED_SECTIONS = [
        'shipping-refund' => [
            'rates' => '/\b(rates?|delivery)\b/i',
            'returns' => '/\b(returns|refunds?)\b/i',
        ],
    ];

    private function __construct(
        public readonly string $slug,
        public readonly string $heading,
        public readonly string $description,
        public readonly string $content,
        public readonly Carbon $updatedAt,
        public readonly bool $isOriginal,
    ) {}

    /**
     * @return array<int, string>
     */
    public static function slugs(): array
    {
        return array_keys(self::ORIGINALS);
    }

    /**
     * @return array<string, string> slug => the page's original name
     */
    public static function names(): array
    {
        return array_map(fn (array $original) => $original['heading'], self::ORIGINALS);
    }

    public static function find(string $slug): self
    {
        $saved = Policy::where('slug', $slug)->first();

        if ($saved !== null) {
            return new self($slug, $saved->heading, $saved->description, $saved->content, $saved->updated_at, false);
        }

        $original = self::ORIGINALS[$slug];

        return new self(
            $slug,
            $original['heading'],
            $original['description'],
            File::get(resource_path("policies/{$slug}.html")),
            Carbon::parse(self::ORIGINAL_UPDATED),
            true,
        );
    }

    /**
     * Store details that can be written into a policy, so it keeps matching
     * what the store really does.
     *
     * @return array<string, string>
     */
    public static function placeholders(): array
    {
        return [
            '{{store_name}}' => (string) config('store.name'),
            '{{support_email}}' => (string) config('store.contact.email'),
            '{{free_shipping_threshold}}' => (string) config('store.free_shipping_threshold'),
            '{{return_window_days}}' => (string) config('store.return_window_days'),
        ];
    }

    /**
     * Validation that stops a mistyped placeholder from reaching shoppers.
     */
    public static function knownPlaceholders(string $attribute, mixed $value, \Closure $fail): void
    {
        preg_match_all('/\{\{.*?\}\}/s', rawurldecode((string) $value), $matches);
        $unknown = array_diff($matches[0], array_keys(self::placeholders()));

        if ($unknown !== []) {
            $fail('"'.Str::limit(strip_tags(reset($unknown)), 40).'" is not a detail that can be filled in. Use one from the list above the form.');
        }
    }

    public function renderedHeading(): string
    {
        return strtr($this->heading, self::placeholders());
    }

    public function renderedDescription(): string
    {
        return strtr($this->description, self::placeholders());
    }

    /**
     * The HTML is ready to print unescaped: it was sanitized when saved.
     *
     * @return array{html: string, sections: array<string, string>}
     */
    public function render(): array
    {
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$this->content.'</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $container = $dom->getElementsByTagName('div')->item(0);
        $sections = [];

        foreach (iterator_to_array($container->getElementsByTagName('h3')) as $heading) {
            $label = preg_replace('/^\d+\.\s+/', '', Str::squish(strtr($heading->textContent, self::placeholders())));

            if ($label === '') {
                continue;
            }

            $id = $this->sectionId($label, $sections);
            $sections[$id] = $label;

            $section = $dom->createElement('h2');
            $section->setAttribute('id', $id);

            foreach (['class', 'style'] as $name) {
                if ($heading->hasAttribute($name)) {
                    $section->setAttribute($name, $heading->getAttribute($name));
                }
            }

            while ($heading->firstChild) {
                $section->appendChild($heading->firstChild);
            }

            $heading->parentNode->replaceChild($section, $heading);
        }

        $html = implode('', array_map(fn (\DOMNode $node) => $dom->saveHTML($node), iterator_to_array($container->childNodes)));
        $values = array_map(e(...), self::placeholders());

        // Saving HTML encodes the braces of a placeholder inside a link.
        foreach ($values as $placeholder => $value) {
            $values[str_replace(['{', '}'], ['%7B', '%7D'], $placeholder)] = $value;
        }

        return ['html' => strtr($html, $values), 'sections' => $sections];
    }

    /**
     * @param  array<string, string>  $taken
     */
    private function sectionId(string $label, array $taken): string
    {
        foreach (self::LINKED_SECTIONS[$this->slug] ?? [] as $id => $pattern) {
            if (! isset($taken[$id]) && preg_match($pattern, $label)) {
                return $id;
            }
        }

        $base = Str::slug($label) ?: 'section';
        $id = $base;

        for ($number = 2; isset($taken[$id]); $number++) {
            $id = "{$base}-{$number}";
        }

        return $id;
    }
}
