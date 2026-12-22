<x-admin-layout title="Google Analytics">
    @php
        $gaReady = $configured && ! $error;
        $rangeLabels = ['30d' => 'Last 30 Days', '7d' => 'Last 7 Days', 'quarter' => 'This Quarter', 'custom' => 'Custom range'];
        $flag = fn (string $code) => preg_match('/^[A-Z]{2}$/', $code)
            ? mb_chr(127397 + ord($code[0])).mb_chr(127397 + ord($code[1]))
            : '';
    @endphp

    @if (session('success'))
        <div class="alert alert-success small py-2" role="status">{{ session('success') }}</div>
    @endif

    {{-- Toolbar: period, comparison, refresh, export, live users --}}
    <div class="ga4-toolbar d-flex justify-content-between align-items-start mb-2 flex-wrap gap-2">
        <form method="GET" class="d-flex align-items-center gap-2 flex-wrap" data-range-form>
            <label for="ga4-range" class="visually-hidden">Date range</label>
            <select id="ga4-range" name="range" class="form-select form-select-sm" style="width:auto" data-range-select>
                @foreach ($rangeLabels as $value => $label)
                    <option value="{{ $value }}" @selected($range === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="d-flex align-items-center gap-1" data-custom-range @if ($range !== 'custom') hidden @endif>
                <label for="ga4-from" class="visually-hidden">From</label>
                <input id="ga4-from" type="date" name="from" class="form-control form-control-sm" value="{{ $from->toDateString() }}" max="{{ now()->toDateString() }}">
                <span class="small text-muted-slate">to</span>
                <label for="ga4-to" class="visually-hidden">To</label>
                <input id="ga4-to" type="date" name="to" class="form-control form-control-sm" value="{{ $to->toDateString() }}" max="{{ now()->toDateString() }}">
            </div>
            <label for="ga4-compare" class="visually-hidden">Compare with</label>
            <select id="ga4-compare" name="compare" class="form-select form-select-sm" style="width:auto">
                <option value="previous" @selected($compare === 'previous')>vs previous period</option>
                <option value="year" @selected($compare === 'year')>vs same dates last year</option>
            </select>
            <button type="submit" class="btn btn-sm btn-accent px-3">Apply</button>
        </form>

        <div class="d-flex align-items-center gap-2 flex-wrap">
            @if ($gaReady)
                <div class="small text-muted-slate d-flex align-items-center gap-2 me-1" id="ga4-live-now" title="Active users in the last 30 minutes">
                    <span class="live-dot"></span>
                    <span>Live now: <strong id="ga4-live-count">—</strong></span>
                </div>
            @endif
            @if ($configured)
                <form method="POST" action="{{ route('admin.analytics-ga4.refresh', $query) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="Ask Google for the latest numbers">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Refresh
                    </button>
                </form>
            @endif
            <a href="{{ route('admin.analytics-ga4.export', $query) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-download" aria-hidden="true"></i> Export CSV
            </a>
        </div>
    </div>

    <div class="small text-muted-slate mb-3">
        {{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}
        <span class="mx-1">&middot;</span> compared with {{ $priorFrom->format('M j, Y') }} – {{ $priorTo->format('M j, Y') }}
        @if (! empty($fetchedAt))
            <span class="mx-1">&middot;</span> <span title="{{ $fetchedAt->toDayDateTimeString() }} ({{ $timezone }})">GA4 updated {{ $fetchedAt->diffForHumans() }}</span>
        @endif
    </div>

    @if (! $configured)
        <div class="card-surface p-4 mb-3 text-center">
            <i class="bi bi-google text-accent fs-3 d-block mb-2"></i>
            <div class="fw-semibold mb-1">GA4 reporting isn't connected yet</div>
            <div class="small text-muted-slate mb-3">
                Add a GA4 Property ID and a service account JSON key in Gateway Settings — then this page will pull live traffic, device and conversion data straight from Google Analytics.
            </div>
            @role('super-admin')
                <a href="{{ route('admin.settings-gateways') }}" class="btn btn-sm btn-accent">
                    <i class="bi bi-key"></i> Set Up GA4 Reporting
                </a>
            @endrole
        </div>
    @elseif ($error)
        <div class="card-surface p-4 mb-3 text-center">
            <i class="bi bi-exclamation-triangle text-warning fs-3 d-block mb-2"></i>
            <div class="fw-semibold mb-1">Couldn't load Google Analytics</div>
            <div class="small text-muted-slate mb-3">{{ $error }}</div>
            @role('super-admin')
                <a href="{{ route('admin.settings-gateways') }}" class="btn btn-sm btn-accent">
                    <i class="bi bi-key"></i> Check Gateway Settings
                </a>
            @endrole
        </div>
    @endif

    @if ($gaReady && $stale)
        <div class="alert alert-warning small py-2 d-flex gap-2" role="status">
            <i class="bi bi-cloud-slash" aria-hidden="true"></i>
            <span>Google Analytics can't be reached right now, so some numbers below are from the last successful load ({{ $fetchedAt?->diffForHumans() }}).</span>
        </div>
    @endif

    @include('admin.analytics-ga4.partials.ecommerce')

    @php
        $sales = $ecommerce['dailySales'];
        $chartData = [
            'sparks' => [
                'netRevenue' => $sales->pluck('revenue'),
                'orders' => $sales->pluck('orders'),
                'conversionRate' => $sales->map(fn ($d) => $d['sessions'] > 0 ? round(min($d['orders'], $d['sessions']) / $d['sessions'] * 100, 2) : 0),
                'averageOrderValue' => $sales->map(fn ($d) => $d['orders'] > 0 ? round($d['revenue'] / $d['orders'], 2) : 0),
            ],
            'sparkLabels' => $sales->pluck('date'),
        ];
    @endphp

    @if ($gaReady)
        @php
            $chartData += [
                'dailyTrend' => $dailyTrend,
                'priorDailyTrend' => $priorDailyTrend,
                'trafficByChannel' => $trafficByChannel,
            ];
            foreach (['totalUsers', 'sessions', 'screenPageViews', 'keyEvents'] as $metric) {
                $chartData['sparks'][$metric] = $dailyTrend->pluck($metric);
            }
            $statCards = [
                'totalUsers' => ['label' => 'Users', 'help' => 'People who visited the store at least once in this period.'],
                'sessions' => ['label' => 'Sessions', 'help' => 'Visits. One person can have several sessions.'],
                'screenPageViews' => ['label' => 'Page Views', 'help' => 'Pages viewed, counting repeat views of the same page.'],
                'keyEvents' => ['label' => 'Key Events', 'help' => 'Actions marked as key events in GA4, such as purchases.'],
            ];
            $deviceTotal = max(1, $byDevice->sum('sessions'));
            $deviceIcons = ['Desktop' => 'bi-laptop', 'Mobile' => 'bi-phone', 'Tablet' => 'bi-tablet'];
            $channelTotal = max(1, $trafficByChannel->sum('sessions'));
        @endphp

        <section aria-labelledby="ga4-traffic-heading">
            <div class="d-flex justify-content-between align-items-baseline flex-wrap gap-2 mb-2">
                <h2 id="ga4-traffic-heading" class="h6 fw-bold mb-0">Website Traffic</h2>
                <span class="small text-muted-slate" title="GA4 runs in Consent Mode: visitors who decline cookies send only cookieless pings, and GA4 estimates (models) their visits once there is enough traffic. Ad blockers still hide some visits. Sales figures above come from the store itself and include everyone.">
                    From Google Analytics · includes modeled visits <i class="bi bi-info-circle" aria-hidden="true"></i>
                </span>
            </div>

            <div class="row g-3 mb-2">
                @foreach ($statCards as $metric => $card)
                    @php $delta = $overviewDelta[$metric]; @endphp
                    <div class="col-6 col-lg-3">
                        <div class="stat-card">
                            <div class="stat-card__label">
                                {{ $card['label'] }}
                                <i class="bi bi-info-circle ms-1" title="{{ $card['help'] }}" aria-label="{{ $card['help'] }}"></i>
                            </div>
                            <div class="stat-card__value">{{ number_format($overview[$metric]) }}</div>
                            @if ($delta)
                                <span class="stat-delta {{ $delta['direction'] }}" title="{{ $delta['priorLabel'] }}">
                                    @if ($delta['direction'] !== 'flat')
                                        <i class="bi bi-arrow-{{ $delta['direction'] }}-short" aria-hidden="true"></i>
                                    @endif
                                    {{ $delta['label'] }}
                                </span>
                            @else
                                <span class="stat-delta flat">Comparison unavailable</span>
                            @endif
                            <div class="stat-spark"><canvas data-spark="{{ $metric }}" aria-hidden="true"></canvas></div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="small text-muted-slate mb-3">
                Avg. session duration <strong>{{ $avgSessionDuration }}</strong> &middot; Bounce rate <strong>{{ $overview['bounceRate'] }}%</strong>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-lg-8">
                    <div class="chart-card h-100">
                        <div class="chart-card__title mb-1">Users &amp; Sessions Over Time</div>
                        <div class="chart-card__subtitle mb-2">Dashed line: sessions in the comparison period</div>
                        @include('admin.analytics-ga4.partials.chart-body', ['id' => 'chartTrend', 'failed' => isset($sectionErrors['trend']), 'empty' => $dailyTrend->sum('sessions') === 0 && $priorDailyTrend->sum('sessions') === 0])
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="chart-card h-100">
                        <div class="chart-card__title mb-1">Sessions by Device</div>
                        <div class="chart-card__subtitle mb-3">Selected period</div>
                        @if (isset($sectionErrors['device']))
                            <div class="text-center text-muted-slate small py-5">This section couldn't load. Try Refresh.</div>
                        @elseif ($byDevice->isEmpty())
                            <div class="text-center text-muted-slate small py-5">No data in this period yet.</div>
                        @else
                            <ul class="list-unstyled mb-0 ga4-bars">
                                @foreach ($byDevice as $row)
                                    @php $share = round($row['sessions'] / $deviceTotal * 100, 1); @endphp
                                    <li>
                                        <div class="d-flex justify-content-between small mb-1">
                                            <span class="fw-semibold"><i class="bi {{ $deviceIcons[$row['device']] ?? 'bi-display' }} me-1" aria-hidden="true"></i>{{ $row['device'] }}</span>
                                            <span><strong>{{ $share }}%</strong> <span class="text-muted-slate">· {{ number_format($row['sessions']) }}</span></span>
                                        </div>
                                        <div class="ecom-funnel__track"><div class="ecom-funnel__bar" style="width: {{ max($share, 1) }}%"></div></div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-lg-7">
                    <div class="chart-card h-100">
                        <div class="chart-card__title mb-1">Traffic by Channel</div>
                        <div class="chart-card__subtitle mb-2">Sessions and share by acquisition channel · click a bar to see its landing pages</div>
                        @include('admin.analytics-ga4.partials.chart-body', ['id' => 'chartChannel', 'failed' => isset($sectionErrors['channel']), 'empty' => $trafficByChannel->isEmpty()])

                        @if ($trafficByChannel->isNotEmpty())
                            <div class="mt-3 pt-3 border-top" data-channel-drill data-url="{{ route('admin.analytics-ga4.channel-pages', $query) }}">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <label for="ga4-channel" class="small fw-semibold mb-0">Landing pages for</label>
                                    <select id="ga4-channel" class="form-select form-select-sm" style="width:auto" data-channel-select>
                                        <option value="">Choose a channel…</option>
                                        @foreach ($trafficByChannel as $row)
                                            <option value="{{ $row['channel'] }}">{{ $row['channel'] }} ({{ round($row['sessions'] / $channelTotal * 100, 1) }}%)</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="small" data-channel-results aria-live="polite"></div>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="table-admin p-3 h-100">
                        <h6 class="mb-3">Top Countries</h6>
                        <table class="table table-admin align-middle mb-0">
                            <thead><tr><th>Country</th><th class="text-end">Users</th><th class="text-end">Sessions</th></tr></thead>
                            <tbody>
                                @forelse ($byCountry as $row)
                                    <tr>
                                        <td>
                                            <span class="me-1" aria-hidden="true">{{ $flag($row['countryCode']) }}</span>{{ $row['country'] }}
                                            <div class="ecom-share" title="{{ $row['share'] }}% of users"><span style="width: {{ $row['share'] }}%"></span></div>
                                        </td>
                                        <td class="text-end">{{ number_format($row['totalUsers']) }} <span class="small text-muted-slate d-block">{{ $row['share'] }}%</span></td>
                                        <td class="text-end">{{ number_format($row['sessions']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-center text-muted-slate py-4">{{ isset($sectionErrors['country']) ? "This section couldn't load. Try Refresh." : 'No data in this period yet.' }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="table-admin p-3">
                <h6 class="mb-3">Top Pages <span class="small text-muted-slate fw-normal">(by page views)</span></h6>
                <table class="table table-admin align-middle mb-0">
                    <thead><tr><th>Page</th><th class="text-end">Page Views</th></tr></thead>
                    <tbody>
                        @forelse ($topPages as $row)
                            <tr>
                                <td class="text-break">{{ $row['path'] }}</td>
                                <td class="text-end">{{ number_format($row['screenPageViews']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="text-center text-muted-slate py-4">{{ isset($sectionErrors['pages']) ? "This section couldn't load. Try Refresh." : 'No data in this period yet.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <script>
        window.ga4ChartData = @json($chartData);
        window.ga4RealtimeUrl = @json($gaReady ? route('admin.analytics-ga4.realtime') : null);
    </script>
    @vite(['resources/js/charts-ga4.js'])
</x-admin-layout>
