<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsEvent;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sales, funnel and product numbers for the analytics dashboard, read from
 * the store's own first-party events (analytics_events — see
 * EventTracker), not from GA4. Ad blockers and declined cookies hide many
 * visits and purchases from GA4, but every paid order reaches this table
 * from the Stripe webhook, so this is the source of truth for revenue.
 *
 * A "session" here is the store's own attribution session id; the funnel
 * counts sessions that reached each step at least once.
 */
class StoreEcommerceReport
{
    /** @var list<array{event: string, label: string}> */
    public const FUNNEL_STEPS = [
        ['event' => 'page_view', 'label' => 'Visited the store'],
        ['event' => 'view_item', 'label' => 'Viewed a product'],
        ['event' => 'add_to_cart', 'label' => 'Added to cart'],
        ['event' => 'begin_checkout', 'label' => 'Started checkout'],
        ['event' => 'purchase', 'label' => 'Purchased'],
    ];

    /**
     * @return array{orders: int, grossRevenue: float, refunds: float, netRevenue: float, averageOrderValue: float, sessions: int, conversionRate: float}
     */
    public function summary(Carbon $from, Carbon $to): array
    {
        $orders = $this->events($from, $to, 'purchase')->count();
        $grossRevenue = (float) $this->events($from, $to, 'purchase')->sum('value');
        $refunds = (float) $this->events($from, $to, 'refund')->sum('value');
        $sessions = $this->events($from, $to, 'page_view')->distinct()->count('session_id');

        return [
            'orders' => $orders,
            'grossRevenue' => round($grossRevenue, 2),
            'refunds' => round($refunds, 2),
            'netRevenue' => round($grossRevenue - $refunds, 2),
            'averageOrderValue' => $orders > 0 ? round($grossRevenue / $orders, 2) : 0.0,
            'sessions' => $sessions,
            'conversionRate' => $sessions > 0 ? round(min($orders, $sessions) / $sessions * 100, 2) : 0.0,
        ];
    }

    /**
     * Orders, revenue and store sessions per day, days without activity
     * included as zeros — for the KPI sparklines and the CSV export.
     *
     * @return Collection<int, array{date: string, isoDate: string, orders: int, revenue: float, sessions: int}>
     */
    public function dailySales(Carbon $from, Carbon $to): Collection
    {
        $sales = $this->events($from, $to, 'purchase')
            ->selectRaw('DATE(created_at) as day, COUNT(*) as orders, SUM(value) as revenue')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $sessions = $this->events($from, $to, 'page_view')
            ->selectRaw('DATE(created_at) as day, COUNT(DISTINCT session_id) as sessions')
            ->groupBy('day')
            ->pluck('sessions', 'day');

        $days = collect();

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();

            $days->push([
                'date' => $day->format('M j'),
                'isoDate' => $key,
                'orders' => (int) ($sales[$key]->orders ?? 0),
                'revenue' => round((float) ($sales[$key]->revenue ?? 0), 2),
                'sessions' => (int) ($sessions[$key] ?? 0),
            ]);
        }

