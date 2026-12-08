<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Design\DesignCanvasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer-facing twin of Admin\ProductDesignController: lets a shopper
 * (guest or signed in — no auth middleware, matching the rest of checkout)
 * place their own art/text on a customizable product before adding it to
 * the cart. There's no cart item yet at this point, so a saved placement
 * isn't persisted to any row — it's handed straight back to the storefront
 * JS, which accumulates every placement into the `design_data` field
 * CartController::store() reads when the "Add to Cart" form is submitted.
 */
class CustomerDesignController extends Controller
{
    public function __construct(private readonly DesignCanvasService $designCanvas) {}

    public function uploadImage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        return response()->json(['url' => $this->designCanvas->storeUploadedImage($validated['image'])]);
    }

    public function saveDesign(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->is_customizable, 403, 'This product cannot be customized.');

        $design = $this->designCanvas->buildEntryFromRequest($request);

        return response()->json([
            'status' => 'ok',
            'placement' => $design['placement'],
            'print_file_url' => $design['entry']['print_file_url'],
        ]);
    }
}
