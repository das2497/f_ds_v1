<?php

namespace App\Services\Alerts;

use App\Jobs\SendTelegramAlert;
use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Review;
use App\Models\VendorOrder;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Telegram alerts for the store's admins. An alert must never get in the
 * way of the order, payment or refund it reports on, so nothing here
 * throws. Customer details stay out of the messages: they carry the order
 * number and a link to the admin page instead.
 */
class AdminAlerts
{
    private const VENDORS = ['printful' => 'Printful', 'cj' => 'CJDropshipping', 'aliexpress' => 'AliExpress'];

    private const REPEAT_OUTAGE_AFTER_HOURS = 6;

    private const MAX_LINES_PER_SECTION = 30;

    /** Telegram's own limit is 4096 characters. */
    private const MAX_MESSAGE_LENGTH = 3500;

    public function __construct(private readonly TelegramClient $telegram) {}

    public function enabled(): bool
    {
        return $this->telegram->configured();
    }

    public function orderPaid(Order $order): void
    {
        $this->send(fn () => [
            '💰 <b>New paid order</b>',
            $this->orderLine($order),
            ...$this->itemLines($order->items),
        ], $order, silent: true);
    }

    public function contactMessageReceived(ContactMessage $message): void
    {
        $this->send(fn () => [
            '✉️ <b>New contact message</b>',
            'About: '.e($message->topicLabel()),
            '<a href="'.e(route('admin.messages.show', $message)).'">Open message</a>',
        ]);
    }

    public function paymentForCancelledOrder(Order $order): void
    {
        $this->send(fn () => [
            '🔴 <b>Payment received for a cancelled order</b>',
            $this->orderLine($order),
            'It will not be sent to a vendor. Refund the customer, or fulfil it by hand.',
        ], $order);
    }

    public function vendorPaymentDue(VendorOrder $vendorOrder): void
    {
        if (! in_array($vendorOrder->vendor, VendorOrder::PAID_BY_HAND, true)) {
            return;
        }

        $this->send(function () use ($vendorOrder) {
            $items = $vendorOrder->items()->with('orderItem')->get()->pluck('orderItem')->filter();
            $cost = $items->sum(fn (OrderItem $item) => $item->unit_cost * $item->quantity);

            return [
                '💳 <b>Pay '.$this->vendor($vendorOrder->vendor).'</b>',
                $this->orderLine($vendorOrder->order),
                filled($vendorOrder->vendor_external_order_id) ? 'Vendor order: <code>'.e($vendorOrder->vendor_external_order_id).'</code>' : null,
                'Items cost about $'.number_format($cost, 2).', before shipping',
                ...$this->itemLines($items),
            ];
        }, $vendorOrder->order);
    }

    public function vendorOrderFailed(VendorOrder $vendorOrder, ?string $error): void
    {
        $this->send(fn () => [
            '🔴 <b>Order not sent to '.$this->vendor($vendorOrder->vendor).'</b>',
            $this->orderLine($vendorOrder->order),
            $this->reason($error, $vendorOrder->order),
            'Fix the problem, then use Force Retry.',
        ], $vendorOrder->order);
    }

    /**
     * The scheduler tries such an order again every five minutes, so this
     * is sent once a day for as long as it stays stuck.
     */
    public function orderRoutingFailed(Order $order, string $error): void
    {
        $this->send(fn () => [
            '🔴 <b>Order could not be processed</b>',
            $this->orderLine($order),
            $this->reason($error, $order),
        ], $order, onceKey: "order-routing:{$order->id}", onceHours: 24);
    }

    /**
     * Items with no vendor integration. Sent once per order, however often
     * the scheduler comes back to it.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    public function manualFulfillmentNeeded(Order $order, Collection $items): void
    {
        $this->send(function () use ($order, $items) {
            $isFirst = Order::whereKey($order->id)
                ->whereNull('manual_fulfillment_alerted_at')
                ->update(['manual_fulfillment_alerted_at' => now()]);

            return $isFirst ? [
                '🔴 <b>Order these items by hand</b>',
                $this->orderLine($order),
                ...$this->itemLines($items),
                'They have no automated vendor.',
            ] : [];
        }, $order);
    }

    public function refundFailed(Refund $refund, string $error): void
    {
        $this->send(fn () => [
            '🔴 <b>Refund failed: $'.number_format((float) $refund->amount, 2).'</b>',
            $this->orderLine($refund->order),
            $this->reason($error, $refund->order),
            'Check the payment in Stripe before refunding it there.',
        ], $refund->order);
    }

    public function vendorUnreachable(string $vendor, string $error): void
    {
        $this->send(fn () => [
            '🔴 <b>'.$this->vendor($vendor).' is not reachable</b>',
            $this->reason($error),
            'Orders and stock checks for its products may fail. Check its API key or connection.',
        ], onceKey: "vendor-unreachable:{$vendor}", onceHours: self::REPEAT_OUTAGE_AFTER_HOURS);
    }

    /**
     * The GA4 dashboard can't read Google Analytics because the service
     * account was refused or the API quota ran out.
     */
    public function analyticsUnavailable(string $kind, string $message): void
    {
        $this->send(fn () => [
            '🟠 <b>Google Analytics reports are not loading</b>',
            e($message),
            '<a href="'.e(route('admin.analytics-ga4')).'">Open the dashboard</a>',
        ], onceKey: "analytics-unavailable:{$kind}", onceHours: self::REPEAT_OUTAGE_AFTER_HOURS);
    }

