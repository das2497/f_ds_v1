<?php

namespace App\Console\Commands;

use App\Models\VendorOrder;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reminds admins once about each vendor order that is stuck: not paid some
 * hours after it was placed, or without a tracking number after some days.
 * Unpaid ones stay in the daily summary after that.
 */
#[Signature('app:send-order-reminders')]
#[Description('Alert admins about vendor orders that are still unpaid or have no tracking number.')]
class SendOrderReminders extends Command
{
    private const UNPAID_AFTER_HOURS = 6;

    private const NO_TRACKING_AFTER_DAYS = 5;

    public function handle(AdminAlerts $alerts): int
    {
        // Not marked as reminded while there is nowhere to send it.
        if (! $alerts->enabled()) {
            return self::SUCCESS;
        }

        $unpaid = VendorOrder::with('order')
            ->awaitingPayment()
            ->whereNull('payment_reminded_at')
            ->where('submitted_at', '<=', now()->subHours(self::UNPAID_AFTER_HOURS))
            ->oldest('submitted_at')
            ->get();

        $untracked = VendorOrder::with('order')
            ->awaitingTracking()
            ->whereNull('tracking_reminded_at')
            ->where('submitted_at', '<=', now()->subDays(self::NO_TRACKING_AFTER_DAYS))
            ->oldest('submitted_at')
            ->get();

        $alerts->vendorPaymentsOverdue($unpaid);
        $alerts->trackingOverdue($untracked, self::NO_TRACKING_AFTER_DAYS);

        VendorOrder::whereKey($unpaid->modelKeys())->update(['payment_reminded_at' => now()]);
        VendorOrder::whereKey($untracked->modelKeys())->update(['tracking_reminded_at' => now()]);

        $this->info("Reminded about {$unpaid->count()} unpaid and {$untracked->count()} untracked vendor order(s).");

        return self::SUCCESS;
    }
}
