<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

#[Fillable(['slot', 'eyebrow', 'title', 'body', 'link_label', 'link_url', 'image_path', 'background_color', 'text_color'])]
class HomepageHeroPanel extends Model
{
    public const SLOT_MAIN = 'main';

    public const SLOT_PROMO_TOP = 'promo_top';

    public const SLOT_PROMO_BOTTOM = 'promo_bottom';

    /**
     * What each slot shows until an admin saves it, including the bundled
     * image it falls back to while no image has been uploaded.
     *
     * @var array<string, array{label: string, eyebrow: string, title: string, body: ?string, link_label: string, link_url: string, background_color: string, text_color: string, default_image: string}>
     */
    public const DEFAULTS = [
        self::SLOT_MAIN => [
            'label' => 'Main banner',
            'eyebrow' => 'A world of smart finds',
            'title' => "Smart finds.\nAll in one place.",
            'body' => 'Discover handpicked products across the Shobley family of stores.',
            'link_label' => 'Explore our stores',
            'link_url' => '/products',
            'background_color' => '#E3ECFB',
            'text_color' => '#172554',
            'default_image' => 'images/hero/hero-main.jpg',
        ],
        self::SLOT_PROMO_TOP => [
            'label' => 'Top promo card',
            'eyebrow' => 'Holiday season',
            'title' => 'Christmas deals',
            'body' => null,
            'link_label' => 'Shop festive finds',
            'link_url' => '/products?deals=1',
            'background_color' => '#6E1F27',
            'text_color' => '#FFFFFF',
            'default_image' => 'images/hero/hero-holiday.jpg',
        ],
        self::SLOT_PROMO_BOTTOM => [
            'label' => 'Bottom promo card',
            'eyebrow' => 'Pet store',
            'title' => "Happy paws.\nHappy days.",
            'body' => null,
            'link_label' => 'Shop pet favorites',
            'link_url' => '/products?q=pet',
            'background_color' => '#E3ECFB',
            'text_color' => '#172554',
            'default_image' => 'images/hero/hero-pets.jpg',
        ],
    ];

    /**
     * Every slot in display order: the saved panel, or an unsaved one filled
     * with that slot's defaults.
     *
     * @return Collection<string, self>
     */
    public static function allSlots(): Collection
    {
        $saved = self::all()->keyBy('slot');

        return collect(array_keys(self::DEFAULTS))->mapWithKeys(fn (string $slot): array => [
            $slot => $saved->get($slot) ?? self::defaultFor($slot),
        ]);
    }

    public static function defaultFor(string $slot): self
    {
        $defaults = self::DEFAULTS[$slot];

        return new self([
            'slot' => $slot,
            'eyebrow' => $defaults['eyebrow'],
            'title' => $defaults['title'],
            'body' => $defaults['body'],
            'link_label' => $defaults['link_label'],
            'link_url' => $defaults['link_url'],
            'background_color' => $defaults['background_color'],
            'text_color' => $defaults['text_color'],
        ]);
    }

    public function label(): string
    {
        return self::DEFAULTS[$this->slot]['label'];
    }

    public function isMain(): bool
    {
        return $this->slot === self::SLOT_MAIN;
    }

    public function imageUrl(): string
    {
        return $this->image_path
            ? asset('storage/'.$this->image_path)
            : asset(self::DEFAULTS[$this->slot]['default_image']);
    }

    /**
     * Relative links ("/products") resolve against the site; full URLs pass through.
     */
    public function linkHref(): string
    {
        return $this->link_url ? url($this->link_url) : route('products.index');
    }
}
