<?php

namespace App\Services\Html;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Works out which option pickers a product page shows. Vendors fill in a
 * variant's name, color and size very differently, so this reduces them to
 * at most two pickers that together always lead to exactly one variant:
 *
 *  - color and size           → a Color and a Size picker
 *  - only one of them         → just that picker
 *  - neither, but a name      → the name ("Style")
 *  - anything irregular       → one "Option" button per variant
 *
 * @phpstan-type Row array{id: int, color: string, size: string, name: string, label: string, image: ?string, in_stock: bool}
 * @phpstan-type Option array{label: string, image: ?string, sold_out: bool}
 * @phpstan-type Picker array{heading: string, options: array<string, Option>}
 */
class VariantPicker
{
    private const PLACEHOLDER_NAMES = ['', 'variant', 'default', 'default title', 'option'];

    private const CLOTHING_SIZES = ['xxs', 'xs', 's', 'small', 'm', 'medium', 'l', 'large', 'xl', 'xxl', '2xl', 'xxxl', '3xl', '4xl', '5xl', '6xl'];

    private const MEASUREMENT = '/^(?:[\s\/x×*,.+-]*\d+(?:[.\/]\d+)?\s*(?:cm|mm|m|inch(?:es)?|in|ft|"|pcs?|pack|ml|l|oz|g|kg|lbs?|w)?(?![\p{L}]{2}))+$/iu';

    /**
     * @return array{color: ?Picker, size: ?Picker, variants: array<int, array{color_key: string, size_key: string, color: string, size: string, image: ?string}>}
     */
    public static function for(Product $product): array
    {
        $rows = self::rows($product);

        if ($rows->isEmpty()) {
            return ['color' => null, 'size' => null, 'variants' => []];
        }

        $colorHeading = 'Color';

        if (self::isBlank($rows, 'color')) {
            $colorHeading = 'Style';
            $rows = self::useNamesAsColor($rows);
        }

        if (! self::isRegular($rows)) {
            $colorHeading = 'Option';
            $rows = self::asSingleOptions($rows);
        }

        // Several variants with nothing at all to name them by.
        if ($rows->count() > 1 && self::isBlank($rows, 'color') && self::isBlank($rows, 'size')) {
            $colorHeading = 'Option';
            $rows = $rows->map(fn (array $row, int $index) => [...$row, 'color' => (string) ($index + 1)]);
        }

        // A lone list of measurements belongs in the sorted size picker.
        if (self::isBlank($rows, 'size') && ! self::isBlank($rows, 'color') && $colorHeading !== 'Option'
            && self::heading($rows, 'color', $colorHeading) === 'Size'
            && $rows->unique(fn (array $row) => self::key($row['color']))->count() === $rows->count()) {
            $rows = $rows->map(fn (array $row) => [...$row, 'size' => $row['color'], 'color' => '']);
        }

        // Read before the sizes are tidied, while they still match the labels.
        $sizeHeading = self::heading($rows, 'size', 'Size');
        $rows = self::numberDesigns(self::tidySizes($rows));
        $hasColor = ! self::isBlank($rows, 'color');
        $hasSize = ! self::isBlank($rows, 'size');

        $color = $hasColor ? self::colorPicker($rows, $colorHeading) : null;
        $size = $hasSize ? self::sizePicker($rows, $sizeHeading) : null;

        if ($color && $size && $color['heading'] === $size['heading']) {
            $size['heading'] = 'Option';
        }

        return [
            'color' => $color,
            'size' => $size,
            'variants' => $rows->mapWithKeys(fn (array $row) => [$row['id'] => [
                'color_key' => $row['color_key'],
                'size_key' => self::key($row['size']),
                'color' => $color['options'][$row['color_key']]['label'] ?? '',
                'size' => $row['size'],
                'image' => $row['image']
                    ?? $rows->first(fn (array $other) => $other['color_key'] === $row['color_key'] && $other['image'])['image']
                    ?? $rows->first(fn (array $other) => self::key($other['color']) === self::key($row['color']) && $other['image'])['image']
                    ?? null,
            ]])->all(),
        ];
    }

