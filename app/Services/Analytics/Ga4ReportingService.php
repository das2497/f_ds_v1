<?php

namespace App\Services\Analytics;

use App\Models\AppSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Reads traffic/behavior/demographic data out of the GA4 property itself
 * (Google Analytics Data API v1beta `runReport`) for the admin dashboard —
 * a separate concern from Ga4MeasurementProtocolService, which only
 * *sends* purchase/refund hits into GA4. Google never serves query results
 * for a hit "live" through the Data API (there's a processing lag), so
 * this is for the trends/breakdowns GA4 computes, not the moment a hit
 * lands.
 *
 * The service-account JWT bearer token is hand-signed with openssl, same
 * as GoogleSheetsService — see that class's docblock for why this avoids
 * google/apiclient.
 *
 * Every report is cached (REPORT_CACHE_SECONDS, realtime much shorter) so
 * the dashboard is fast and stays well inside the Data API's quota, and a
 * "last good" copy of each report is kept for a week: when Google can't be
 * reached, the dashboard shows that copy, marked stale, instead of nothing.
 */
class Ga4ReportingService
{
    private const BASE_URL = 'https://analyticsdata.googleapis.com/v1beta';

    public const REPORT_CACHE_SECONDS = 900;

    public const REALTIME_CACHE_SECONDS = 60;

    private const LAST_GOOD_DAYS = 7;

    /** Oldest fetch time of any report served in this request. */
    private ?Carbon $oldestFetchedAt = null;

    /** Whether any report in this request came from the last-good fallback. */
    private bool $servedStale = false;

    /** The last error Google returned in this request, if any. */
    private ?Throwable $lastFailure = null;

    public function configured(): bool
    {
        return filled($this->propertyId()) && filled($this->credentialsConfig());
    }

    /**
     * @return array{totalUsers: int, sessions: int, screenPageViews: int, averageSessionDuration: float, bounceRate: float, keyEvents: int}
     */
    public function overview(Carbon $from, Carbon $to): array
    {
        $row = $this->runReport($from, $to, [], [
            'totalUsers', 'sessions', 'screenPageViews', 'averageSessionDuration', 'bounceRate', 'keyEvents',
        ])->first();

        return [
            'totalUsers' => (int) ($row['totalUsers'] ?? 0),
            'sessions' => (int) ($row['sessions'] ?? 0),
            'screenPageViews' => (int) ($row['screenPageViews'] ?? 0),
            'averageSessionDuration' => round((float) ($row['averageSessionDuration'] ?? 0), 1),
            'bounceRate' => round((float) ($row['bounceRate'] ?? 0) * 100, 1),
            'keyEvents' => (int) ($row['keyEvents'] ?? 0),
        ];
    }

    /**
     * Purchases and revenue as GA4 recorded them — compared on the
     * dashboard with the store's own orders to show how much GA4 misses.
     *
     * @return array{purchases: int, revenue: float}
     */
    public function ecommerceTotals(Carbon $from, Carbon $to): array
    {
        $row = $this->runReport($from, $to, [], ['ecommercePurchases', 'purchaseRevenue'])->first();

        return [
            'purchases' => (int) ($row['ecommercePurchases'] ?? 0),
            'revenue' => round((float) ($row['purchaseRevenue'] ?? 0), 2),
        ];
    }

    /**
     * One row per day of the range, days without traffic included as zeros
     * (GA4 leaves them out), so the chart's timeline has no silent gaps.
     *
     * @return Collection<int, array{date: string, isoDate: string, totalUsers: int, sessions: int, screenPageViews: int, keyEvents: int}>
     */
    public function dailyTrend(Carbon $from, Carbon $to): Collection
    {
        $rowsByDate = $this->runReport($from, $to, ['date'], ['totalUsers', 'sessions', 'screenPageViews', 'keyEvents'], orderByDimension: 'date')
            ->keyBy('date');

        $days = collect();

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $row = $rowsByDate->get($day->format('Ymd'));

            $days->push([
                'date' => $day->format('M j'),
                'isoDate' => $day->toDateString(),
                'totalUsers' => (int) ($row['totalUsers'] ?? 0),
                'sessions' => (int) ($row['sessions'] ?? 0),
                'screenPageViews' => (int) ($row['screenPageViews'] ?? 0),
                'keyEvents' => (int) ($row['keyEvents'] ?? 0),
            ]);
        }

        return $days;
    }

    /**
     * @return Collection<int, array{channel: string, sessions: int, totalUsers: int, keyEvents: int}>
     */
    public function trafficByChannel(Carbon $from, Carbon $to, int $limit = 10): Collection
    {
        return $this->runReport($from, $to, ['sessionDefaultChannelGroup'], ['sessions', 'totalUsers', 'keyEvents'], orderByMetric: 'sessions', limit: $limit)
            ->map(fn ($row) => [
                'channel' => $row['sessionDefaultChannelGroup'] ?: '(not set)',
                'sessions' => (int) $row['sessions'],
                'totalUsers' => (int) $row['totalUsers'],
                'keyEvents' => (int) $row['keyEvents'],
            ]);
    }

    /**
     * @return Collection<int, array{device: string, sessions: int, totalUsers: int}>
     */
    public function byDevice(Carbon $from, Carbon $to): Collection
    {
        return $this->runReport($from, $to, ['deviceCategory'], ['sessions', 'totalUsers'], orderByMetric: 'sessions')
            ->map(fn ($row) => [
                'device' => ucfirst($row['deviceCategory'] ?: 'unknown'),
                'sessions' => (int) $row['sessions'],
                'totalUsers' => (int) $row['totalUsers'],
            ]);
    }

    /**
     * @return Collection<int, array{country: string, countryCode: string, totalUsers: int, sessions: int, share: float}>
     */
    public function byCountry(Carbon $from, Carbon $to, int $limit = 10): Collection
    {
        $rows = $this->runReport($from, $to, ['country', 'countryId'], ['totalUsers', 'sessions'], orderByMetric: 'totalUsers', limit: $limit);
        $totalUsers = max(1, (int) $rows->sum(fn ($row) => (int) $row['totalUsers']));

        return $rows->map(fn ($row) => [
            'country' => $row['country'] ?: '(not set)',
            'countryCode' => strtoupper((string) ($row['countryId'] ?? '')),
            'totalUsers' => (int) $row['totalUsers'],
            'sessions' => (int) $row['sessions'],
            'share' => round((int) $row['totalUsers'] / $totalUsers * 100, 1),
        ]);
    }

    /**
     * Where visits from one channel landed, for the channel drill-down.
     *
     * @return Collection<int, array{page: string, sessions: int, keyEvents: int}>
     */
    public function landingPagesForChannel(Carbon $from, Carbon $to, string $channel, int $limit = 10): Collection
    {
        return $this->runReport($from, $to, ['landingPagePlusQueryString'], ['sessions', 'keyEvents'], orderByMetric: 'sessions', limit: $limit, dimensionFilter: [
            'filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => $channel]],
        ])->map(fn ($row) => [
            'page' => $row['landingPagePlusQueryString'] ?: '(not set)',
            'sessions' => (int) $row['sessions'],
            'keyEvents' => (int) $row['keyEvents'],
        ])->values();
    }

    /**
     * @return Collection<int, array{path: string, screenPageViews: int}>
     */
    public function topPages(Carbon $from, Carbon $to, int $limit = 10): Collection
    {
        return $this->runReport($from, $to, ['pagePath'], ['screenPageViews'], orderByMetric: 'screenPageViews', limit: $limit)
            ->map(fn ($row) => [
                'path' => $row['pagePath'],
                'screenPageViews' => (int) $row['screenPageViews'],
            ]);
    }

    /**
     * Active users right now — GA4's Realtime API counts activity from
     * roughly the last 30 minutes, with no processing lag (unlike
     * runReport above), so this is what a "Live Now" indicator polls.
     */
    public function realtimeActiveUsers(): int
    {
        $row = $this->runRealtimeReport([], ['activeUsers'])->first();

        return (int) ($row['activeUsers'] ?? 0);
    }

    /**
     * @return Collection<int, array{page: string, activeUsers: int}>
     */
    public function realtimeTopPages(int $limit = 5): Collection
    {
        return $this->runRealtimeReport(['unifiedScreenName'], ['activeUsers'], orderByMetric: 'activeUsers', limit: $limit)
            ->map(fn ($row) => [
                'page' => $row['unifiedScreenName'] ?: '(not set)',
                'activeUsers' => (int) $row['activeUsers'],
            ]);
    }

    /**
     * When the oldest report on the page was fetched from Google, or null
     * if nothing has been fetched in this request.
     */
    public function dataFetchedAt(): ?Carbon
    {
        return $this->oldestFetchedAt;
    }

    /**
     * Whether any report served in this request is an older copy, shown
     * because Google could not be reached.
     */
    public function servedStaleData(): bool
    {
        return $this->servedStale;
    }

    /**
     * The last error Google returned in this request, even one covered up
     * by serving a stale copy.
     */
    public function lastFailure(): ?Throwable
    {
        return $this->lastFailure;
    }

    /**
     * Drops every cached report (the "last good" copies stay) so the next
     * request asks Google again.
     */
    public function flushCache(): void
    {
        Cache::forever($this->cacheVersionKey(), $this->cacheVersion() + 1);
    }

    /**
     * @param  array<int, string>  $dimensions
     * @param  array<int, string>  $metrics
     * @param  array<string, mixed>|null  $dimensionFilter  a Data API FilterExpression
     * @return Collection<int, array<string, string>> each row keyed by dimension/metric name
     */
    private function runReport(Carbon $from, Carbon $to, array $dimensions, array $metrics, ?string $orderByDimension = null, ?string $orderByMetric = null, ?int $limit = null, ?array $dimensionFilter = null): Collection
    {
        $body = [
            'dateRanges' => [['startDate' => $from->toDateString(), 'endDate' => $to->toDateString()]],
            ...$this->reportBody($dimensions, $metrics, $orderByDimension, $orderByMetric, $limit),
            ...($dimensionFilter ? ['dimensionFilter' => $dimensionFilter] : []),
        ];

        return $this->cachedReport('runReport', $body, self::REPORT_CACHE_SECONDS);
    }

    /**
     * @param  array<int, string>  $dimensions
     * @param  array<int, string>  $metrics
     * @return Collection<int, array<string, string>> each row keyed by dimension/metric name
     */
    private function runRealtimeReport(array $dimensions, array $metrics, ?string $orderByMetric = null, ?int $limit = null): Collection
    {
        return $this->cachedReport('runRealtimeReport', $this->reportBody($dimensions, $metrics, null, $orderByMetric, $limit), self::REALTIME_CACHE_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Collection<int, array<string, string>>
     */
    private function cachedReport(string $endpoint, array $body, int $ttlSeconds): Collection
    {
        $hash = md5($endpoint.json_encode($body));
        $property = $this->propertyId();
        $freshKey = "ga4:report:{$property}:v{$this->cacheVersion()}:{$hash}";
        $lastGoodKey = "ga4:report:{$property}:last-good:{$hash}";

        $cached = Cache::get($freshKey);

        if (! is_array($cached)) {
            try {
                $cached = ['rows' => $this->runCollectedReport($endpoint, $body)->all(), 'fetched_at' => now()->getTimestamp(), 'stale' => false];
                Cache::put($lastGoodKey, $cached, now()->addDays(self::LAST_GOOD_DAYS));
                Cache::put($freshKey, $cached, $ttlSeconds);
            } catch (Throwable $e) {
                $this->lastFailure = $e;
                $lastGood = Cache::get($lastGoodKey);

                if (! is_array($lastGood)) {
                    throw $e;
                }

                report($e);
                // Serve the old copy for a minute, then ask Google again —
                // short enough to recover quickly, long enough that a dead
                // API doesn't add a timeout to every page view.
                $cached = [...$lastGood, 'stale' => true];
                Cache::put($freshKey, $cached, self::REALTIME_CACHE_SECONDS);
            }
        }

        if ($cached['stale'] ?? false) {
            $this->servedStale = true;
        }

        $fetchedAt = Carbon::createFromTimestamp($cached['fetched_at']);

        if ($this->oldestFetchedAt === null || $fetchedAt->lt($this->oldestFetchedAt)) {
            $this->oldestFetchedAt = $fetchedAt;
        }

        return collect($cached['rows']);
    }

    private function cacheVersion(): int
    {
        return (int) Cache::get($this->cacheVersionKey(), 1);
    }

    private function cacheVersionKey(): string
    {
        return "ga4:report:{$this->propertyId()}:version";
    }

    /**
     * @param  array<int, string>  $dimensions
     * @param  array<int, string>  $metrics
     * @return array<string, mixed>
     */
    private function reportBody(array $dimensions, array $metrics, ?string $orderByDimension, ?string $orderByMetric, ?int $limit): array
    {
        $body = [
            'dimensions' => array_map(fn ($name) => ['name' => $name], $dimensions),
            'metrics' => array_map(fn ($name) => ['name' => $name], $metrics),
        ];

        if ($orderByDimension) {
            $body['orderBys'] = [['dimension' => ['dimensionName' => $orderByDimension]]];
        } elseif ($orderByMetric) {
            $body['orderBys'] = [['metric' => ['metricName' => $orderByMetric], 'desc' => true]];
        }

        if ($limit) {
            $body['limit'] = $limit;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Collection<int, array<string, string>> each row keyed by dimension/metric name
     */
    private function runCollectedReport(string $endpoint, array $body): Collection
    {
        if (! $this->configured()) {
            throw new RuntimeException('GA4 reporting is not configured.');
        }

        $response = Http::withToken($this->accessToken())
            ->timeout(15)
            ->post(self::BASE_URL."/properties/{$this->propertyId()}:{$endpoint}", $body)
            ->throw();

        $dimensionNames = collect($response->json('dimensionHeaders', []))->pluck('name');
        $metricNames = collect($response->json('metricHeaders', []))->pluck('name');

        return collect($response->json('rows', []))->map(function ($row) use ($dimensionNames, $metricNames) {
            $values = [];

            foreach ($dimensionNames as $i => $name) {
                $values[$name] = $row['dimensionValues'][$i]['value'] ?? '';
            }

            foreach ($metricNames as $i => $name) {
                $values[$name] = $row['metricValues'][$i]['value'] ?? '0';
            }

            return $values;
        });
    }

    private function accessToken(): string
    {
        return Cache::remember('google_analytics_access_token', 3000, function () {
            $credentials = $this->credentialsConfig();

            if ($credentials === null) {
                throw new RuntimeException('GA4 reporting credentials are not configured.');
            }

            $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signedJwt($credentials),
            ])->throw();

            return $response->json('access_token');
        });
    }

    /**
     * @param  array<string, mixed>  $credentials  the decoded service account JSON
     */
    private function signedJwt(array $credentials): string
    {
        $now = time();

        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $privateKey = openssl_pkey_get_private($credentials['private_key']);

        if ($privateKey === false) {
            throw new RuntimeException('GA4 reporting service account private key is invalid.');
        }

        openssl_sign("{$header}.{$claims}", $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return "{$header}.{$claims}.".$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function propertyId(): ?string
    {
        return AppSetting::get('ga4.property_id') ?: config('services.ga4.property_id');
    }

    /**
     * @return array<string, mixed>|null the decoded service account JSON
     */
    private function credentialsConfig(): ?array
    {
        $json = AppSetting::get('ga4.reporting_credentials_json');

        if (blank($json)) {
            $path = config('services.ga4.reporting_credentials_path');
            $json = $path && is_file(base_path($path)) ? file_get_contents(base_path($path)) : null;
        }

        if (blank($json)) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) && filled($decoded['private_key'] ?? null) && filled($decoded['client_email'] ?? null)
            ? $decoded
            : null;
    }
}