    public function stockChecksBroken(string $error): void
    {
        $this->send(fn () => [
            '🔴 <b>Stock checks are failing on this site</b>',
            $this->reason($error),
            'No product was taken off sale for this. If the site was just updated, run: php artisan migrate',
        ], onceKey: 'stock-checks-broken', onceHours: self::REPEAT_OUTAGE_AFTER_HOURS);
    }

    public function orderCancelledByCustomer(Order $order): void
    {
        $this->send(fn () => [
            '🚫 <b>Order cancelled by the customer</b>',
            $this->orderLine($order),
        ], $order, silent: true);
    }

    public function vendorOrderCancelled(VendorOrder $vendorOrder): void
    {
        $this->send(fn () => [
            '🚫 <b>Cancelled or closed at '.$this->vendor($vendorOrder->vendor).'</b>',
            $this->orderLine($vendorOrder->order),
            'Order it again, or refund the customer.',
        ], $vendorOrder->order, silent: true);
    }

    public function disputeOpened(?Order $order, float $amount, string $currency, string $reason, ?CarbonInterface $respondBy): void
    {
        $this->send(fn () => [
            '🔴 <b>Payment dispute: '.number_format($amount, 2).' '.e(strtoupper($currency)).'</b>',
            $order ? $this->orderLine($order) : 'No matching order found.',
            'Reason: '.e(str_replace('_', ' ', $reason)),
            $respondBy ? 'Respond in Stripe by '.$respondBy->format('M j, Y g:i A').'.' : 'Respond in Stripe.',
        ], $order);
    }

    public function poorReview(Review $review): void
    {
        $this->send(fn () => [
            '⭐ <b>'.$review->rating.'-star review</b>',
            self::productLabel($review->product),
            '<a href="'.e(route('admin.reviews')).'">Open reviews</a>',
        ], silent: true);
    }

    /**
     * @param  Collection<int, VendorOrder>  $vendorOrders
     */
    public function vendorPaymentsOverdue(Collection $vendorOrders): void
    {
        $this->sendSections(['⏰ <b>Still to be paid at the vendor</b>' => $this->vendorOrderLines($vendorOrders)], silent: false);
    }

    /**
     * @param  Collection<int, VendorOrder>  $vendorOrders
     */
    public function trackingOverdue(Collection $vendorOrders, int $days): void
    {
        $this->sendSections(["🚚 <b>No tracking number after {$days} days</b>" => $this->vendorOrderLines($vendorOrders)], silent: true);
    }

    /**
     * @param  Collection<int, VendorOrder>  $unpaid
     */
    public function dailySummary(CarbonInterface $day, int $orders, float $revenue, int $refunds, float $refunded, int $sheetErrors, Collection $unpaid): void
    {
        $this->send(fn () => [
            '📊 <b>Summary for '.$day->format('D, M j').'</b>',
            "Paid orders: {$orders} · $".number_format($revenue, 2),
            "Refunds: {$refunds} · $".number_format($refunded, 2),
            $sheetErrors > 0 ? "Google Sheets sync errors: {$sheetErrors}" : null,
            $unpaid->isEmpty() ? 'No vendor orders waiting for payment.' : null,
        ], silent: true);

        $this->sendSections(['💳 <b>Still to be paid at the vendor</b>' => $this->vendorOrderLines($unpaid)], silent: true);
    }

    /**
     * @param  Collection<int, VendorOrder>  $vendorOrders
     * @return list<string>
     */
    private function vendorOrderLines(Collection $vendorOrders): array
    {
        return $vendorOrders->map(fn (VendorOrder $vendorOrder) => '<a href="'.e(route('admin.orders.show', $vendorOrder->order)).'">#'
            .e($vendorOrder->order->order_number).'</a> · '.$this->vendor($vendorOrder->vendor)
            .' · sent '.$vendorOrder->submitted_at->format('M j')
            .(blank($vendorOrder->vendor_status) ? ' · status unknown' : ''))->values()->all();
    }