    /**
     * @return Collection<int, Row>
     */
    private static function rows(Product $product): Collection
    {
        return $product->variants->sortBy('id')->values()->map(function (ProductVariant $variant) use ($product) {
            $name = $variant->optionName();

            // CJ names repeat the product's title: "Water Gun Red".
            if (str_starts_with(self::key($name), self::key($product->title).' ')) {
                $name = trim(mb_substr($name, mb_strlen(trim($product->title))));
            }

            return [
                'id' => $variant->id,
                'color' => trim((string) $variant->color),
                'size' => trim((string) $variant->size) ?: (string) $variant->sizeFromOptionLabel(),
                'name' => in_array(self::key($name), self::PLACEHOLDER_NAMES, true) ? '' : $name,
                'label' => (string) $variant->option_label,
                'image' => $variant->image ?: null,
                'in_stock' => $variant->stock_status !== 'out_of_stock',
            ];
        });
    }

    /**
     * Without any colors, the names tell variants apart — unless they only
     * repeat the size, or are all the same.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, Row>
     */
    private static function useNamesAsColor(Collection $rows): Collection
    {
        $named = $rows->map(function (array $row) {
            $name = $row['size'] === '' ? $row['name'] : preg_replace('~(^|\s*/\s*)'.preg_quote($row['size'], '~').'$~iu', '', $row['name']);

            return [...$row, 'color' => trim((string) $name)];
        });

        $isUseful = self::isBlank($rows, 'size') || $named->unique(fn (array $row) => self::key($row['color']))->count() > 1;

        return $isUseful ? $named : $rows;
    }

    /**
     * Whether color and size are each filled in for every variant or for
     * none, and no third option is needed to tell two variants apart.
     *
     * @param  Collection<int, Row>  $rows
     */
    private static function isRegular(Collection $rows): bool
    {
        foreach (['color', 'size'] as $field) {
            if (! self::isBlank($rows, $field) && $rows->contains(fn (array $row) => $row[$field] === '')) {
                return false;
            }
        }

        // Repeated sizes need a color picker to tell them apart.
        if (self::isBlank($rows, 'color') && ! self::isBlank($rows, 'size')
            && $rows->unique(fn (array $row) => self::key($row['size']))->count() < $rows->count()) {
            return false;
        }

        return $rows->groupBy(fn (array $row) => self::key($row['color']).'|'.self::key($row['size']))
            ->every(fn (Collection $same) => $same->unique(fn (array $row) => self::key($row['name']))->count() === 1);
    }

    /**
     * One option per variant, labelled by color and size where that is
     * enough to tell every variant apart, otherwise by name.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, Row>
     */
    private static function asSingleOptions(Collection $rows): Collection
    {
        $combined = fn (array $row) => implode(' / ', array_filter([$row['color'], $row['size']], fn (string $value) => $value !== ''));
        $isUnique = $rows->every(fn (array $row) => $combined($row) !== '')
            && $rows->unique(fn (array $row) => self::key($combined($row)))->count() === $rows->count();

        return $rows->map(fn (array $row) => [
            ...$row,
            'color' => ($isUnique ? $combined($row) : ($row['name'] ?: $combined($row))) ?: 'Option',
            'size' => '',
        ]);
    }

    /**
     * Vendors mix "XXL" with "2XL" within one product and leave stray dots
     * on shoe sizes ("35."), which would list the same size twice. Left
     * alone if it would make two variants of one color indistinguishable.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, Row>
     */
    private static function tidySizes(Collection $rows): Collection
    {
        $tidied = $rows->map(function (array $row) {
            $size = (string) preg_replace('/^(\d+(?:\.\d+)?)\.$/', '$1', $row['size']);

            if (preg_match('/^(x{2,})l$/i', $size, $match)) {
                $size = strlen($match[1]).'XL';
            }

            return [...$row, 'size' => $size];
        });

        $countOptions = fn (Collection $rows) => $rows->unique(fn (array $row) => self::key($row['color']).'|'.self::key($row['size']))->count();

        return $countOptions($tidied) === $countOptions($rows) ? $tidied : $rows;
    }

