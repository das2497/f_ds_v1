<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\VendorApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\VendorProductCandidate;
use App\Services\AI\ProductListingWriter;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Backs the "Write with AI" button on the product create and edit pages.
 * Returns text for the form to fill in and saves nothing itself.
 */
class ProductAiListingController extends Controller
{
    public function __construct(private readonly ProductListingWriter $writer) {}

    public function existing(Product $product): JsonResponse
    {
        abort_if(ProductListingWriter::sourceName($product) === null, 404);

        return $this->respond(fn () => $this->writer->forProduct($product->load('variants', 'category', 'subcategory')));
    }

    /**
     * A product that isn't saved yet: a CJ/Printful candidate, or else the
     * AliExpress link typed into the manual form.
     */
    public function draft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'candidate_id' => ['nullable', 'integer', 'exists:vendor_product_candidates,id'],
            'source_url' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:60000'],
            'options' => ['nullable', 'array', 'max:1000'],
            'options.*' => ['string', 'max:255'],
        ]);

        return $this->respond(fn () => isset($validated['candidate_id'])
            ? $this->writer->forCandidate(VendorProductCandidate::findOrFail($validated['candidate_id']), $validated)
            : $this->writer->forAliExpressUrl($validated['source_url'] ?? null, $validated));
    }

    /**
     * @param  callable(): array<string, mixed>  $write
     */
    private function respond(callable $write): JsonResponse
    {
        set_time_limit(150);

        try {
            return response()->json($write());
        } catch (VendorApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            if ($e instanceof RequestException && in_array($e->response->status(), [401, 403], true)) {
                return response()->json(['message' => 'Ollama rejected the API key — check it on the Gateway Settings page.'], 422);
            }

            return response()->json(['message' => 'The supplier or the AI didn\'t answer. Please try again in a minute.'], 502);
        }
    }
}
