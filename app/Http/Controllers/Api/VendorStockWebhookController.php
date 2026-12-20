<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RecheckProductStock;
use App\Models\Product;
use App\Services\Vendor\CJService;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Only queues checks: CJ expects an answer within three seconds, and closes
 * the webhook when too many deliveries fail.
 */
class VendorStockWebhookController extends Controller
{
    public function handle(Request $request, string $vendor, string $token, CJService $cj, StockWebhooks $webhooks): JsonResponse
    {
        abort_unless(hash_equals((string) StockWebhooks::token(), $token), 404);

        $externalIds = $vendor === 'cj' ? $this->cjProductIds($request, $cj) : $this->printfulProductIds($request);

        if ($externalIds !== []) {
            $webhooks->watchedProducts($vendor, $externalIds)->get()
                ->each(fn (Product $product) => RecheckProductStock::dispatchFor($product));
        }

        return response()->json(['code' => 200, 'result' => 'success', 'message' => 'ok']);
    }

    /**
     * An unsigned message is accepted but ignored, as CJ doesn't say
     * whether the one it tests the address with is signed.
     *
     * @return list<string>
     */
    private function cjProductIds(Request $request, CJService $cj): array
    {
        if (! $cj->hasSigned($request->getContent(), (string) $request->header('sign'))) {
            Log::warning('CJ webhook ignored: its signature does not match.', ['type' => $request->input('type')]);

            return [];
        }

        $params = (array) $request->input('params');
        $isRemoved = $request->input('messageType') === 'DELETE';

        return match ($request->input('type')) {
            'STOCK' => $cj->productIdsForVariants(array_map(strval(...), array_keys($params))),
            'VARIANT' => $isRemoved ? $cj->productIdsForVariants([(string) ($params['vid'] ?? '')]) : [],
            'PRODUCT' => $isRemoved || in_array('productStatus', (array) ($params['fields'] ?? []), true)
                ? array_filter([(string) ($params['pid'] ?? '')])
                : [],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function printfulProductIds(Request $request): array
    {
        return $request->input('type') === 'stock_updated'
            ? array_filter([(string) $request->input('data.product_id')])
            : [];
    }
}
