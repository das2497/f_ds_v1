{{--
    Store sales, funnel and products — from the store's own orders and
    events (StoreEcommerceReport), so it works with or without GA4.
    Needs $ecommerce; $ga4Ecommerce (GA4's own purchase totals) is optional.
--}}
@php
    $summary = $ecommerce['summary'];
    $salesCards = [
        'netRevenue' => ['label' => 'Net Revenue', 'value' => '$'.number_format($summary['netRevenue'], 2),
            'help' => 'Paid orders minus refunds issued in this period.'],
        'orders' => ['label' => 'Orders', 'value' => number_format($summary['orders']),
            'help' => 'Orders paid in this period.'],
        'conversionRate' => ['label' => 'Conversion Rate', 'value' => number_format($summary['conversionRate'], 2).'%',
            'help' => 'Paid orders divided by store sessions.'],
        'averageOrderValue' => ['label' => 'Avg. Order Value', 'value' => '$'.number_format($summary['averageOrderValue'], 2),
            'help' => 'Revenue before refunds divided by orders.'],
    ];
    $ga4Ecommerce ??= null;
@endphp

<section class="mb-4" aria-labelledby="ga4-sales-heading">
    <div class="d-flex justify-content-between align-items-baseline flex-wrap gap-2 mb-2">
        <h2 id="ga4-sales-heading" class="h6 fw-bold mb-0">Sales &amp; Conversion</h2>
        <span class="small text-muted-slate">From your store's own orders and visits</span>
    </div>

    <div class="row g-3 mb-2">
        @foreach ($salesCards as $metric => $card)
            @php $delta = $ecommerce['delta'][$metric]; @endphp
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="stat-card__label">
                        {{ $card['label'] }}
                        <i class="bi bi-info-circle ms-1" title="{{ $card['help'] }}" aria-label="{{ $card['help'] }}"></i>
                    </div>
                    <div class="stat-card__value">{{ $card['value'] }}</div>
                    <span class="stat-delta {{ $delta['direction'] }}" title="{{ $delta['priorLabel'] }}">
                        @if ($delta['direction'] !== 'flat')
                            <i class="bi bi-arrow-{{ $delta['direction'] }}-short" aria-hidden="true"></i>
                        @endif
                        {{ $delta['label'] }}
                    </span>
                    <div class="stat-spark"><canvas data-spark="{{ $metric }}" aria-hidden="true"></canvas></div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="small text-muted-slate mb-3">
        Gross <strong>${{ number_format($summary['grossRevenue'], 2) }}</strong>
        &middot; Refunds <strong>${{ number_format($summary['refunds'], 2) }}</strong>
        &middot; Store sessions <strong>{{ number_format($summary['sessions']) }}</strong>
        @if ($ga4Ecommerce !== null)
            <span class="mx-1">&middot;</span>
            <span title="Ad blockers and declined cookies hide some purchases from GA4. Your store's numbers above are the accurate ones.">
                GA4 recorded <strong>{{ number_format($ga4Ecommerce['purchases']) }}</strong> of {{ number_format($summary['orders']) }} orders
                (${{ number_format($ga4Ecommerce['revenue'], 2) }})
                <i class="bi bi-info-circle" aria-hidden="true"></i>
            </span>
        @endif
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="chart-card h-100">
                <div class="chart-card__title mb-1">Purchase Funnel</div>
                <div class="chart-card__subtitle mb-3">Sessions that reached each step</div>

                @if ($ecommerce['funnel'][0]['sessions'] === 0)
                    <div class="text-center text-muted-slate small py-5">No store visits in this period yet.</div>
                @else
                    <ol class="ecom-funnel list-unstyled mb-0">
                        @foreach ($ecommerce['funnel'] as $step)
                            <li class="ecom-funnel__step">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span class="fw-semibold">{{ $step['label'] }}</span>
                                    <span>
                                        <strong>{{ number_format($step['sessions']) }}</strong>
                                        <span class="text-muted-slate">({{ $step['percentOfStart'] }}%)</span>
                                    </span>
                                </div>
                                <div class="ecom-funnel__track" role="presentation">
                                    <div class="ecom-funnel__bar" style="width: {{ max($step['percentOfStart'], $step['sessions'] > 0 ? 1 : 0) }}%"></div>
                                </div>
                                @if ($step['dropOff'] !== null && $step['dropOff'] > 0)
                                    <div class="ecom-funnel__drop small">
                                        <i class="bi bi-arrow-down-right" aria-hidden="true"></i> {{ $step['dropOff'] }}% dropped off from the step before
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
        </div>

        <div class="col-lg-5">
            <div class="table-admin p-3 h-100">
                <h6 class="mb-3">Revenue by Channel <span class="small text-muted-slate fw-normal">(last touch)</span></h6>
                <table class="table table-admin align-middle mb-0">
                    <thead><tr><th>Source / medium</th><th class="text-end">Orders</th><th class="text-end">Revenue</th></tr></thead>
                    <tbody>
                        @forelse ($ecommerce['revenueByChannel'] as $row)
                            <tr>
                                <td>
                                    {{ $row['channel'] }}
                                    <div class="ecom-share" title="{{ $row['share'] }}% of revenue"><span style="width: {{ $row['share'] }}%"></span></div>
                                </td>
                                <td class="text-end">{{ number_format($row['orders']) }}</td>
                                <td class="text-end">${{ number_format($row['revenue'], 2) }} <span class="small text-muted-slate d-block">{{ $row['share'] }}%</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted-slate py-4">No orders in this period yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="table-admin p-3 mt-3">
        <h6 class="mb-3">Top Products <span class="small text-muted-slate fw-normal">(by revenue, then views)</span></h6>
        <div class="table-responsive">
            <table class="table table-admin align-middle mb-0">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th class="text-end">Views</th>
                        <th class="text-end" title="Add-to-carts divided by views">Add-to-cart rate</th>
                        <th class="text-end">Units sold</th>
                        <th class="text-end">Revenue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($ecommerce['topProducts'] as $row)
                        <tr>
                            <td><a href="{{ route('admin.products.edit', $row['productId']) }}" class="text-decoration-none">{{ $row['title'] }}</a></td>
                            <td class="text-end">{{ number_format($row['views']) }}</td>
                            <td class="text-end">{{ $row['cartRate'] }}%</td>
                            <td class="text-end">{{ number_format($row['units']) }}</td>
                            <td class="text-end">${{ number_format($row['revenue'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted-slate py-4">No product activity in this period yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
