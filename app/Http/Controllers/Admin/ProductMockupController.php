<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\VendorProductCandidate;
use App\Services\Vendor\PrintfulService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Printful mockups for the admin design studio: renders a variant with
 * its saved print files on Printful's own product photos, so the admin
 * can check placement and add the result to the listing's gallery.
 */
class ProductMockupController extends Controller
{
    private const CACHE_PREFIX = 'printful-mockup:';

    public function __construct(private readonly PrintfulService $printful) {}

    /**
     * Mockup for a published product's variant, from its saved design.
     */
    public function variant(ProductVariant $variant): JsonResponse
    {
        $product = $variant->product;
        abort_if($product->source_vendor !== 'printful' || ! $product->vendorProductCandidate, 403, 'Mockups are only available for Printful products.');

        return $this->startTask($product->vendorProductCandidate->vendor_external_id, (string) $variant->vendor_sku, $variant->design_data ?? []);
    }

    /**
     * Mockup for a not-yet-published candidate's variant, from its draft design.
     */
    public function candidate(Request $request, VendorProductCandidate $candidate): JsonResponse
    {
        abort_if($candidate->vendor !== 'printful', 403, 'Mockups are only available for Printful products.');

        $vendorSku = $request->validate(['vendor_sku' => ['required', 'string']])['vendor_sku'];

        return $this->startTask($candidate->vendor_external_id, $vendorSku, $candidate->design_data[$vendorSku] ?? []);
    }

    public function status(Request $request): JsonResponse
    {
        $taskKey = $this->validatedTaskKey($request);

        try {
            $task = $this->printful->getMockupTask($taskKey);
        } catch (Throwable $exception) {
            return $this->vendorError($exception);
        }

        if ($task['status'] === 'completed') {
            // Kept server-side so "add to product" only ever downloads a URL
            // Printful itself returned, never one supplied by the browser.
            Cache::put(self::CACHE_PREFIX.$taskKey, array_column($task['mockups'], 'url'), now()->addHour());
        }

        return response()->json($task);
    }

    /**
     * Copies one finished mockup into this app's storage (Printful's
     * mockup URLs are temporary) and appends it to the product's gallery.
     */
    public function addToProduct(Request $request, ProductVariant $variant): JsonResponse
    {
        $taskKey = $this->validatedTaskKey($request);
        $index = (int) $request->validate(['index' => ['required', 'integer', 'min:0']])['index'];
        $url = Cache::get(self::CACHE_PREFIX.$taskKey)[$index] ?? null;

        abort_unless($url, 404, 'That mockup has expired — generate it again.');

        $response = Http::timeout(30)->get($url);
        abort_unless($response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/'), 502, 'Could not download the mockup from Printful.');

        $path = 'products/mockups/'.Str::uuid().'.jpg';
        Storage::disk('public')->put($path, $response->body());
        $imageUrl = Storage::disk('public')->url($path);

        $product = $variant->product;
        $product->update(['images' => [...($product->images ?? []), $imageUrl]]);

        return response()->json(['status' => 'ok', 'url' => $imageUrl, 'image_count' => count($product->images)]);
    }

    /**
     * @param  array<string, mixed>  $designData
     */
    private function startTask(string $catalogProductId, string $variantId, array $designData): JsonResponse
    {
        abort_unless(ProductVariant::designHasPrintFile($designData), 422, 'Save a design first — the mockup is made from the saved print files.');

        try {
            $taskKey = $this->printful->createMockupTask($catalogProductId, $variantId, $designData);
        } catch (Throwable $exception) {
            return $this->vendorError($exception);
        }

        return response()->json(['task_key' => $taskKey]);
    }

    private function validatedTaskKey(Request $request): string
    {
        return $request->validate(['task_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/']])['task_key'];
    }

    private function vendorError(Throwable $exception): JsonResponse
    {
        if ($exception instanceof RequestException && $exception->response->status() === 429) {
            return response()->json(['message' => 'Printful only allows a few mockups per minute — wait a minute and try again.'], 429);
        }

        $message = $exception instanceof RequestException
            ? ($exception->response->json('error.message') ?? $exception->response->json('result') ?? 'Printful request failed.')
            : $exception->getMessage();

        return response()->json(['message' => 'Printful: '.(is_string($message) ? $message : 'request failed.')], 502);
    }
}
