<?php

namespace App\Services\Images;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Recognises the same photo after it has been resized and re-encoded —
 * e.g. a vendor's photo and the copy of it stored when the product was
 * imported. Each photo is reduced to a tiny thumbnail whose pixels are
 * compared.
 */
class ImageFingerprint
{
    private const SIDE = 32;

    /** The most two copies of one photo may differ, on a 0–255 scale. */
    private const SAME_PHOTO = 4.0;

    /** How much worse every other photo must be for a match to be certain. */
    private const CLEAR_LEAD = 2.0;

    /**
     * The key of the photo that shows the same picture as $url, or null
     * when none does, two are too alike to tell, or a photo can't be read.
     *
     * @param  array<array-key, ?string>  $candidateUrls
     */
    public function match(?string $url, array $candidateUrls): int|string|null
    {
        $photo = $this->pixels($url);

        if ($photo === null || $candidateUrls === []) {
            return null;
        }

        $distances = [];

        foreach ($candidateUrls as $key => $candidateUrl) {
            $candidate = $this->pixels($candidateUrl);

            if ($candidate === null) {
                return null;
            }

            $distances[$key] = $this->distance($photo, $candidate);
        }

        asort($distances);
        $best = array_key_first($distances);
        $closest = array_shift($distances);
        $runnerUp = array_shift($distances);

        if ($closest > self::SAME_PHOTO || ($runnerUp !== null && $runnerUp < max(1.0, $closest) * self::CLEAR_LEAD)) {
            return null;
        }

        return $best;
    }

    /**
     * Mean difference per color channel.
     */
    private function distance(string $a, string $b): float
    {
        $total = 0;

        for ($i = 0, $length = strlen($a); $i < $length; $i++) {
            $total += abs(ord($a[$i]) - ord($b[$i]));
        }

        return $total / $length;
    }

    /**
     * The photo's thumbnail as raw RGB bytes. Failures aren't cached, so an
     * unreachable host is simply tried again next time.
     */
    private function pixels(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $cacheKey = 'image_fingerprint:'.sha1($url);
        $cached = Cache::get($cacheKey);

        if (is_string($cached)) {
            return base64_decode($cached);
        }

        $pixels = $this->thumbnail($this->contents($url));

        if ($pixels !== null) {
            Cache::put($cacheKey, base64_encode($pixels), now()->addDays(30));
        }

        return $pixels;
    }

    private function contents(string $url): ?string
    {
        $storageUrl = rtrim(Storage::disk('public')->url(''), '/').'/';

        if (str_starts_with($url, $storageUrl)) {
            return Storage::disk('public')->get(rawurldecode(substr($url, strlen($storageUrl))));
        }

        try {
            $response = Http::timeout(15)->get(str_starts_with($url, '//') ? 'https:'.$url : $url);

            return $response->successful() ? $response->body() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function thumbnail(?string $contents): ?string
    {
        $image = blank($contents) ? false : @imagecreatefromstring($contents);

        if ($image === false) {
            return null;
        }

        $thumbnail = imagecreatetruecolor(self::SIDE, self::SIDE);
        imagefill($thumbnail, 0, 0, (int) imagecolorallocate($thumbnail, 255, 255, 255));
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, self::SIDE, self::SIDE, imagesx($image), imagesy($image));

        $pixels = '';

        for ($y = 0; $y < self::SIDE; $y++) {
            for ($x = 0; $x < self::SIDE; $x++) {
                $color = imagecolorat($thumbnail, $x, $y);
                $pixels .= chr(($color >> 16) & 0xFF).chr(($color >> 8) & 0xFF).chr($color & 0xFF);
            }
        }

        return $pixels;
    }
}
