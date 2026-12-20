<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Alerts\TelegramClient;
use App\Services\Payment\StripePaymentMethodsService;
use App\Services\Payment\StripePaymentService;
use App\Services\SiteAddress;
use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Stripe\Exception\ApiErrorException;

class SettingsController extends Controller
{
    /**
     * @var array<int, string>
     */
    private const KEYS = [
        SiteAddress::SETTING, 'telegram.bot_token', 'telegram.chat_id',
        'stripe.key', 'stripe.secret', 'stripe.webhook_secret',
        'printful.api_key', 'printful.store_id',
        'cj.api_key', 'cj.logistic_name', 'cj.from_country_code',
        'ollama.api_key', 'ollama.model',
        'ga4.measurement_id', 'ga4.api_secret', 'ga4.property_id', 'ga4.reporting_credentials_json',
        'meta.pixel_id', 'meta.access_token',
        'tiktok.pixel_code', 'tiktok.access_token',
        'google.client_id', 'google.client_secret',
        'google_sheets.spreadsheet_id', 'google_sheets.credentials_json', 'google_sheets.sync_token',
        'aliexpress_extension.token',
        'aliexpress.app_key', 'aliexpress.app_secret', 'aliexpress.logistics_service_name',
    ];

    public function index(AliExpressService $aliExpress, StripePaymentMethodsService $paymentMethods, TelegramClient $telegram): View
    {
        $settings = collect(self::KEYS)->mapWithKeys(fn ($key) => [$key => AppSetting::get($key)]);
        $aliExpressConnection = $aliExpress->connectionStatus();

        return view('admin.settings-gateways.index', compact('settings', 'aliExpressConnection', 'paymentMethods', 'telegram'));
    }

