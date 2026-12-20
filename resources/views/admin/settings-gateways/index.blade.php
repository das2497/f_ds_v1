@php
    $mask = fn (?string $value) => $value ? '•••••••••••• '.substr($value, -4) : 'Not configured';
@endphp
<x-admin-layout title="Gateway Settings">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @error('stripe_icons')
        <div class="alert alert-danger">{{ $message }}</div>
    @enderror

    <div class="card-surface p-3 mb-4 d-flex flex-row align-items-start gap-2" style="background:#FEF2F2;border-color:#FECACA">
        <i class="bi bi-shield-exclamation text-danger"></i>
        <div class="small" style="color:#991B1B">These credentials control live payments and vendor order submission. Changes take effect immediately — double-check before saving. Leave a field blank to keep its current value.</div>
    </div>

    <form action="{{ route('admin.settings-gateways.update') }}" method="POST">
        @csrf
        @method('PUT')

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-globe me-2 text-accent"></i>Store Address</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="storeUrl" class="form-label small">Public address</label>
                    <input type="url" id="storeUrl" name="store_url" class="form-control @error('store_url') is-invalid @enderror" value="{{ old('store_url') }}" placeholder="{{ \App\Services\SiteAddress::url() }}">
                    @error('store_url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Used for links in emails and alerts, and for vendor webhooks. Must start with <code>https://</code>.</div>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3" id="telegram">
            <h6 class="mb-3"><i class="bi bi-telegram me-2 text-accent"></i>Telegram Admin Alerts</h6>
            <div class="small text-muted-slate mb-3">Create a bot with <a href="https://t.me/BotFather" target="_blank" rel="noopener">BotFather</a>, save its token here, send the bot any message (or add it to a group and send <code>/start@your_bot</code> there), then press "Find chat ID" below.</div>
            @error('telegram')
                <div class="alert alert-danger small py-2">{{ $message }}</div>
            @enderror
            @if (session('telegramChats'))
                <div class="alert alert-info small py-2">
                    <div>Choose where alerts go, then Save Changes:</div>
                    @foreach (session('telegramChats') as $chatId => $chatName)
                        <button type="button" class="btn btn-sm btn-accent mt-2 me-1" data-chat-id="{{ $chatId }}" onclick="document.getElementById('telegramChatId').value = this.dataset.chatId">{{ $chatName }} ({{ $chatId }})</button>
                    @endforeach
                </div>
            @endif
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="telegramBotToken" class="form-label small">Bot Token</label>
                    <input type="password" id="telegramBotToken" name="telegram_bot_token" class="form-control @error('telegram_bot_token') is-invalid @enderror" placeholder="{{ $telegram->hasToken() ? '•••••••••••• saved' : 'Not configured' }}" autocomplete="new-password">
                    @error('telegram_bot_token')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="telegramChatId" class="form-label small">Chat ID</label>
                    <input type="text" id="telegramChatId" name="telegram_chat_id" class="form-control @error('telegram_chat_id') is-invalid @enderror" value="{{ old('telegram_chat_id') }}" placeholder="{{ $settings['telegram.chat_id'] ?: ($telegram->configured() ? 'Set in .env' : 'Not configured') }}" autocomplete="off">
                    @error('telegram_chat_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <button type="submit" form="telegramTestForm" name="find_chat" value="1" class="btn btn-sm btn-outline-secondary" @disabled(! $telegram->hasToken())>Find chat ID</button>
                <button type="submit" form="telegramTestForm" class="btn btn-sm btn-outline-secondary" @disabled(! $telegram->configured())>Send test alert</button>
                <span class="form-text mt-0">Uses the saved values, so save first.</span>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-credit-card-2-front me-2 text-accent"></i>Stripe</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">Publishable Key</label>
                    <input type="text" name="stripe_key" class="form-control" placeholder="{{ $mask($settings['stripe.key']) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Secret Key</label>
                    <input type="password" name="stripe_secret" class="form-control" placeholder="{{ $mask($settings['stripe.secret']) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Webhook Signing Secret</label>
                    <input type="password" name="stripe_webhook_secret" class="form-control" placeholder="{{ $mask($settings['stripe.webhook_secret']) }}">
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-box-seam me-2 text-accent"></i>Printful</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">API Key</label>
                    <input type="password" name="printful_api_key" class="form-control" placeholder="{{ $mask($settings['printful.api_key']) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Store ID</label>
                    <input type="text" name="printful_store_id" class="form-control" placeholder="{{ $mask($settings['printful.store_id']) }}">
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-truck me-2 text-accent"></i>CJDropshipping</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">API Key</label>
                    <input type="password" name="cj_api_key" class="form-control" placeholder="{{ $mask($settings['cj.api_key']) }}">
                    <div class="form-text">From your CJ dashboard: install the "API" app under Apps, then Settings &gt; API &gt; Add API &gt; copy the generated key (looks like <code>CJUserNum@api@...</code>).</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Shipping Method (logisticName)</label>
                    <input type="text" name="cj_logistic_name" class="form-control" placeholder="{{ $mask($settings['cj.logistic_name']) }}">
                    <div class="form-text">Required by CJ to submit an order — e.g. "CJPacket Ordinary". Must be a shipping method your CJ account/products can actually use; check CJ's Freight Calculation page or dashboard if an order is rejected for an invalid one.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Ships-From Country Code</label>
                    <input type="text" name="cj_from_country_code" class="form-control" placeholder="{{ $mask($settings['cj.from_country_code']) }}" maxlength="2">
                    <div class="form-text">Two-letter code for the country CJ ships from, e.g. "CN". Defaults to CN if left blank.</div>
                </div>
            </div>
            <div class="small text-muted-slate mt-2"><i class="bi bi-arrow-repeat me-1"></i>Access/refresh token rotation handled automatically by the credential service.</div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-stars me-2 text-accent"></i>Ollama Cloud (AI Product Scoring &amp; Research Chat)</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">API Key</label>
                    <input type="password" name="ollama_api_key" class="form-control" placeholder="{{ $mask($settings['ollama.api_key']) }}">
                    <div class="form-text">From <code>ollama.com/settings/keys</code>. Powers the "AI Score" button and the AI Research Assistant chat.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Model</label>
                    <input type="text" name="ollama_model" class="form-control" placeholder="{{ $settings['ollama.model'] ?: 'gemma4:31b (default)' }}">
                    <div class="form-text">The AI Research Assistant needs a model with tool/function-calling support — not every Ollama Cloud model has it. AI Score works with any chat model.</div>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-google me-2 text-accent"></i>Google Sign-In (OAuth)</h6>
            <div class="small text-muted-slate mb-3">Powers the "Continue with Google" button on sign in/register. Create an OAuth client under <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console &gt; APIs &amp; Services &gt; Credentials</a>, then add the authorized redirect URI below.</div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">Client ID</label>
                    <input type="text" name="google_client_id" class="form-control" placeholder="{{ $settings['google.client_id'] ? $mask($settings['google.client_id']) : 'Not configured' }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Client Secret</label>
                    <input type="password" name="google_client_secret" class="form-control" placeholder="{{ $mask($settings['google.client_secret']) }}">
                </div>
                <div class="col-12">
                    <label class="form-label small">Authorized redirect URI (copy into Google Cloud Console)</label>
                    <input type="text" class="form-control" value="{{ url('/auth/google/callback') }}" readonly onclick="this.select()">
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-file-earmark-spreadsheet me-2 text-accent"></i>Google Sheets Sync (Products &amp; Variants)</h6>
            <div class="small text-muted-slate mb-3">
                Mirrors every product/variant to a Google Sheet, and applies hand-edits made there back into the store.
                Create a service account with the Sheets API enabled in <a href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener">Google Cloud Console</a>,
                download its JSON key and paste it below, then share the target spreadsheet with that service account's email (Editor access).
            </div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">Spreadsheet ID</label>
                    <input type="text" name="google_sheets_spreadsheet_id" class="form-control" value="{{ old('google_sheets_spreadsheet_id', $settings['google_sheets.spreadsheet_id']) }}" placeholder="the long id in the sheet's URL">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Sync Token</label>
                    <div class="input-group">
                        <input type="text" id="sheetsSyncToken" name="google_sheets_sync_token" class="form-control" value="{{ old('google_sheets_sync_token', $settings['google_sheets.sync_token']) }}" placeholder="any random string">
                        <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('sheetsSyncToken').value = crypto.randomUUID()">Generate</button>
                    </div>
                    <div class="form-text">Also paste this exact value as <code>WEBHOOK_TOKEN</code> in the Sheet's Apps Script (Script Properties) — see <code>resources/google-apps-script/sheet-sync.gs</code>.</div>
                </div>
                <div class="col-12">
                    <label class="form-label small">Service Account JSON</label>
                    <textarea name="google_sheets_credentials_json" class="form-control" rows="4" placeholder="{{ $settings['google_sheets.credentials_json'] ? 'A key is saved — paste a new one to replace it.' : '{ "type": "service_account", "client_email": "...", "private_key": "...", ... }' }}"></textarea>
                    <div class="form-text">Left blank keeps the currently saved key. Paste the full downloaded JSON file's contents to replace it.</div>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-graph-up me-2 text-accent"></i>GA4 Reporting (Admin Dashboard)</h6>
            <div class="small text-muted-slate mb-3">
                Lets the <a href="{{ route('admin.analytics-ga4') }}">GA4 dashboard</a> page pull live traffic/behavior data straight from your GA4 property. Separate from the Measurement ID/API Secret above — those only <em>send</em> purchase events, this only <em>reads</em> reports.
                In <a href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener">Google Cloud Console</a> create a service account, enable the "Google Analytics Data API", download its JSON key and paste it below, then in GA4 Admin &gt; Property Access Management add that service account's email as a <strong>Viewer</strong>.
            </div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">GA4 Property ID</label>
                    <input type="text" name="ga4_property_id" class="form-control" value="{{ old('ga4_property_id', $settings['ga4.property_id']) }}" placeholder="e.g. 123456789 (GA4 Admin &gt; Property Settings)">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Service Account JSON</label>
                    <textarea name="ga4_reporting_credentials_json" class="form-control" rows="2" placeholder="{{ $settings['ga4.reporting_credentials_json'] ? 'A key is saved — paste a new one to replace it.' : '{ "type": "service_account", "client_email": "...", "private_key": "...", ... }' }}"></textarea>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-cart-plus me-2 text-accent"></i>AliExpress Importer (Chrome Extension)</h6>
            <div class="small text-muted-slate mb-3">Lets the one-click Chrome extension (<code>resources/chrome-extension/aliexpress-importer</code>) send a scraped product straight into the store as an Inactive product/variant set, pending review.</div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">Extension Token</label>
                    <div class="input-group">
                        <input type="text" id="aliexpressToken" name="aliexpress_extension_token" class="form-control" value="{{ old('aliexpress_extension_token', $settings['aliexpress_extension.token']) }}" placeholder="any random string">
                        <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('aliexpressToken').value = crypto.randomUUID()">Generate</button>
                    </div>
                    <div class="form-text">Paste this exact value into the extension's "Store settings" panel, along with this site's URL.</div>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3" id="aliexpress-api">
            <h6 class="mb-3"><i class="bi bi-bag-check me-2 text-accent"></i>AliExpress Dropshipping API</h6>
            <div class="small text-muted-slate mb-3">Places AliExpress orders and syncs tracking automatically. Orders are created <strong>unpaid</strong> — pay each one yourself under My Orders on aliexpress.com.</div>
            @error('aliexpress')
                <div class="alert alert-danger small py-2">{{ $message }}</div>
            @enderror
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small">App Key</label>
                    <input type="text" name="aliexpress_app_key" class="form-control" placeholder="{{ $settings['aliexpress.app_key'] ?: 'e.g. 565808' }}">
                    <div class="form-text">AliExpress Open Platform &gt; App Console &gt; your Drop Shipping app &gt; AppKey.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">App Secret</label>
                    <input type="password" name="aliexpress_app_secret" class="form-control" placeholder="{{ $mask($settings['aliexpress.app_secret']) }}" autocomplete="off">
                    <div class="form-text">Same page &gt; App Secret &gt; View. Don't click Reset there — that invalidates the saved secret.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Shipping Method (optional)</label>
                    <input type="text" name="aliexpress_logistics_service_name" class="form-control" placeholder="{{ $settings['aliexpress.logistics_service_name'] ?: 'blank = AliExpress default' }}">
                    <div class="form-text">An AliExpress delivery code such as <code>CAINIAO_FULFILLMENT_STD</code>, used for every item. Leave blank to let AliExpress choose.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Connection</label>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        @if ($aliExpressConnection && ! $aliExpressConnection['expired'])
                            <span class="badge text-bg-success">Connected{{ $aliExpressConnection['account'] ? ' — '.$aliExpressConnection['account'] : '' }}</span>
                            <a href="{{ route('admin.aliexpress.connect') }}" class="btn btn-sm btn-outline-secondary">Reconnect</a>
                            <button type="submit" form="aliexpressDisconnectForm" class="btn btn-sm btn-outline-danger">Disconnect</button>
                        @else
                            @if ($aliExpressConnection)
                                <span class="badge text-bg-danger">Expired</span>
                            @endif
                            <a href="{{ route('admin.aliexpress.connect') }}" class="btn btn-sm btn-accent">Connect AliExpress</a>
                        @endif
                    </div>
                    <div class="form-text">
                        @if ($aliExpressConnection && $aliExpressConnection['refresh_expires_at'])
                            Sign-in valid until {{ $aliExpressConnection['refresh_expires_at']->timezone(config('app.timezone'))->format('M j, Y g:i A') }} — reconnect before then.
                        @else
                            Save the App Key and Secret first, then sign in with your AliExpress dropshipper account.
                        @endif
                        Callback URL to register on AliExpress: <code>{{ route('admin.aliexpress.callback') }}</code>
                    </div>
                </div>
            </div>
        </div>

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-graph-up-arrow me-2 text-accent"></i>Marketing Attribution (server-side conversion events)</h6>
            <div class="small text-muted-slate mb-3">Optional — every service below no-ops safely when unconfigured. These send purchase/refund events server-side, alongside (not instead of) the browser-side pixels.</div>

            <div class="mb-3">
                <div class="fw-semibold small mb-2">Google Analytics 4 (Measurement Protocol)</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small">Measurement ID</label>
                        <input type="text" name="ga4_measurement_id" class="form-control" placeholder="{{ $settings['ga4.measurement_id'] ?: 'G-XXXXXXXXXX' }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">API Secret</label>
                        <input type="password" name="ga4_api_secret" class="form-control" placeholder="{{ $mask($settings['ga4.api_secret']) }}">
                        <div class="form-text">GA4 Admin &gt; Data Streams &gt; your stream &gt; Measurement Protocol API secrets.</div>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <div class="fw-semibold small mb-2">Meta Conversions API</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small">Pixel ID</label>
                        <input type="text" name="meta_pixel_id" class="form-control" placeholder="{{ $settings['meta.pixel_id'] ?: 'e.g. 123456789012345' }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Access Token</label>
                        <input type="password" name="meta_access_token" class="form-control" placeholder="{{ $mask($settings['meta.access_token']) }}">
                        <div class="form-text">Events Manager &gt; your pixel &gt; Settings &gt; Conversions API &gt; Generate access token.</div>
                    </div>
                </div>
            </div>

            <div>
                <div class="fw-semibold small mb-2">TikTok Events API</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small">Pixel Code</label>
                        <input type="text" name="tiktok_pixel_code" class="form-control" placeholder="{{ $settings['tiktok.pixel_code'] ?: 'e.g. CXXXXXXXXXXXXXXXXXXX' }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Access Token</label>
                        <input type="password" name="tiktok_access_token" class="form-control" placeholder="{{ $mask($settings['tiktok.access_token']) }}">
                        <div class="form-text">TikTok Events Manager &gt; your pixel &gt; Settings &gt; Generate Access Token.</div>
                    </div>
                </div>
            </div>
        </div>

        <button type="submit" class="btn btn-accent">Save Changes</button>
    </form>

    @php
        $webhookResults = \App\Services\Vendor\StockWebhooks::lastResults();
        $webhooksReachable = \App\Services\Vendor\StockWebhooks::reachable();
    @endphp
    <div class="table-admin p-4 mb-3" id="stock-webhooks">
        <h6 class="mb-3"><i class="bi bi-broadcast me-2 text-accent"></i>Vendor Stock Webhooks</h6>
        <div class="small text-muted-slate mb-3">Lets vendors tell this site the moment stock changes. Register CJ and Printful once; after that it is renewed every day and new products are added. This turns off any order and logistics webhooks set up on the same CJ account.</div>
        @if (session('webhooksStatus'))
            <div class="alert alert-success small py-2">{{ session('webhooksStatus') }}</div>
        @endif
        @error('stock_webhooks')
            <div class="alert alert-danger small py-2">{{ $message }}</div>
        @enderror
        @if ($webhookResults)
            @foreach ($webhookResults['vendors'] as $vendor => $result)
                <div class="small mb-1">
                    <i class="bi {{ $result['ok'] ? 'bi-check-circle text-success' : 'bi-x-circle text-danger' }} me-1"></i><strong>{{ \App\Services\Vendor\ProductStockMonitor::VENDORS[$vendor] }}:</strong> {{ $result['message'] }}
                </div>
            @endforeach
            <div class="form-text mb-2">Last registered {{ $webhookResults['at']->diffForHumans() }}.</div>
        @endif
        <form action="{{ route('admin.settings-gateways.stock-webhooks') }}" method="POST" class="mt-3" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Registering, this can take a minute…'">
            @csrf
            @if ($webhookResults && ! $webhookResults['vendors']['printful']['ok'])
                <div class="form-check small mb-2">
                    <input type="checkbox" class="form-check-input" id="replaceWebhook" name="replace" value="1">
                    <label for="replaceWebhook" class="form-check-label">Replace a Printful webhook that points to another site</label>
                </div>
            @endif
            <button type="submit" class="btn btn-outline-secondary btn-sm" @disabled(! $webhooksReachable)>{{ $webhookResults ? 'Register again' : 'Register webhooks' }}</button>
            @unless ($webhooksReachable)
                <span class="form-text ms-2">Save the store's https:// address under Store Address first.</span>
            @endunless
        </form>

        @if ($webhooksReachable && \App\Services\Vendor\StockWebhooks::token())
            <div class="mt-4">
                <label for="aliexpressWebhookUrl" class="form-label small">AliExpress Callback URL</label>
                <div class="input-group">
                    <input type="password" id="aliexpressWebhookUrl" class="form-control" value="{{ \App\Services\Vendor\StockWebhooks::callbackUrl('aliexpress') }}" readonly autocomplete="off">
                    <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('aliexpressWebhookUrl').value).then(() => this.textContent = 'Copied')">Copy</button>
                </div>
                <div class="form-text">AliExpress has to be set up by hand: paste this under App Console &gt; Webhooks, press Verify, tick message types 51, 53 and 61, then Save. Keep this address private.</div>
            </div>
        @endif
    </div>

    @php $methodNames = fn (array $methods) => collect($methods)->map(fn ($method) => Str::headline($method))->implode(', '); @endphp
    <div class="table-admin p-4 mb-3">
        <h6 class="mb-3"><i class="bi bi-credit-card me-2 text-accent"></i>Storefront Payment Icons</h6>
        <div class="small text-muted-slate mb-3">The shop shows icons for the payment methods switched on in Stripe. They update every hour, or right away with the button below.</div>
        <div class="small mb-2"><strong>Showing now:</strong> {{ $methodNames($paymentMethods->active()) ?: 'none' }}</div>
        @if ($paymentMethods->needingDomain())
            <div class="small mb-2"><strong>Waiting for your domain:</strong> {{ $methodNames($paymentMethods->needingDomain()) }}. Add <code>{{ $paymentMethods->domain() }}</code> under Payment method domains in Stripe, in the same mode (test or live) as your keys, then refresh.</div>
        @endif
        <form action="{{ route('admin.settings-gateways.payment-icons') }}" method="POST" class="mt-3">
            @csrf
            <button type="submit" class="btn btn-outline-secondary btn-sm">Refresh icons from Stripe now</button>
        </form>
    </div>

    <div class="table-admin p-4 mb-3">
        <h6 class="mb-3"><i class="bi bi-arrow-repeat me-2 text-accent"></i>Google Sheets Backfill</h6>
        <div class="small text-muted-slate mb-3">New products/variants sync to the Sheet automatically as they're created or edited. Products that already existed before Sheets sync was configured won't appear on their own — run this once after setting it up above (safe to re-run anytime).</div>
        <form action="{{ route('admin.settings-gateways.google-sheets-backfill') }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-outline-secondary btn-sm">Push existing products &amp; variants to the Sheet now</button>
        </form>
    </div>

    <form id="telegramTestForm" action="{{ route('admin.settings-gateways.telegram-test') }}" method="POST">
        @csrf
    </form>

    <form id="aliexpressDisconnectForm" action="{{ route('admin.aliexpress.disconnect') }}" method="POST" onsubmit="return confirm('Disconnect AliExpress? Orders won\'t be placed or tracked there until you connect again.')">
        @csrf
        @method('DELETE')
    </form>
</x-admin-layout>
