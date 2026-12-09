<?php

namespace Tests\Feature\Vendor;

use App\Exceptions\VendorApiException;
use App\Services\Vendor\CJService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression coverage for a production incident: createOrder() sent the
 * generic {name, address1, ...} shape (built for Printful's `recipient`
 * object) straight to CJ, which has entirely different field names and two
 * required fields (logisticName, fromCountryCode) that shape never had at
 * all — CJ rejected every real submission with a 400 "Request body ... must
 * contain valid JSON with correctly typed field" error.
 */
class CJServiceCreateOrderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAuthAndOrder(): void
    {
        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/createOrderV2' => Http::response(['data' => ['orderId' => 'cj-order-1']]),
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

        app(CJService::class)->createOrder('SHB-1-cj', [['vendor_sku' => 'vid-123', 'quantity' => 2]], $this->shippingAddress());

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
                && $body['products'] === [['vid' => 'vid-123', 'quantity' => 2]]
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
}
