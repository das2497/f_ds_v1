<?php

namespace Tests\Feature\Vendor;

use App\Services\Vendor\CJService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression: CJ's order list ignored the orderNum filter and returned the
 * account's latest order, which findOrderByExternalId() took as "already
 * submitted" — so a new order was marked Recovered and never created at CJ.
 */
class CJServiceFindOrderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeOrderList(array $orders): void
    {
        config(['services.cj.api_key' => 'test-key']);

        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/list*' => Http::response(['result' => true, 'data' => ['list' => $orders]]),
        ]);
    }

    public function test_a_different_order_in_the_list_is_not_treated_as_ours(): void
    {
        $this->fakeOrderList([['orderId' => 'SD-OTHER', 'orderNum' => 'SHB-22662-cj']]);

        $this->assertNull(app(CJService::class)->findOrderByExternalId('SHB-86896-cj'));
    }

    public function test_an_exact_order_number_match_is_found(): void
    {
        $this->fakeOrderList([
            ['orderId' => 'SD-OTHER', 'orderNum' => 'SHB-22662-cj'],
            ['orderId' => 'SD-OURS', 'orderNum' => 'SHB-86896-cj'],
        ]);

        $this->assertSame('SD-OURS', app(CJService::class)->findOrderByExternalId('SHB-86896-cj')['orderId']);
    }
}