    /**
     * AliExpress sellers often give several designs the same color name
     * ("paper cups" three times, each with its own photo). Variants are
     * imported design by design, so a size coming round again within a
     * color starts the next design, which gets an option of its own.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private static function numberDesigns(Collection $rows): Collection
    {
        $designs = [];

        return $rows->map(function (array $row) use (&$designs) {
            $color = self::key($row['color']);
            $size = self::key($row['size']);
            $designs[$color] ??= ['number' => 1, 'sizes' => []];

            if (in_array($size, $designs[$color]['sizes'], true)) {
                $designs[$color] = ['number' => $designs[$color]['number'] + 1, 'sizes' => []];
            }

            $designs[$color]['sizes'][] = $size;
            $number = $designs[$color]['number'];

            return [...$row, 'design' => $number, 'color_key' => $color.($number > 1 ? '#'.$number : '')];
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Picker
     */
    private static function colorPicker(Collection $rows, string $heading): array
    {
        $groups = $rows->groupBy('color_key');
        $images = $groups->map(fn (Collection $group) => $group->first(fn (array $row) => $row['image'])['image'] ?? null);
        $heading = $heading === 'Option' ? $heading : self::heading($rows, 'color', $heading);
        // Photos only help when no two options share one; measurements read
        // better as text either way.
        $showsPhotos = $heading !== 'Size' && $images->filter()->duplicates()->isEmpty();

        return [
            'heading' => $heading,
            'options' => $groups->map(fn (Collection $group, string $key) => [
                'label' => $group[0]['color'].(! $showsPhotos && $group[0]['design'] > 1 ? ' '.$group[0]['design'] : ''),
                'image' => $showsPhotos ? $images[$key] : null,
                'sold_out' => ! $group->contains('in_stock', true),
            ])->all(),
        ];
    }

    /**
     * Clothing sizes run small to large; anything else sorts naturally, so
     * "iPhone 9" comes before "iPhone 11".
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Picker
     */
    private static function sizePicker(Collection $rows, string $heading): array
    {
        // A list of initials (A–Z) has an S, M and L that aren't sizes.
        $isInitials = $rows->contains(fn (array $row) => preg_match('/^[a-z]$/i', $row['size']) && ! in_array(self::key($row['size']), ['s', 'm', 'l'], true));
        $rank = $isInitials ? [] : array_flip(self::CLOTHING_SIZES);

        return [
            'heading' => $heading,
            'options' => $rows->groupBy(fn (array $row) => self::key($row['size']))
                ->sort(fn (Collection $a, Collection $b) => ($rank[self::key($a[0]['size'])] ?? 99) <=> ($rank[self::key($b[0]['size'])] ?? 99)
                    ?: strnatcasecmp($a[0]['size'], $b[0]['size']))
                ->map(fn (Collection $group) => [
                    'label' => $group[0]['size'],
                    'image' => null,
                    'sold_out' => ! $group->contains('in_stock', true),
                ])->all(),
        ];
    }

    /**
     * Vendors put sizes and plug types in whichever field they like, so the
     * heading follows the vendor's own title for the option where the label
     * kept it ("… (Capacity: 10pcs)"), or else what the values are.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private static function heading(Collection $rows, string $field, string $default): string
    {
        $values = $rows->pluck($field);
        $titles = $rows->map(fn (array $row) => preg_match('/\(([^():,]+):(?:.*:)?\s*'.preg_quote($row[$field], '/').'\s*\)\s*$/iu', $row['label'], $match) ? trim($match[1]) : '')->unique();

        return match (true) {
            $titles->count() === 1 && $titles->first() !== '' => $titles->first(),
            $values->contains(fn (string $value) => str_contains($value, ' / ')) => 'Option',
            $values->every(fn (string $value) => preg_match('/\bplug$|^(us|eu|uk|au)$/i', $value) === 1) => 'Plug',
            $values->every(fn (string $value) => preg_match(self::MEASUREMENT, $value) === 1
                || in_array(self::key($value), self::CLOTHING_SIZES, true)) => 'Size',
            default => $default,
        };
    }

    /**
     * @param  Collection<int, Row>  $rows
     */
    private static function isBlank(Collection $rows, string $field): bool
    {
        return $rows->every(fn (array $row) => $row[$field] === '');
    }

    private static function key(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }
}
