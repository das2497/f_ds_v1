<?php

namespace Tests\Feature\Vendor;

use App\Exceptions\VendorApiException;
use App\Services\Vendor\CJService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression coverage for a chain of production incidents in createOrder():
 * (1) it sent the generic {name, address1, ...} shape built for Printful's
 * `recipient` object straight to CJ, which has entirely different field
 * names and two required fields (logisticName, fromCountryCode) that shape
 * never had at all; (2) CJ rejects a bad order with HTTP 200 and
 * `result: false`, which the old code never checked; (3) our stored
 * vendor_sku is CJ's SKU string, not CJ's own vid, but was sent as `vid`.
 */
class CJServiceCreateOrderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAuthAndOrder(): void
    {
        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/createOrderV2' => Http::response(['result' => true, 'data' => ['orderId' => 'cj-order-1']]),
        ]);
    }

    private function shippingAddress(): array
    {
        return [
            'name' => 'Jane Doe',
            'address1' => '123 Main St',
            'address2' => null,
            'city' => 'Austin',
            'state_code' => 'TX',
            'zip' => '78701',
            'country_code' => 'US',
        ];
    }

    public function test_it_posts_to_the_v2_endpoint_with_cjs_own_field_names(): void
    {
        config([
            'services.cj.api_key' => 'test-key',
            'services.cj.logistic_name' => 'CJPacket Ordinary',
            'services.cj.from_country_code' => 'CN',
        ]);
        $this->fakeAuthAndOrder();

        app(CJService::class)->createOrder('SHB-1-cj', [['vendor_sku' => 'CJ-SKU-123', 'quantity' => 2]], $this->shippingAddress());

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/shopping/order/createOrderV2')) {
                return false;
            }

            $body = $request->data();

            return $body['orderNumber'] === 'SHB-1-cj'
                && $body['shippingCustomerName'] === 'Jane Doe'
                && $body['shippingAddress'] === '123 Main St'
                && $body['shippingCity'] === 'Austin'
                && $body['shippingProvince'] === 'TX'
                && $body['shippingCountryCode'] === 'US'
                && $body['shippingCountry'] === 'United States'
                && $body['logisticName'] === 'CJPacket Ordinary'
                && $body['fromCountryCode'] === 'CN'
                && $body['payType'] === 3
                // Our stored vendor_sku is CJ's variantSku string (see
                // getProduct()), never CJ's own vid — sending it as `vid`
                // is what caused CJ's "100202: Invalid products" rejection.
                && $body['products'] === [['sku' => 'CJ-SKU-123', 'quantity' => 2]]
                && ! array_key_exists('shippingAddress2', $body);
        });
    }

    public function test_it_refuses_to_submit_without_a_configured_logistic_name(): void
    {
        config([
            'services.cj.api_key' => 'test-key',
            'services.cj.logistic_name' => null,
        ]);
        $this->fakeAuthAndOrder();

        $this->expectException(VendorApiException::class);
        $this->expectExceptionMessage('CJ_LOGISTIC_NAME');

        app(CJService::class)->createOrder('SHB-1-cj', [['vendor_sku' => 'vid-123', 'quantity' => 1]], $this->shippingAddress());

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'createOrderV2'));
    }

    /**
     * Reproduces a second production incident, right after the first fix
     * was deployed: CJ answers a rejected order with HTTP 200, `result:
     * false` and `data: null` — not an HTTP error `->throw()` catches — so
     * the old code crashed with "Return value must be of type array, null
     * returned" instead of surfacing CJ's actual reason.
     */
    public function test_it_throws_a_clear_error_when_cj_rejects_the_order_with_an_http_200(): void
    {
        config([
            'services.cj.api_key' => 'test-key',
            'services.cj.logistic_name' => 'CJPacket Ordinary',
        ]);
        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/createOrderV2' => Http::response([
                'code' => 1600300,
                'result' => false,
                'message' => 'logisticName invalid',
                'data' => null,
            ]),
        ]);

        $this->expectException(VendorApiException::class);
        $this->expectExceptionMessage('logisticName invalid');

        app(CJService::class)->createOrder('SHB-1-cj', [['vendor_sku' => 'vid-123', 'quantity' => 1]], $this->shippingAddress());
    }
}
