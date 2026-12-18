<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Payment\StripePaymentMethodsService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

class StripePaymentIconsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.key' => 'pk_test_1',
            'services.stripe.secret' => 'sk_test_1',
            'app.url' => 'https://shop.example.com',
        ]);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());

        parent::tearDown();
    }

    /**
     * @param  list<string>  $available
     * @param  array<string, string>|null  $domain  method => status; null when the domain isn't registered
     */
    private function fakeStripe(array $available, ?array $domain = null, int $status = 200): void
    {
        $methods = fn (array $names) => array_fill_keys($names, ['available' => true, 'display_preference' => ['preference' => 'on', 'value' => 'on']]);
        $configuration = ['object' => 'payment_method_configuration', 'active' => true, 'application' => null];

        $configurations = [
            // Not the default, so what's on here must not count.
            ['id' => 'pmc_other', 'is_default' => false, ...$configuration, ...$methods(['klarna'])],
            ['id' => 'pmc_default', 'is_default' => true, ...$configuration, 'affirm' => ['available' => false], ...$methods($available)],
        ];
        $domains = $domain === null ? [] : [[
            'id' => 'pmd_1', 'object' => 'payment_method_domain', 'enabled' => true,
            ...array_map(fn (string $status) => ['status' => $status], $domain),
        ]];

        $client = $this->createStub(ClientInterface::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $headers, array $params) use ($configurations, $domains, $status): array {
            if ($status !== 200) {
                return [json_encode(['error' => ['message' => 'Nope', 'type' => 'api_error']]), $status, []];
            }

            $isDomains = str_contains($url, 'payment_method_domains');
            if ($isDomains) {
                $this->assertSame('shop.example.com', $params['domain_name']);
            }

            return [json_encode(['object' => 'list', 'has_more' => false, 'url' => '/v1/x', 'data' => $isDomains ? $domains : $configurations]), 200, []];
        });
        ApiRequestor::setHttpClient($client);
    }

    public function test_only_methods_switched_on_in_stripe_get_an_icon(): void
    {
        $this->fakeStripe(['card', 'apple_pay', 'google_pay', 'cashapp'], ['apple_pay' => 'active', 'google_pay' => 'inactive']);

        $this->artisan('app:sync-stripe-payment-methods')->assertSuccessful();

        $this->get(route('home'))->assertOk()
            ->assertSee('aria-label="Visa"', false)
            ->assertSee('aria-label="Apple Pay"', false)
            ->assertSee('aria-label="Cash App Pay"', false)
            ->assertDontSee('aria-label="Google Pay"', false)
            ->assertDontSee('aria-label="Affirm"', false)
            ->assertDontSee('aria-label="Klarna"', false);
    }

    public function test_wallets_are_hidden_when_the_shop_domain_is_not_registered(): void
    {
        $this->fakeStripe(['card', 'apple_pay', 'link']);

        $this->assertSame(['card'], app(StripePaymentMethodsService::class)->refresh());
    }

    public function test_no_icons_are_shown_before_stripe_is_connected(): void
    {
        config(['services.stripe.key' => null, 'services.stripe.secret' => null]);

        $this->artisan('app:sync-stripe-payment-methods')->assertSuccessful();

        $this->get(route('home'))->assertOk()->assertDontSee('class="payment-icons"', false);
    }

    public function test_both_checkout_pages_show_the_active_icons(): void
    {
        Mail::fake();
        AppSetting::set('stripe.active_payment_methods', json_encode(['card', 'klarna']));
        $this->fakeStripe([]);

        $product = Product::create(['source_vendor' => 'printful', 'title' => 'Tee', 'slug' => 'tee', 'price' => 20]);
        $variant = $product->variants()->create(['sku' => 'TEE-1', 'option_label' => 'M', 'design_data' => ['front' => ['print_file_url' => 'https://example.com/art.png']], 'cost_price' => 8, 'price' => 20, 'stock_status' => 'in_stock', 'is_active' => true]);
        $cart = Cart::create(['session_id' => 'icons-session']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);
        $this->withCookie('cart_token', 'icons-session');

        $this->get(route('checkout.show'))->assertOk()
            ->assertSee('aria-label="Visa"', false)
            ->assertSee('aria-label="Klarna"', false)
            ->assertDontSee('aria-label="Apple Pay"', false);

        $this->post(route('checkout.store'), [
            'email' => 'customer@example.com', 'shipping_name' => 'Jane Doe', 'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'Austin', 'shipping_state' => 'TX', 'shipping_zip' => '78701', 'shipping_method' => 'standard',
        ])->assertSessionHasNoErrors();

        $this->get(route('checkout.pay', Order::firstOrFail()))->assertOk()
            ->assertSee('aria-label="Visa"', false)
            ->assertSee('aria-label="Klarna"', false);
    }

    public function test_a_stripe_outage_keeps_the_last_known_icons(): void
    {
        $this->fakeStripe(['card']);
        app(StripePaymentMethodsService::class)->refresh();

        $this->fakeStripe([], status: 500);
        $this->artisan('app:sync-stripe-payment-methods')->assertFailed();

        $this->assertSame(['card'], app(StripePaymentMethodsService::class)->active());
    }

    public function test_an_admin_can_refresh_the_icons_and_see_what_is_missing(): void
    {
        $this->seed(RoleSeeder::class);
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super-admin');
        $this->actingAs($superAdmin);

        $this->fakeStripe(['card', 'apple_pay', 'cashapp']);
        $this->post(route('admin.settings-gateways.payment-icons'))->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->get(route('admin.settings-gateways'))->assertOk()
            ->assertSee('</strong> Card, Cashapp', false)
            ->assertSee('</strong> Apple Pay. Add <code>shop.example.com</code>', false);

        $this->fakeStripe([], status: 401);
        $this->post(route('admin.settings-gateways.payment-icons'))->assertSessionHasErrors('stripe_icons');
    }

    public function test_saving_new_stripe_keys_updates_the_icons_straight_away(): void
    {
        $this->seed(RoleSeeder::class);
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super-admin');

        $this->fakeStripe(['card', 'klarna']);
        $this->actingAs($superAdmin)->put(route('admin.settings-gateways.update'), ['stripe_secret' => 'sk_test_2'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['card', 'klarna'], app(StripePaymentMethodsService::class)->active());

        // A key Stripe refuses must not leave the old account's icons up.
        $this->fakeStripe([], status: 401);
        $this->actingAs($superAdmin)->put(route('admin.settings-gateways.update'), ['stripe_secret' => 'sk_test_3'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(StripePaymentMethodsService::class)->active());
    }
}
