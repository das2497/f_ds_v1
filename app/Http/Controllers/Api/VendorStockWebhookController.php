<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RecheckProductStock;
use App\Jobs\RefreshVendorOrder;
use App\Models\Product;
use App\Models\VendorOrder;
use App\Services\Vendor\CJService;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Only queues checks: CJ expects an answer within three seconds, and closes
 * the webhook when too many deliveries fail. AliExpress reports changes to
 * orders at the same address.
 */
class VendorStockWebhookController extends Controller
{
    private const ALIEXPRESS_ORDER_MESSAGES = [51, 53];

    private const ALIEXPRESS_PRODUCT_MESSAGE = 61;

    public function handle(Request $request, string $vendor, string $token, CJService $cj, StockWebhooks $webhooks): JsonResponse
    {
        abort_unless(hash_equals((string) StockWebhooks::token(), $token), 404);

        if ($vendor === 'aliexpress') {
            $this->handleAliExpress($request, $webhooks);

            return $this->accepted();
        }

        $externalIds = $vendor === 'cj' ? $this->cjProductIds($request, $cj) : $this->printfulProductIds($request);

        if ($externalIds !== []) {
            $webhooks->watchedProducts($vendor, $externalIds)->get()
                ->each(fn (Product $product) => RecheckProductStock::dispatchFor($product));
        }

        return $this->accepted();
    }

    private function accepted(): JsonResponse
    {
        return response()->json(['code' => 200, 'result' => 'success', 'message' => 'ok']);
    }

    private function handleAliExpress(Request $request, StockWebhooks $webhooks): void
    {
        $type = (int) $request->input('message_type');
        $itemId = (string) $request->input('data.item_id');
        $orderId = (string) $request->input('data.orderId');

        // Orders only ship to the US, so other countries don't matter.
        if ($type === self::ALIEXPRESS_PRODUCT_MESSAGE && $itemId !== '' && $request->input('data.country_code', 'US') === 'US') {
            $webhooks->watchedAliExpressProducts($itemId)->get()
                ->each(fn (Product $product) => RecheckProductStock::dispatchFor($product));
        }

        if (in_array($type, self::ALIEXPRESS_ORDER_MESSAGES, true) && ctype_digit($orderId)) {
            // One submission can be split into several orders, kept as a
            // comma-separated list.
            VendorOrder::where('vendor', 'aliexpress')
                ->where('vendor_external_order_id', 'like', "%{$orderId}%")
                ->get()
                ->filter(fn (VendorOrder $vendorOrder) => in_array($orderId, array_map(trim(...), explode(',', $vendorOrder->vendor_external_order_id)), true))
                ->each(fn (VendorOrder $vendorOrder) => RefreshVendorOrder::dispatch($vendorOrder->id));
        }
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
