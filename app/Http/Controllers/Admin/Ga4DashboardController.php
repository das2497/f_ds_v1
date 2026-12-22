<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Alerts\AdminAlerts;
use App\Services\Analytics\Ga4ReportingService;
use App\Services\Analytics\StoreEcommerceReport;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class Ga4DashboardController extends Controller
{
    /**
     * Below this many in the prior period a percentage says more about the
     * tiny base than the change ("+54600%"), so the change is shown as a
     * plain count instead.
     */
    private const SMALL_BASE = 20;

    public function __construct(
        private readonly Ga4ReportingService $ga4,
        private readonly AdminAlerts $alerts,
        private readonly StoreEcommerceReport $store,
    ) {}

    public function index(Request $request): View
    {
        $period = $this->period($request);
        ['from' => $from, 'to' => $to, 'priorFrom' => $priorFrom, 'priorTo' => $priorTo] = $period;

        $base = [
            ...$period,
            'timezone' => config('app.timezone'),
            'ecommerce' => $this->ecommerce($from, $to, $priorFrom, $priorTo),
        ];

        if (! $this->ga4->configured()) {
            return view('admin.analytics-ga4.index', [...$base, 'configured' => false, 'error' => null]);
        }

        try {
            $overview = $this->ga4->overview($from, $to);
        } catch (Throwable $e) {
            report($e);
            $this->alertFailure($e);

            return view('admin.analytics-ga4.index', [...$base, 'configured' => true, 'error' => $this->failureMessage($e)]);
        }

        // Each section loads on its own: one failing report shows a notice
        // in its own card instead of taking the whole dashboard down.
        $sectionErrors = [];
        $section = function (string $name, Closure $load, mixed $fallback) use (&$sectionErrors): mixed {
            try {
                return $load();
            } catch (Throwable $e) {
                report($e);
                $sectionErrors[$name] = true;

                return $fallback;
            }
        };

        $priorOverview = $section('comparison', fn () => $this->ga4->overview($priorFrom, $priorTo), null);

        $data = [
            ...$base,
            'configured' => true,
            'error' => null,
            'overview' => $overview,
            'avgSessionDuration' => $this->formatDuration($overview['averageSessionDuration']),
            'overviewDelta' => collect(['totalUsers', 'sessions', 'screenPageViews', 'keyEvents'])
                ->mapWithKeys(fn (string $metric) => [$metric => $priorOverview === null
                    ? null
                    : $this->compare($overview[$metric], $priorOverview[$metric], 'count')])
                ->all(),
            'dailyTrend' => $section('trend', fn () => $this->ga4->dailyTrend($from, $to), collect()),
            'priorDailyTrend' => $section('priorTrend', fn () => $this->ga4->dailyTrend($priorFrom, $priorTo), collect()),
            'trafficByChannel' => $section('channel', fn () => $this->ga4->trafficByChannel($from, $to), collect()),
            'byDevice' => $section('device', fn () => $this->ga4->byDevice($from, $to), collect()),
            'byCountry' => $section('country', fn () => $this->ga4->byCountry($from, $to), collect()),
            'topPages' => $section('pages', fn () => $this->ga4->topPages($from, $to), collect()),
            'ga4Ecommerce' => $section('ga4Ecommerce', fn () => $this->ga4->ecommerceTotals($from, $to), null),
        ];

        if ($failure = $this->ga4->lastFailure()) {
            $this->alertFailure($failure);
        }

        return view('admin.analytics-ga4.index', [
            ...$data,
            'sectionErrors' => $sectionErrors,
            'fetchedAt' => $this->ga4->dataFetchedAt(),
            'stale' => $this->ga4->servedStaleData(),
        ]);
    }

    /**
     * Polled client-side every few seconds for the "Live Now" indicator —
     * kept separate from index() so a slow/broken GA4 call here never
     * breaks the full dashboard page, just the live badge.
     */
    public function realtime(): JsonResponse
    {
        if (! $this->ga4->configured()) {
            return response()->json(['configured' => false]);
        }

        try {
            return response()->json([
                'configured' => true,
                'activeUsers' => $this->ga4->realtimeActiveUsers(),
                'topPages' => $this->ga4->realtimeTopPages(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['configured' => true, 'error' => true], 502);
        }
    }

    /**
     * Throws away the cached reports so the next page load asks Google for
     * fresh numbers.
     */
    public function refresh(Request $request): RedirectResponse
    {
        $this->ga4->flushCache();

        return redirect()
            ->route('admin.analytics-ga4', $this->period($request)['query'])
            ->with('success', 'Google Analytics data refreshed.');
    }

    /**
     * Landing pages for one acquisition channel — the drill-down under the
     * Traffic by Channel chart.
     */
    public function channelPages(Request $request): JsonResponse
    {
        $channel = $request->string('channel')->limit(100, '')->toString();

        if ($channel === '') {
            return response()->json(['pages' => []], 422);
        }

        if (! $this->ga4->configured()) {
            return response()->json(['pages' => []]);
        }

        ['from' => $from, 'to' => $to] = $this->period($request);

        try {
            return response()->json(['channel' => $channel, 'pages' => $this->ga4->landingPagesForChannel($from, $to, $channel)]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => $this->failureMessage($e)], 502);
        }
    }

    /**
     * The period's numbers as a CSV file: summary, daily figures, top
     * products and revenue by channel. GA4 columns are left empty when GA4
     * isn't connected or can't be reached.
     */
    public function export(Request $request): StreamedResponse
    {
        $period = $this->period($request);
        ['from' => $from, 'to' => $to, 'priorFrom' => $priorFrom, 'priorTo' => $priorTo] = $period;
        $ecommerce = $this->ecommerce($from, $to, $priorFrom, $priorTo);

        $overview = null;
        $traffic = collect();

        if ($this->ga4->configured()) {
            try {
                $overview = $this->ga4->overview($from, $to);
                $traffic = $this->ga4->dailyTrend($from, $to)->keyBy('isoDate');
            } catch (Throwable $e) {
                report($e);
            }
        }

        $filename = 'analytics-'.$from->toDateString().'-to-'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($from, $to, $ecommerce, $overview, $traffic) {
            $out = fopen('php://output', 'w');
            $summary = $ecommerce['summary'];

            fputcsv($out, ['Period', $from->toDateString().' to '.$to->toDateString()]);
            fputcsv($out, []);
            fputcsv($out, ['Metric', 'Value']);
            foreach ([
                'Net revenue' => $summary['netRevenue'], 'Gross revenue' => $summary['grossRevenue'],
                'Refunds' => $summary['refunds'], 'Orders' => $summary['orders'],
                'Average order value' => $summary['averageOrderValue'], 'Store sessions' => $summary['sessions'],
                'Conversion rate (%)' => $summary['conversionRate'],
                'GA4 users' => $overview['totalUsers'] ?? '', 'GA4 sessions' => $overview['sessions'] ?? '',
                'GA4 page views' => $overview['screenPageViews'] ?? '', 'GA4 key events' => $overview['keyEvents'] ?? '',
            ] as $label => $value) {
                fputcsv($out, [$label, $value]);
            }

            fputcsv($out, []);
            fputcsv($out, ['Date', 'Orders', 'Revenue', 'Store sessions', 'GA4 users', 'GA4 sessions', 'GA4 page views']);
            foreach ($ecommerce['dailySales'] as $day) {
                $ga = $traffic->get($day['isoDate']);
                fputcsv($out, [$day['isoDate'], $day['orders'], $day['revenue'], $day['sessions'],
                    $ga['totalUsers'] ?? '', $ga['sessions'] ?? '', $ga['screenPageViews'] ?? '']);
            }

            fputcsv($out, []);
            fputcsv($out, ['Product', 'Views', 'Add-to-carts', 'Add-to-cart rate (%)', 'Units sold', 'Revenue']);
            foreach ($ecommerce['topProducts'] as $row) {
                fputcsv($out, [$row['title'], $row['views'], $row['addToCarts'], $row['cartRate'], $row['units'], $row['revenue']]);
            }

            fputcsv($out, []);
            fputcsv($out, ['Source / medium', 'Orders', 'Revenue', 'Share (%)']);
            foreach ($ecommerce['revenueByChannel'] as $row) {
                fputcsv($out, [$row['channel'], $row['orders'], $row['revenue'], $row['share']]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The selected period and the one it is compared with. Presets are
     * whole days, today included, in the app's time zone. A custom range
     * may span up to a year and can't end in the future; anything invalid
     * falls back to the last 30 days. "year" compares with the same dates a
     * year earlier, otherwise with the same number of days just before.
     *
     * @return array{range: string, compare: string, from: Carbon, to: Carbon, priorFrom: Carbon, priorTo: Carbon, query: array<string, string>}
     */
    private function period(Request $request): array
    {
        $range = $request->string('range')->toString();
        $compare = $request->string('compare')->toString() === 'year' ? 'year' : 'previous';
        $today = now()->endOfDay();
        $custom = null;

        if ($range === 'custom') {
            try {
                $customFrom = Carbon::createFromFormat('!Y-m-d', $request->string('from')->toString())->startOfDay();
                $customTo = Carbon::createFromFormat('!Y-m-d', $request->string('to')->toString())->endOfDay();

                if ($customFrom->lte($customTo) && $customTo->lte($today) && $customFrom->diffInDays($customTo) < 366) {
                    $custom = [$customFrom, $customTo];
                }
            } catch (Throwable) {
                $custom = null;
            }
        }

        [$range, $from, $to] = match (true) {
            $custom !== null => ['custom', ...$custom],
            $range === '7d' => ['7d', now()->subDays(6)->startOfDay(), $today],
            $range === 'quarter' => ['quarter', now()->firstOfQuarter()->startOfDay(), $today],
            default => ['30d', now()->subDays(29)->startOfDay(), $today],
        };

        if ($compare === 'year') {
            $priorFrom = $from->copy()->subYearNoOverflow()->startOfDay();
            $priorTo = $to->copy()->subYearNoOverflow()->endOfDay();
        } else {
            $days = (int) $from->diffInDays($to) + 1;
            $priorTo = $from->copy()->subDay()->endOfDay();
            $priorFrom = $priorTo->copy()->subDays($days - 1)->startOfDay();
        }

        $query = array_filter([
            'range' => $range,
            'from' => $range === 'custom' ? $from->toDateString() : null,
            'to' => $range === 'custom' ? $to->toDateString() : null,
            'compare' => $compare === 'year' ? 'year' : null,
        ]);

        return compact('range', 'compare', 'from', 'to', 'priorFrom', 'priorTo', 'query');
    }

    /**
     * Store sales, funnel and product numbers from the store's own events —
     * shown whether or not GA4 is connected.
     *
     * @return array<string, mixed>
     */
    private function ecommerce(Carbon $from, Carbon $to, Carbon $priorFrom, Carbon $priorTo): array
    {
        $summary = $this->store->summary($from, $to);
        $prior = $this->store->summary($priorFrom, $priorTo);

        return [
            'summary' => $summary,
            'delta' => [
                'netRevenue' => $this->compare($summary['netRevenue'], $prior['netRevenue'], 'money'),
                'orders' => $this->compare($summary['orders'], $prior['orders'], 'count'),
                'conversionRate' => $this->compare($summary['conversionRate'], $prior['conversionRate'], 'rate'),
                'averageOrderValue' => $this->compare($summary['averageOrderValue'], $prior['averageOrderValue'], 'money'),
            ],
            'funnel' => $this->store->funnel($from, $to),
            'dailySales' => $this->store->dailySales($from, $to),
            'topProducts' => $this->store->topProducts($from, $to),
            'revenueByChannel' => $this->store->revenueByChannel($from, $to),
        ];
    }

    /**
     * How a number moved against the prior period, as a short label.
     * Counts from a tiny base and money from a small one show the plain
     * difference (a % of almost nothing is noise); rates show percentage
     * points.
     *
     * @param  'count'|'money'|'rate'  $format
     * @return array{current: float, prior: float, change: float, direction: string, label: string, priorLabel: string}
     */
    private function compare(float $current, float $prior, string $format): array
    {
        $change = round($current - $prior, 2);
        $direction = $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat');
        $sign = $change > 0 ? '+' : '−';
        $show = fn (float $value) => match ($format) {
            'money' => '$'.number_format($value, 2),
            'rate' => number_format($value, 2).'%',
            default => number_format($value),
        };
        $smallBase = $format === 'money' ? 50 : self::SMALL_BASE;

        $label = match (true) {
            $change == 0 => 'No change vs prior period',
            $format === 'rate' => $sign.number_format(abs($change), 2).' pts vs prior period',
            $prior == 0 => 'New — none in prior period',
            $prior < $smallBase => $sign.$show(abs($change)).' vs '.$show($prior).' in prior period',
            default => $sign.$this->formatPercent(abs($change) / $prior * 100).'% vs prior period',
        };

        return [
            'current' => $current,
            'prior' => $prior,
            'change' => $change,
            'direction' => $direction,
            'label' => $label,
            'priorLabel' => 'Prior period: '.$show($prior),
        ];
    }

    private function formatPercent(float $percent): string
    {
        return $percent >= 100 ? number_format($percent) : number_format($percent, 1);
    }

    /**
     * 825.9 → "13m 46s"; 45 → "45s"; 3725 → "1h 2m".
     */
    private function formatDuration(float $seconds): string
    {
        $seconds = (int) round($seconds);

        if ($seconds < 60) {
            return "{$seconds}s";
        }

        if ($seconds < 3600) {
            return intdiv($seconds, 60).'m '.($seconds % 60).'s';
        }

        return intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m';
    }

    private function failureMessage(Throwable $e): string
    {
        return match ($this->failureKind($e)) {
            'credentials' => 'Google refused the service account. Check that its JSON key is still valid and that it has Viewer access to the GA4 property.',
            'quota' => 'The GA4 Data API quota is used up for now. Numbers will load again once Google resets it (usually within the hour).',
            'network' => 'Google Analytics did not answer in time. Try again in a minute.',
            default => 'Could not reach the GA4 Data API. Check the property ID and service account access in Gateway Settings.',
        };
    }

    private function failureKind(Throwable $e): string
    {
        $status = $e instanceof RequestException ? $e->response->status() : null;

        return match (true) {
            in_array($status, [401, 403], true) => 'credentials',
            $status === 429 => 'quota',
            $e instanceof ConnectionException => 'network',
            default => 'other',
        };
    }

    /**
     * Credential and quota problems need someone to act, so admins hear
     * about them (once every few hours at most). A one-off timeout doesn't.
     */
    private function alertFailure(Throwable $e): void
    {
        $kind = $this->failureKind($e);

        if (in_array($kind, ['credentials', 'quota'], true)) {
            $this->alerts->analyticsUnavailable($kind, $this->failureMessage($e));
        }
    }
}
