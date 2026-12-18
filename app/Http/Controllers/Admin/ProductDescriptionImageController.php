<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Images\DescriptionImageCleaner;
use App\Services\Images\ImageOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stores an image inserted, dropped or pasted into the rich-text description
 * editor, which then references it by URL instead of embedding its data.
 */
class ProductDescriptionImageController extends Controller
{
    public function __construct(private readonly ImageOptimizer $imageOptimizer) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        // Root-relative so saved descriptions don't depend on APP_URL.
        return response()->json([
            'url' => '/storage/'.$this->imageOptimizer->store($validated['image'], DescriptionImageCleaner::DIRECTORY),
        ]);
    }
}
