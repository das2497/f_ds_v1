<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AliExpressConnectionTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('super-admin');

        return $user;
    }

    public function test_saving_the_app_credentials_stores_them_as_app_settings(): void
    {
        $this->actingAs($this->superAdmin())->put(route('admin.settings-gateways.update'), [
            'aliexpress_app_key' => '565808',
            'aliexpress_app_secret' => 'top-secret',
        ])->assertRedirect();

        $this->assertSame('565808', AppSetting::get('aliexpress.app_key'));
        $this->assertSame('top-secret', AppSetting::get('aliexpress.app_secret'));
    }

    public function test_connect_sends_the_admin_to_aliexpress_with_the_registered_callback_url(): void
    {
        AppSetting::set('aliexpress.app_key', '565808');
        AppSetting::set('aliexpress.app_secret', 'top-secret');

        $response = $this->actingAs($this->superAdmin())->get(route('admin.aliexpress.connect'));

        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://api-sg.aliexpress.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=565808', $location);
        $this->assertStringContainsString('redirect_uri='.urlencode(route('admin.aliexpress.callback')), $location);
    }

    public function test_the_callback_swaps_the_code_for_tokens_and_shows_the_account_as_connected(): void
    {
        AppSetting::set('aliexpress.app_key', '565808');
        AppSetting::set('aliexpress.app_secret', 'top-secret');
        $expiresAt = now()->addDays(30)->getTimestampMs();
        Http::fake(['*/rest/auth/token/create' => Http::response([
            'code' => '0', 'access_token' => 'live-token', 'refresh_token' => 'refresh-1',
            'expire_time' => $expiresAt, 'refresh_token_valid_time' => $expiresAt, 'user_nick' => 'shobley-ds',
        ])]);
        $admin = $this->superAdmin();

        $this->actingAs($admin)
            ->withSession(['aliexpress_oauth_state' => 'abc'])
            ->get(route('admin.aliexpress.callback', ['code' => 'one-time-code', 'state' => 'abc']))
            ->assertRedirect(route('admin.settings-gateways'));

        $this->assertSame('live-token', json_decode(AppSetting::get('aliexpress.token'), true)['access_token']);
        $this->actingAs($admin)->get(route('admin.settings-gateways'))->assertSee('Connected — shobley-ds');
    }

    public function test_a_callback_whose_state_does_not_match_is_rejected_without_calling_aliexpress(): void
    {
        AppSetting::set('aliexpress.app_key', '565808');
        AppSetting::set('aliexpress.app_secret', 'top-secret');
        Http::fake();

        $this->actingAs($this->superAdmin())
            ->withSession(['aliexpress_oauth_state' => 'abc'])
            ->get(route('admin.aliexpress.callback', ['code' => 'one-time-code', 'state' => 'forged']))
            ->assertSessionHasErrors('aliexpress');

        Http::assertNothingSent();
        $this->assertNull(AppSetting::get('aliexpress.token'));
    }
}