    public function update(Request $request, StripePaymentMethodsService $paymentMethods): RedirectResponse
    {
        $validated = $request->validate([
            'store_url' => ['nullable', 'url:https', 'regex:~^https://[^/?#]+/?$~', 'max:255'],
            'telegram_bot_token' => ['nullable', 'regex:/^\d+:[\w-]+$/', 'max:255'],
            'telegram_chat_id' => ['nullable', 'regex:/^(-?\d+|@\w+)$/', 'max:100'],
            'stripe_key' => ['nullable', 'string', 'max:255'],
            'stripe_secret' => ['nullable', 'string', 'max:255'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255'],
            'printful_api_key' => ['nullable', 'string', 'max:255'],
            'printful_store_id' => ['nullable', 'string', 'max:255'],
            'cj_api_key' => ['nullable', 'string', 'max:255'],
            'cj_logistic_name' => ['nullable', 'string', 'max:50'],
            'cj_from_country_code' => ['nullable', 'string', 'max:2'],
            'ollama_api_key' => ['nullable', 'string', 'max:255'],
            'ollama_model' => ['nullable', 'string', 'max:255'],
            'ga4_measurement_id' => ['nullable', 'string', 'max:255'],
            'ga4_api_secret' => ['nullable', 'string', 'max:255'],
            'ga4_property_id' => ['nullable', 'string', 'max:255'],
            'ga4_reporting_credentials_json' => ['nullable', 'json', function ($attribute, $value, $fail) {
                $decoded = json_decode((string) $value, true);
                if (filled($value) && (! is_array($decoded) || blank($decoded['private_key'] ?? null) || blank($decoded['client_email'] ?? null))) {
                    $fail('That doesn\'t look like a Google service account key — it needs "client_email" and "private_key".');
                }
            }],
            'meta_pixel_id' => ['nullable', 'string', 'max:255'],
            'meta_access_token' => ['nullable', 'string', 'max:255'],
            'tiktok_pixel_code' => ['nullable', 'string', 'max:255'],
            'tiktok_access_token' => ['nullable', 'string', 'max:255'],
            'google_client_id' => ['nullable', 'string', 'max:255'],
            'google_client_secret' => ['nullable', 'string', 'max:255'],
            'google_sheets_spreadsheet_id' => ['nullable', 'string', 'max:255'],
            'google_sheets_credentials_json' => ['nullable', 'json', function ($attribute, $value, $fail) {
                $decoded = json_decode((string) $value, true);
                if (filled($value) && (! is_array($decoded) || blank($decoded['private_key'] ?? null) || blank($decoded['client_email'] ?? null))) {
                    $fail('That doesn\'t look like a Google service account key — it needs "client_email" and "private_key".');
                }
            }],
            'google_sheets_sync_token' => ['nullable', 'string', 'max:255'],
            'aliexpress_extension_token' => ['nullable', 'string', 'max:255'],
            'aliexpress_app_key' => ['nullable', 'string', 'max:64'],
            'aliexpress_app_secret' => ['nullable', 'string', 'max:255'],
            'aliexpress_logistics_service_name' => ['nullable', 'string', 'max:100'],
        ], [
            'store_url' => 'Enter only the https:// address of the store, such as https://example.com.',
            'telegram_bot_token' => 'That doesn\'t look like a bot token. Copy it from BotFather, e.g. 123456789:AbC...',
            'telegram_chat_id' => 'A chat ID is a number, e.g. 123456789, or -100... for a group.',
        ]);

        if (filled($validated['store_url'] ?? null)) {
            $validated['store_url'] = rtrim($validated['store_url'], '/');
        }

        $changed = [];

        $map = [
            'store_url' => SiteAddress::SETTING,
            'telegram_bot_token' => 'telegram.bot_token',
            'telegram_chat_id' => 'telegram.chat_id',
            'stripe_key' => 'stripe.key',
            'stripe_secret' => 'stripe.secret',
            'stripe_webhook_secret' => 'stripe.webhook_secret',
            'printful_api_key' => 'printful.api_key',
            'printful_store_id' => 'printful.store_id',
            'cj_api_key' => 'cj.api_key',
            'cj_logistic_name' => 'cj.logistic_name',
            'cj_from_country_code' => 'cj.from_country_code',
            'ollama_api_key' => 'ollama.api_key',
            'ollama_model' => 'ollama.model',
            'ga4_measurement_id' => 'ga4.measurement_id',
            'ga4_api_secret' => 'ga4.api_secret',
            'ga4_property_id' => 'ga4.property_id',
            'ga4_reporting_credentials_json' => 'ga4.reporting_credentials_json',
            'meta_pixel_id' => 'meta.pixel_id',
            'meta_access_token' => 'meta.access_token',
            'tiktok_pixel_code' => 'tiktok.pixel_code',
            'tiktok_access_token' => 'tiktok.access_token',
            'google_client_id' => 'google.client_id',
            'google_client_secret' => 'google.client_secret',
            'google_sheets_spreadsheet_id' => 'google_sheets.spreadsheet_id',
            'google_sheets_credentials_json' => 'google_sheets.credentials_json',
            'google_sheets_sync_token' => 'google_sheets.sync_token',
            'aliexpress_extension_token' => 'aliexpress_extension.token',
            'aliexpress_app_key' => 'aliexpress.app_key',
            'aliexpress_app_secret' => 'aliexpress.app_secret',
            'aliexpress_logistics_service_name' => 'aliexpress.logistics_service_name',
        ];

        foreach ($map as $field => $settingKey) {
            // Blank left as-is (masked placeholders mean "unchanged") —
            // only a non-empty submitted value overwrites a credential.
            if (filled($validated[$field] ?? null)) {
                AppSetting::set($settingKey, $validated[$field]);
                $changed[] = $settingKey;
            }
        }

        if (array_intersect($changed, ['google_sheets.credentials_json', 'google_sheets.spreadsheet_id'])) {
            Cache::forget('google_sheets_access_token');
        }

        if (array_intersect($changed, ['ga4.reporting_credentials_json', 'ga4.property_id'])) {
            Cache::forget('google_analytics_access_token');
        }

        if (array_intersect($changed, ['stripe.key', 'stripe.secret'])) {
            $paymentMethods->forget();

            try {
                $paymentMethods->refresh();
            } catch (ApiErrorException $e) {
                // The keys are saved either way; the hourly sync tries again.
                report($e);
            }
        }

        if ($changed) {
            AuditLog::record('Gateway Settings Changed', 'Updated: '.implode(', ', $changed));
        }

        return back()->with('status', $changed ? 'Gateway settings updated.' : 'No changes submitted.');
    }

    /**
     * Sends a test alert, or lists chats to choose from when asked to or
     * while none is saved.
     */
    public function testTelegram(Request $request, TelegramClient $telegram): RedirectResponse
    {
        if (! $telegram->hasToken()) {
            return back()->withErrors(['telegram' => 'Save the bot token first.']);
        }

        try {
            if ($telegram->configured() && ! $request->boolean('find_chat')) {
                $telegram->sendTest();

                return back()->with('status', 'Test alert sent. Check Telegram.');
            }

            $chats = $telegram->recentChats();
        } catch (\RuntimeException $e) {
            return back()->withErrors(['telegram' => $e->getMessage()]);
        }

        return $chats === []
            ? back()->withErrors(['telegram' => 'No chats found. Send your bot a message in Telegram (in a group: /start@your_bot), then try again.'])
            : back()->with('telegramChats', $chats);
    }

    public function registerStockWebhooks(Request $request, StockWebhooks $webhooks): RedirectResponse
    {
        $back = redirect()->to(route('admin.settings-gateways').'#stock-webhooks');

        if (! StockWebhooks::reachable()) {
            return $back->withErrors(['stock_webhooks' => 'Save the store\'s https:// address under Store Address first.']);
        }

        // CJ allows one call a second, and calls this site back meanwhile.
        set_time_limit(180);

        // Creates the AliExpress address even if no other vendor is connected.
        StockWebhooks::callbackUrl('aliexpress');

        $results = $webhooks->registerAll($request->boolean('replace'));
        AuditLog::record('Stock Webhooks Registered', collect($results)->map(fn (array $result, string $vendor) => "{$vendor}: {$result['message']}")->implode(' '));

        return collect($results)->every('ok')
            ? $back->with('webhooksStatus', 'Done. The results are below.')
            : $back->withErrors(['stock_webhooks' => 'Not every vendor could be registered. The reasons are below.']);
    }

    public function refreshPaymentIcons(StripePaymentService $stripe, StripePaymentMethodsService $paymentMethods): RedirectResponse
    {
        if (! $stripe->configured()) {
            return back()->withErrors(['stripe_icons' => 'Add both the Stripe publishable key and secret key first.']);
        }

        try {
            $active = $paymentMethods->refresh();
        } catch (ApiErrorException $e) {
            report($e);

            return back()->withErrors(['stripe_icons' => 'Stripe could not be read: '.$e->getMessage()]);
        }

        return back()->with('status', $active ? 'Payment icons updated from Stripe.' : 'Stripe answered, but no payment method with an icon is ready to use.');
    }

    public function backfillGoogleSheets(): RedirectResponse
    {
        set_time_limit(300);

        Artisan::call('sheets:backfill');
        $output = trim(Artisan::output());

        AuditLog::record('Google Sheets Backfill Run', $output);

        return back()->with('status', $output ?: 'Backfill finished.');
    }
}
