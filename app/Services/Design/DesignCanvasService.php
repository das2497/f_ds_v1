<?php

namespace App\Services\Design;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared body behind both the admin design canvas
 * (Admin\ProductDesignController — pre-made designs for the catalog) and the
 * customer-facing one (CustomerDesignController — a shopper's own
 * customization), so the one validation/storage path is never duplicated.
 */
class DesignCanvasService
{
    public const PLACEMENTS = ['front', 'back'];

    /**
     * Uploads one artwork image for the canvas to reference by URL. Without
     * this, Fabric.js would serialize the file's full base64 data straight
     * into `canvas_json` on every save (one row hit 550KB from a single
     * photo, which was enough to blow MySQL's sort buffer on any
     * `ORDER BY` over the whole table). Storing a small URL instead keeps
     * `design_data` tiny regardless of how many images a design uses.
     */
    public function storeUploadedImage(UploadedFile $file): string
    {
        $path = $file->store('products/design-assets', 'public');

        // Root-relative on purpose, not Storage::url()'s APP_URL-based
        // absolute URL — see Admin\ProductDesignController::uploadImage()
        // for why a relative path avoids the canvas-tainting cross-origin
        // issue.
        return '/storage/'.$path;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function entryValidationRules(): array
    {
        return [
            'placement' => ['required', 'string', 'in:'.implode(',', self::PLACEMENTS)],
            // Capped well above any reasonable number of text/image-URL
            // layers — a payload this large almost certainly means an
            // image's data got embedded directly instead of uploaded and
            // referenced by URL (see storeUploadedImage() above), which
            // previously bloated a single row past MySQL's sort buffer.
            'canvas_json' => ['required', 'string', 'max:200000'],
            'print_file_data' => ['required', 'string', 'starts_with:data:image/png;base64,'],
            'width' => ['required', 'integer', 'min:1'],
            'height' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @param  array{placement: string, canvas_json: string, print_file_data: string, width: int, height: int}  $validated
     * @return array{placement: string, entry: array{print_file_url: string, canvas_json: mixed, width: int, height: int}}
     */
    public function buildEntry(array $validated): array
    {
        $binary = base64_decode(Str::after($validated['print_file_data'], 'data:image/png;base64,'), true);

        abort_if($binary === false, 422, 'The saved artwork could not be read — try saving the design again.');

        $path = 'products/designs/'.$validated['placement'].'-'.Str::uuid().'.png';
        Storage::disk('public')->put($path, $binary);

        return [
            'placement' => $validated['placement'],
            'entry' => [
                'print_file_url' => Storage::disk('public')->url($path),
                'canvas_json' => json_decode($validated['canvas_json'], true),
                'width' => $validated['width'],
                'height' => $validated['height'],
            ],
        ];
    }

    /**
     * @return array{placement: string, entry: array{print_file_url: string, canvas_json: mixed, width: int, height: int}}
     */
    public function buildEntryFromRequest(Request $request): array
    {
        return $this->buildEntry($request->validate($this->entryValidationRules()));
    }
}
