<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\VendorProductCandidate;
use App\Services\Design\DesignCanvasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductDesignController extends Controller
{
    public function __construct(private readonly DesignCanvasService $designCanvas) {}

    /**
     * Uploads one artwork image for the canvas to reference by URL — see
     * DesignCanvasService::storeUploadedImage() for why this is never sent
     * as the image's raw data instead.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        return response()->json(['url' => $this->designCanvas->storeUploadedImage($validated['image'])]);
    }

    /**
     * Pre-publish draft save. A VendorProductCandidate's variants aren't
     * real ProductVariant rows yet (those only exist once the listing is
     * published — see ProductController::store()), so a draft design is
     * keyed by the vendor's own variant SKU instead of a variant id, and
     * handed off to the matching variant at publish time.
     */
    public function updateCandidate(Request $request, VendorProductCandidate $candidate): JsonResponse
    {
        abort_if($candidate->vendor !== 'printful', 403, 'The design canvas is only available for Printful products.');

        $vendorSku = $request->validate(['vendor_sku' => ['required', 'string']])['vendor_sku'];
        $design = $this->designCanvas->buildEntryFromRequest($request);

        $designData = $candidate->design_data ?? [];
        $designData[$vendorSku] ??= [];
        $designData[$vendorSku][$design['placement']] = $design['entry'];

        $candidate->update(['design_data' => $designData]);

        return response()->json(['status' => 'ok', 'placement' => $design['placement'], 'print_file_url' => $design['entry']['print_file_url']]);
    }

    /**
     * Post-publish save, directly against the variant a customer will
     * actually select and order.
     */
    public function updateVariant(Request $request, ProductVariant $variant): JsonResponse
    {
        abort_if($variant->product->source_vendor !== 'printful', 403, 'The design canvas is only available for Printful products.');

        $design = $this->designCanvas->buildEntryFromRequest($request);

        $designData = $variant->design_data ?? [];
        $designData[$design['placement']] = $design['entry'];

        $variant->update(['design_data' => $designData]);

        return response()->json(['status' => 'ok', 'placement' => $design['placement'], 'print_file_url' => $design['entry']['print_file_url']]);
    }
}
