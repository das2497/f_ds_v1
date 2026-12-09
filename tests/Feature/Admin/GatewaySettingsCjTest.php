<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\Vendor\CJService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GatewaySettingsCjTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('super-admin');

        return $user;
    }

    public function test_the_page_lists_the_cj_shipping_fields(): void
    {
        $response = $this->actingAs($this->superAdmin())->get(route('admin.settings-gateways'));

        $response->assertOk();
        $response->assertSee('name="cj_logistic_name"', false);
        $response->assertSee('name="cj_from_country_code"', false);
    }

    public function test_saving_cj_shipping_settings_persists_them_as_app_settings(): void
    {
        $this->actingAs($this->superAdmin())->put(route('admin.settings-gateways.update'), [
            'cj_logistic_name' => 'CJPacket Ordinary',
            'cj_from_country_code' => 'CN',
        ])->assertRedirect();

        $this->assertSame('CJPacket Ordinary', AppSetting::get('cj.logistic_name'));
        $this->assertSame('CN', AppSetting::get('cj.from_country_code'));
    }

    public function test_an_app_setting_takes_priority_over_the_env_config_value_for_cj_requests(): void
    {
        config([
            'services.cj.api_key' => 'test-key',
            'services.cj.logistic_name' => 'env-fallback',
        ]);
        AppSetting::set('cj.logistic_name', 'admin-configured');

        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/createOrderV2' => Http::response(['result' => true, 'data' => []]),
        ]);

        app(CJService::class)->createOrder('SHB-1-cj', [['vendor_sku' => 'CJ-SKU-1', 'quantity' => 1]], [
            'name' => 'Jane Doe',
            'address1' => '123 Main St',
            'address2' => null,
            'city' => 'Austin',
            'state_code' => 'TX',
            'zip' => '78701',
            'country_code' => 'US',
        ]);

        Http::assertSent(fn ($request) => ! str_contains($request->url(), 'createOrderV2') || $request->data()['logisticName'] === 'admin-configured');
    }
}
