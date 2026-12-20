<?php

namespace App\Services\Images;

use App\Models\Policy;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes images uploaded through the description editor once no product
 * description, page section or policy shows them any more. Only ever touches that one folder.
 */
class DescriptionImageCleaner
{
    public const DIRECTORY = 'products/descriptions';

    /**
     * @return array<int, string> disk-relative paths of the uploaded images the HTML shows
     */
    public function pathsIn(?string $html): array
    {
        preg_match_all('#'.self::DIRECTORY.'/[A-Za-z0-9]+\.webp#', (string) $html, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Skips any image another product or a policy still shows, since descriptions get
     * copied from one product to the next.
     *
     * @param  array<int, string>  $paths
     */
    public function deleteUnused(array $paths): int
    {
        $unused = array_filter($paths, fn (string $path) => ! Product::whereAny(['description', 'page_sections'], 'like', "%{$path}%")->exists()
            && ! Policy::where('content', 'like', "%{$path}%")->exists());

        if ($unused !== []) {
            Storage::disk('public')->delete(array_values($unused));
        }

        return count($unused);
    }

    /**
     * Catches uploads whose product was never saved. The age limit protects
     * images in a form that's still being written.
     */
    public function pruneOlderThan(int $hours): int
    {
        $disk = Storage::disk('public');
        $cutoff = now()->subHours($hours)->getTimestamp();

        return $this->deleteUnused(array_values(array_filter(
            $disk->files(self::DIRECTORY),
            fn (string $path) => $this->pathsIn($path) === [$path] && $disk->lastModified($path) < $cutoff,
        )));
    }
}