    /**
     * A product put on or taken off sale by a person, in the admin or
     * through the Google Sheet.
     *
     * @param  iterable<Product>  $products
     */
    public function productStatusChanged(iterable $products, bool $isActive, string $by, ?string $reason = null): void
    {
        $labels = collect($products)->map(fn (Product $product) => self::productLabel($product))->values()->all();

        $this->sendSections([
            ($isActive ? '🟢 <b>Activated</b>' : '⚪ <b>Deactivated</b>').' by '.e($by) => $labels,
        ], silent: true, footer: $reason === null ? null : $this->reason($reason));
    }

    /**
     * @param  array<string, list<string>>  $sections  heading => lines, both HTML
     */
    public function stockChanged(array $sections, bool $silent): void
    {
        $this->sendSections($sections, $silent);
    }

    public static function productLabel(Product $product, ?string $variantName = null): string
    {
        return e(Str::limit($product->title, 60).(filled($variantName) ? ' – '.Str::limit($variantName, 50) : ''));
    }

    /**
     * Splits between lines where it is too long for one message.
     *
     * @param  array<string, list<string>>  $sections
     */
    private function sendSections(array $sections, bool $silent, ?string $footer = null): void
    {
        $lines = [];

        foreach (array_filter($sections) as $heading => $items) {
            $hidden = count($items) - self::MAX_LINES_PER_SECTION;
            $lines = [
                ...$lines,
                $heading.' ('.count($items).')',
                ...array_map(fn (string $item) => "• {$item}", array_slice($items, 0, self::MAX_LINES_PER_SECTION)),
                ...($hidden > 0 ? ["… and {$hidden} more"] : []),
            ];
        }

        if ($lines !== [] && $footer !== null) {
            $lines[] = $footer;
        }

        $message = [];
        $length = 0;

        foreach ($lines as $line) {
            if ($message !== [] && $length + mb_strlen($line) > self::MAX_MESSAGE_LENGTH) {
                $this->send(fn () => $message, silent: $silent);
                $message = [];
                $length = 0;
            }

            $message[] = $line;
            $length += mb_strlen($line) + 1;
        }

        if ($message !== []) {
            $this->send(fn () => $message, silent: $silent);
        }
    }

    /**
     * @param  Closure(): list<?string>  $lines  HTML lines; none means nothing is sent
     */
    private function send(Closure $lines, ?Order $order = null, bool $silent = false, ?string $onceKey = null, int $onceHours = 0): void
    {
        try {
            if (! $this->telegram->configured()) {
                return;
            }

            if ($onceKey !== null && ! Cache::add("admin-alert:{$onceKey}", true, now()->addHours($onceHours))) {
                return;
            }

            $text = array_filter($lines());

            if ($text === []) {
                return;
            }

            if ($order !== null) {
                $text[] = '<a href="'.e(route('admin.orders.show', $order)).'">Open order</a>';
            }

            SendTelegramAlert::dispatch(implode("\n", $text), $silent);
        } catch (\Throwable $e) {
            Log::warning('Admin alert could not be queued', ['message' => $e->getMessage()]);
        }
    }

    private function orderLine(Order $order): string
    {
        return '#'.e($order->order_number).' · $'.number_format((float) $order->total, 2);
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return list<string>
     */
    private function itemLines(Collection $items): array
    {
        $lines = $items->take(10)->map(fn (OrderItem $item) => '• '.$item->quantity.' × '
            .e(Str::limit(trim("{$item->product_title} / {$item->variant_option_label}", ' /'), 120)));

        return [...$lines->values(), ...($items->count() > 10 ? ['… and '.($items->count() - 10).' more'] : [])];
    }

    /**
     * Vendors quote the address back in some errors, so anything of the
     * customer's is blanked out.
     */
    private function reason(?string $error, ?Order $order = null): string
    {
        $personal = $order === null ? [] : array_filter([
            $order->email, $order->phone, $order->shipping_name,
            $order->shipping_address_line1, $order->shipping_address_line2, $order->shipping_zip,
        ], fn (?string $value) => mb_strlen(trim((string) $value)) > 2);

        return 'Reason: '.e(Str::limit(str_ireplace($personal, '[hidden]', $error ?: 'unknown'), 300));
    }

    private function vendor(string $vendor): string
    {
        return self::VENDORS[$vendor] ?? e(ucfirst($vendor));
    }
}