        return $days;
    }

    /**
     * Sessions reaching each step, with the share of the first step and
     * the drop-off from the step before.
     *
     * @return list<array{event: string, label: string, sessions: int, percentOfStart: float, dropOff: float|null}>
     */
    public function funnel(Carbon $from, Carbon $to): array
    {
        $counts = AnalyticsEvent::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('event_name', array_column(self::FUNNEL_STEPS, 'event'))
            ->select('event_name', DB::raw('COUNT(DISTINCT session_id) as sessions'))
            ->groupBy('event_name')
            ->pluck('sessions', 'event_name');

        $start = (int) ($counts[self::FUNNEL_STEPS[0]['event']] ?? 0);
        $previous = null;
        $steps = [];

        foreach (self::FUNNEL_STEPS as $step) {
            $sessions = (int) ($counts[$step['event']] ?? 0);

            $steps[] = [
                ...$step,
                'sessions' => $sessions,
                'percentOfStart' => $start > 0 ? round(min($sessions, $start) / $start * 100, 1) : 0.0,
                'dropOff' => $previous === null ? null : ($previous > 0 ? round(max(0, $previous - $sessions) / $previous * 100, 1) : 0.0),
            ];

            $previous = $sessions;
        }

        return $steps;
    }

    /**
     * Products by revenue, then by views: views and add-to-carts from the
     * event log, units and revenue from the items of orders paid in the
     * period.
     *
     * @return Collection<int, array{productId: int, title: string, views: int, addToCarts: int, units: int, revenue: float, cartRate: float}>
     */
    public function topProducts(Carbon $from, Carbon $to, int $limit = 10): Collection
    {
        $activity = AnalyticsEvent::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('event_name', ['view_item', 'add_to_cart'])
            ->whereNotNull('product_id')
            ->select('product_id')
            ->selectRaw("SUM(CASE WHEN event_name = 'view_item' THEN 1 ELSE 0 END) as views")
            ->selectRaw("SUM(CASE WHEN event_name = 'add_to_cart' THEN 1 ELSE 0 END) as add_to_carts")
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $sales = DB::table('order_items')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereIn('order_items.order_id', $this->events($from, $to, 'purchase')->whereNotNull('order_id')->select('order_id'))
            ->select('product_variants.product_id')
            ->selectRaw('SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->groupBy('product_variants.product_id')
            ->get()
            ->keyBy('product_id');

        $productIds = $activity->keys()->merge($sales->keys())->unique();
        $titles = Product::whereIn('id', $productIds)->pluck('title', 'id');

        return $productIds
            ->map(function ($productId) use ($activity, $sales, $titles) {
                $views = (int) ($activity[$productId]->views ?? 0);
                $addToCarts = (int) ($activity[$productId]->add_to_carts ?? 0);

                return [
                    'productId' => (int) $productId,
                    'title' => $titles[$productId] ?? "Product #{$productId}",
                    'views' => $views,
                    'addToCarts' => $addToCarts,
                    'units' => (int) ($sales[$productId]->units ?? 0),
                    'revenue' => round((float) ($sales[$productId]->revenue ?? 0), 2),
                    'cartRate' => $views > 0 ? round(min($addToCarts, $views) / $views * 100, 1) : 0.0,
                ];
            })
            ->sortBy([['revenue', 'desc'], ['views', 'desc']])
            ->take($limit)
            ->values();
    }

    /**
     * Paid orders by the last-touch source / medium saved at checkout.
     *
     * @return Collection<int, array{channel: string, orders: int, revenue: float, share: float}>
     */
    public function revenueByChannel(Carbon $from, Carbon $to): Collection
    {
        $rows = $this->events($from, $to, 'purchase')
            ->select('utm_source', 'utm_medium')
            ->selectRaw('COUNT(*) as orders, SUM(value) as revenue')
            ->groupBy('utm_source', 'utm_medium')
            ->get();

        $total = (float) $rows->sum('revenue');

        return $rows
            ->map(fn ($row) => [
                'channel' => blank($row->utm_source)
                    ? 'Direct / unknown'
                    : $row->utm_source.(filled($row->utm_medium) ? ' / '.$row->utm_medium : ''),
                'orders' => (int) $row->orders,
                'revenue' => round((float) $row->revenue, 2),
                'share' => $total > 0 ? round((float) $row->revenue / $total * 100, 1) : 0.0,
            ])
            ->sortByDesc('revenue')
            ->values();
    }

    /**
     * @return Builder<AnalyticsEvent>
     */
    private function events(Carbon $from, Carbon $to, string $eventName): Builder
    {
        return AnalyticsEvent::query()
            ->where('event_name', $eventName)
            ->whereBetween('created_at', [$from, $to]);
    }
}
