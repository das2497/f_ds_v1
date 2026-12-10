<?php

namespace Tests\Feature\Vendor;

use App\Models\AppSetting;
use App\Services\Vendor\PrintfulService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression: an account-level Printful token made order creation fail
 * with "This endpoint requires store_id!" because the Store ID saved in
 * admin settings was never sent as the X-PF-Store-Id header.
 */
class PrintfulServiceStoreIdTest extends TestCase
{
    use RefreshDatabase;

    private function createOrder(): void
    {
        Http::fake(['*/orders' => Http::response(['result' => ['id' => 123]])]);

        app(PrintfulService::class)->createOrder('SHB-31924-printful', [['vendor_sku' => '4012', 'quantity' => 2]], [
            'name' => 'Test Checkout',
            'address1' => '100 Test Street',
            'city' => 'Los Angeles',
            'state_code' => 'CA',
            'zip' => '90001',
            'country_code' => 'US',
        ]);
    }

    public function test_the_store_id_from_admin_settings_is_sent_as_a_header(): void
    {
        config(['services.printful.api_key' => 'test-key']);
        AppSetting::set('printful.store_id', '17654321');

        $this->createOrder();

        Http::assertSent(fn ($request) => $request->hasHeader('X-PF-Store-Id', '17654321'));
    }

    public function test_no_store_header_is_sent_when_no_store_id_is_set(): void
    {
        config(['services.printful.api_key' => 'test-key', 'services.printful.store_id' => null]);

        $this->createOrder();

        Http::assertSent(fn ($request) => ! $request->hasHeader('X-PF-Store-Id'));
    }
}
