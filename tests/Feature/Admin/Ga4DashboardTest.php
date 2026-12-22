<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendTelegramAlert;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Analytics\Ga4ReportingService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class Ga4DashboardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reports the fake API should fail with a 500/503: a first dimension
     * name, '' for the overview, or '*' for every report.
     *
     * @var list<string>
     */
    private array $failingReports = [];

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function configureGa4Reporting(): void
    {
        AppSetting::set('ga4.property_id', '123456789');
        AppSetting::set('ga4.reporting_credentials_json', json_encode([
            'client_email' => 'reporting@example.iam.gserviceaccount.com',
            'private_key' => $this->fakePrivateKeyPem(),
        ]));
    }

    private function fakePrivateKeyPem(): string
    {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $pem);

        return $pem;
    }

    /**
     * Fakes GA4's token endpoint and the Data API's runReport endpoint,
     * building a response shaped to whatever dimensions/metrics the
     * service actually asked for — the real API echoes back the
     * dimension/metric headers in request order, so a static fixture
     * would silently mismatch them.
     */
    private function fakeGa4ReportingApi(?array $priorOverview = null): void
    {
        $fixtures = [
            '' => [[], ['totalUsers' => '120', 'sessions' => '150', 'screenPageViews' => '300', 'averageSessionDuration' => '45.5', 'bounceRate' => '0.42', 'keyEvents' => '10', 'activeUsers' => '7', 'ecommercePurchases' => '2', 'purchaseRevenue' => '80.00']],
            'date' => [
                ['20240601', '20240602'],
                ['totalUsers' => ['60', '65'], 'sessions' => ['70', '75'], 'screenPageViews' => ['140', '160'], 'keyEvents' => ['4', '6']],
            ],
            'sessionDefaultChannelGroup' => [
                ['Organic Search', 'Paid Search'],
                ['sessions' => ['100', '50'], 'totalUsers' => ['90', '40'], 'keyEvents' => ['8', '2']],
            ],
            'deviceCategory' => [
                ['mobile', 'desktop'],
                ['sessions' => ['90', '60'], 'totalUsers' => ['80', '55']],
            ],
            'country' => [
                ['United States', 'Sri Lanka'],
                ['totalUsers' => ['70', '30'], 'sessions' => ['90', '40']],
            ],
            'pagePath' => [
                ['/', '/products'],
                ['screenPageViews' => ['200', '100']],
            ],
            'landingPagePlusQueryString' => [
                ['/products?utm_source=google', '/'],
                ['sessions' => ['60', '40'], 'keyEvents' => ['3', '1']],
            ],
            'unifiedScreenName' => [
                ['Home', 'Product Page'],
                ['activeUsers' => ['5', '3']],
            ],
        ];

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'analyticsdata.googleapis.com/*' => function (ClientRequest $request) use ($fixtures, $priorOverview) {
                $body = $request->data();
                $dimensionNames = collect($body['dimensions'] ?? [])->pluck('name')->all();
                $metricNames = collect($body['metrics'] ?? [])->pluck('name')->all();
                $key = $dimensionNames[0] ?? '';

                if (in_array('*', $this->failingReports, true) || in_array($key, $this->failingReports, true)) {
                    return Http::response(['error' => 'unavailable'], 503);
                }

                [$dimensionValues, $metricColumns] = $fixtures[$key];

                // The prior-period overview is the request whose date range
                // ends before today.
                if ($key === '' && $priorOverview !== null && ($body['dateRanges'][0]['endDate'] ?? null) !== now()->toDateString()) {
                    $metricColumns = [...$metricColumns, ...$priorOverview];
                }
                $rowCount = $key === '' ? 1 : count($dimensionValues);

                $rows = [];
                for ($i = 0; $i < $rowCount; $i++) {
                    $rows[] = [
                        'dimensionValues' => array_map(fn () => ['value' => $dimensionValues[$i]], $dimensionNames),
                        'metricValues' => array_map(fn ($name) => ['value' => $key === '' ? $metricColumns[$name] : $metricColumns[$name][$i]], $metricNames),
                    ];
                }

                return Http::response([
                    'dimensionHeaders' => array_map(fn ($name) => ['name' => $name], $dimensionNames),
                    'metricHeaders' => array_map(fn ($name) => ['name' => $name], $metricNames),
                    'rows' => $rows,
                ]);
            },
        ]);
    }

    public function test_the_page_prompts_setup_when_ga4_reporting_is_not_configured(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk();
        $response->assertSee("GA4 reporting isn't connected yet", false);
    }

    public function test_the_page_shows_live_ga4_data_when_configured(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk();
        $response->assertSee('120'); // totalUsers
        $response->assertSee('150'); // sessions
        $response->assertSee('300'); // screenPageViews
        $response->assertSee('Organic Search');
        $response->assertSee('United States');
        $response->assertSee('/products');
    }

    public function test_the_page_shows_an_error_state_when_the_ga4_api_call_fails(): void
    {
        $this->configureGa4Reporting();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'analyticsdata.googleapis.com/*' => Http::response(['error' => 'denied'], 403),
        ]);

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk();
        $response->assertSee("Couldn't load Google Analytics", false);
    }

    public function test_the_realtime_endpoint_returns_active_users_and_top_pages(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->getJson(route('admin.analytics-ga4.realtime'));

        $response->assertOk()->assertJson([
            'configured' => true,
            'activeUsers' => 7,
            'topPages' => [
                ['page' => 'Home', 'activeUsers' => 5],
                ['page' => 'Product Page', 'activeUsers' => 3],
            ],
        ]);
    }

    public function test_the_realtime_endpoint_reports_not_configured(): void
    {
        $response = $this->actingAs($this->admin())->getJson(route('admin.analytics-ga4.realtime'));

        $response->assertOk()->assertExactJson(['configured' => false]);
    }

    public function test_the_realtime_endpoint_reports_an_error_without_crashing(): void
    {
        $this->configureGa4Reporting();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'analyticsdata.googleapis.com/*' => Http::response(['error' => 'denied'], 403),
        ]);

        $response = $this->actingAs($this->admin())->getJson(route('admin.analytics-ga4.realtime'));

        $response->assertStatus(502)->assertJson(['configured' => true, 'error' => true]);
    }

    public function test_a_change_from_a_tiny_prior_period_is_shown_as_a_count_not_a_huge_percentage(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi(['totalUsers' => '0', 'sessions' => '100', 'screenPageViews' => '1', 'keyEvents' => '10']);

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk()
            ->assertSee('+299 vs 1 in prior period')
            ->assertSee('New — none in prior period')
            ->assertSee('+50.0% vs prior period')
            ->assertSee('No change vs prior period')
            ->assertDontSee('29900%');
    }

    public function test_session_duration_is_shown_in_minutes_and_seconds(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        // averageSessionDuration fixture is 45.5 seconds.
        $response->assertOk()->assertSee('Avg. session duration <strong>46s</strong>', false);
    }

    public function test_days_without_traffic_are_filled_in_as_zero(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $trend = app(Ga4ReportingService::class)
            ->dailyTrend(now()->setDate(2024, 6, 1)->startOfDay(), now()->setDate(2024, 6, 4)->endOfDay());

        $this->assertSame(['Jun 1', 'Jun 2', 'Jun 3', 'Jun 4'], $trend->pluck('date')->all());
        $this->assertSame([70, 75, 0, 0], $trend->pluck('sessions')->all());
    }

    public function test_reports_are_cached_between_page_loads_until_refreshed(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.analytics-ga4'))->assertOk();
        $requestsAfterFirstLoad = count(Http::recorded());

        $this->actingAs($admin)->get(route('admin.analytics-ga4'))->assertOk()->assertSee('GA4 updated');
        $this->assertCount($requestsAfterFirstLoad, Http::recorded());

        $this->actingAs($admin)->post(route('admin.analytics-ga4.refresh'), ['range' => '7d'])
            ->assertRedirect(route('admin.analytics-ga4', ['range' => '7d']));
        $this->actingAs($admin)->get(route('admin.analytics-ga4'))->assertOk();
        $this->assertGreaterThan($requestsAfterFirstLoad, count(Http::recorded()));
    }

    public function test_the_last_good_data_is_shown_when_google_stops_answering(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.analytics-ga4'))->assertOk();

        app(Ga4ReportingService::class)->flushCache();
        $this->failingReports = ['*'];

        $response = $this->actingAs($admin)->get(route('admin.analytics-ga4'));

        $response->assertOk()
            ->assertSee("Google Analytics can't be reached right now", false)
            ->assertSee('Organic Search');
    }

    public function test_one_failing_section_does_not_break_the_rest_of_the_dashboard(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();
        $this->failingReports = ['country'];

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk()
            ->assertSee('Organic Search')
            ->assertSee("This section couldn't load. Try Refresh.");
    }

    public function test_admins_are_alerted_when_google_refuses_the_service_account(): void
    {
        config(['services.telegram.bot_token' => 'token', 'services.telegram.chat_id' => '42']);
        Queue::fake();
        $this->configureGa4Reporting();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'analyticsdata.googleapis.com/*' => Http::response(['error' => 'denied'], 403),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.analytics-ga4'))
            ->assertSee('Google refused the service account');
        $this->actingAs($admin)->get(route('admin.analytics-ga4'));

        Queue::assertPushed(SendTelegramAlert::class, 1);
        Queue::assertPushed(fn (SendTelegramAlert $job) => str_contains($job->html, 'Google Analytics reports are not loading'));
    }

    public function test_the_dashboard_compares_ga4_purchases_with_store_orders(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        $response->assertOk()
            ->assertSee('GA4 recorded <strong>2</strong> of 0 orders', false)
            ->assertSee('Website Traffic');
    }

    public function test_a_custom_range_compared_with_last_year_is_shown(): void
    {
        $this->travelTo('2026-12-22 12:00:00');
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4', [
            'range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-10', 'compare' => 'year',
        ]));

        $response->assertOk()
            ->assertSee('Dec 1, 2026 – Dec 10, 2026')
            ->assertSee('compared with Dec 1, 2025 – Dec 10, 2025');
    }

    public function test_an_invalid_custom_range_falls_back_to_the_last_30_days(): void
    {
        $this->travelTo('2026-12-22 12:00:00');

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4', [
            'range' => 'custom', 'from' => '2026-12-10', 'to' => '2027-01-05',
        ]));

        $response->assertOk()->assertSee('Nov 23, 2026 – Dec 22, 2026');
    }

    public function test_devices_and_countries_show_their_share(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4'));

        // 90 of 150 device sessions; 70 of 100 users.
        $response->assertOk()
            ->assertSee('<strong>60%</strong>', false)
            ->assertSee('70%');
    }

    public function test_the_channel_drill_down_returns_landing_pages_for_that_channel(): void
    {
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->getJson(route('admin.analytics-ga4.channel-pages', ['channel' => 'Organic Search']));

        $response->assertOk()->assertJson([
            'channel' => 'Organic Search',
            'pages' => [['page' => '/products?utm_source=google', 'sessions' => 60, 'keyEvents' => 3]],
        ]);
        Http::assertSent(fn (ClientRequest $request) => ($request->data()['dimensionFilter']['filter']['stringFilter']['value'] ?? null) === 'Organic Search');
    }

    public function test_the_period_can_be_exported_as_csv(): void
    {
        $this->travelTo('2026-12-22 12:00:00');
        $this->configureGa4Reporting();
        $this->fakeGa4ReportingApi();

        $response = $this->actingAs($this->admin())->get(route('admin.analytics-ga4.export', ['range' => '7d']));

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Period,"2026-12-16 to 2026-12-22"', $csv);
        $this->assertStringContainsString('"Net revenue",0', $csv);
        $this->assertStringContainsString('"GA4 users",120', $csv);
        $this->assertSame(7, preg_match_all('/^2026-12-\d{2},/m', $csv));
    }
}
