<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use App\Services\Alerts\TelegramClient;
use App\Services\SiteAddress;
use App\Services\Vendor\StockWebhooks;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GatewaySettingsAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config(['services.telegram.bot_token' => null, 'services.telegram.chat_id' => null, 'app.url' => 'http://env.example']);
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create()->assignRole('super-admin'));
    }

    public function test_telegram_settings_saved_here_are_used_instead_of_env(): void
    {
        config(['services.telegram.bot_token' => 'env-token', 'services.telegram.chat_id' => '1']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->put(route('admin.settings-gateways.update'), ['telegram_bot_token' => '123456:ABC-def_789', 'telegram_chat_id' => '-10042'])
            ->assertSessionHasNoErrors();
        app(TelegramClient::class)->sendMessage('Hi');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bot123456:ABC-def_789/') && $request['chat_id'] === '-10042');
    }

    public function test_the_bot_token_is_never_shown_or_logged(): void
    {
        $this->put(route('admin.settings-gateways.update'), ['telegram_bot_token' => '123456:ABC-def_789']);

        $this->get(route('admin.settings-gateways'))->assertOk()->assertDontSee('ABC-def');
        $this->assertStringNotContainsString('ABC-def', AuditLog::pluck('details')->implode(' '));
    }

    public function test_malformed_values_are_refused(): void
    {
        $this->put(route('admin.settings-gateways.update'), [
            'telegram_bot_token' => '123456:ABC/../x', 'telegram_chat_id' => 'my group', 'store_url' => 'http://shop.example/path',
        ])->assertSessionHasErrors(['telegram_bot_token', 'telegram_chat_id', 'store_url']);

        $this->assertNull(AppSetting::get(SiteAddress::SETTING));
    }

    public function test_the_test_button_sends_an_alert(): void
    {
        AppSetting::set('telegram.bot_token', '1:a');
        AppSetting::set('telegram.chat_id', '42');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->post(route('admin.settings-gateways.telegram-test'))->assertSessionHas('status', 'Test alert sent. Check Telegram.');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage'));
    }

    public function test_the_test_button_lists_chats_while_none_is_chosen(): void
    {
        AppSetting::set('telegram.bot_token', '1:a');
        Http::fake(['*/getUpdates' => Http::response(['ok' => true, 'result' => [['message' => ['chat' => ['id' => -10042, 'title' => 'Shop <alerts>']]]]])]);

        $this->followingRedirects()->from(route('admin.settings-gateways'))
            ->post(route('admin.settings-gateways.telegram-test'))
            ->assertSee('-10042')
            ->assertSee('Shop <alerts>');
    }

    public function test_another_chat_can_be_found_while_one_is_saved(): void
    {
        AppSetting::set('telegram.bot_token', '1:a');
        AppSetting::set('telegram.chat_id', '42');
        Http::fake(['*/getUpdates' => Http::response(['ok' => true, 'result' => [['my_chat_member' => ['chat' => ['id' => -10042, 'title' => 'Shop alerts']]]]])]);

        $this->post(route('admin.settings-gateways.telegram-test'), ['find_chat' => '1'])
            ->assertSessionHas('telegramChats', ['-10042' => 'Shop alerts']);

        Http::assertSentCount(1);
        $this->assertSame('42', AppSetting::get('telegram.chat_id'));
    }

    public function test_the_test_button_shows_what_telegram_answered(): void
    {
        $this->post(route('admin.settings-gateways.telegram-test'))->assertSessionHasErrors('telegram');

        AppSetting::set('telegram.bot_token', '1:a');
        AppSetting::set('telegram.chat_id', '42');
        Http::fake(['api.telegram.org/*' => Http::response(['description' => 'Unauthorized'], 401)]);

        $this->post(route('admin.settings-gateways.telegram-test'))
            ->assertSessionHasErrors(['telegram' => 'Telegram answered 401: Unauthorized']);
    }

    public function test_the_saved_address_is_used_for_links_made_outside_a_request(): void
    {
        $this->assertSame('http://env.example', SiteAddress::url());

        $this->put(route('admin.settings-gateways.update'), ['store_url' => 'https://shop.example/'])->assertSessionHasNoErrors();
        SiteAddress::useForConsoleLinks();

        $this->assertSame('https://shop.example', SiteAddress::url());
        $this->assertSame('https://shop.example/admin/orders', route('admin.orders'));
    }

    public function test_stock_webhooks_can_be_registered_once_the_store_address_is_saved(): void
    {
        $this->post(route('admin.settings-gateways.stock-webhooks'))->assertSessionHasErrors('stock_webhooks');
        $this->assertNull(StockWebhooks::token());

        AppSetting::set(SiteAddress::SETTING, 'https://shop.example');
        config(['services.printful.api_key' => 'pf-key']);
        $candidate = VendorProductCandidate::create(['vendor' => 'printful', 'vendor_external_id' => '71', 'raw_payload' => [], 'title' => 'Mug', 'base_cost' => 5, 'status' => 'listed']);
        Product::create(['vendor_product_candidate_id' => $candidate->id, 'source_vendor' => 'printful', 'title' => 'Mug', 'slug' => 'mug', 'price' => 15, 'is_active' => true]);
        Http::fake(['api.printful.com/webhooks' => Http::sequence()
            ->push(['result' => ['url' => 'https://other.example/hook']])
            ->push(['result' => ['url' => 'https://other.example/hook']])
            ->push(['result' => []])]);

        $this->post(route('admin.settings-gateways.stock-webhooks'))->assertSessionHasErrors('stock_webhooks');
        $this->get(route('admin.settings-gateways'))
            ->assertSee('other.example')
            ->assertSee('name="replace"', false)
            ->assertSee('https://shop.example/api/vendor-stock/aliexpress/'.StockWebhooks::token());

        $this->post(route('admin.settings-gateways.stock-webhooks'), ['replace' => '1'])->assertSessionHasNoErrors();
        $this->get(route('admin.settings-gateways'))->assertSee('watching 1 product(s).')->assertDontSee('name="replace"', false);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['url'] === 'https://shop.example/api/vendor-stock/printful/'.StockWebhooks::token());
        $this->assertStringNotContainsString(StockWebhooks::token(), AuditLog::pluck('details')->implode(' '));
    }

    public function test_an_admin_who_is_not_super_admin_cannot_send_a_test(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->post(route('admin.settings-gateways.telegram-test'))
            ->assertForbidden();
    }
}
