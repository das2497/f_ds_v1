<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\VendorOrder;
use App\Services\Alerts\AdminAlerts;
use App\Services\Alerts\SheetSyncErrors;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:send-daily-summary')]
#[Description('Send admins yesterday\'s sales, refunds and sheet errors, plus vendor orders still to be paid.')]
class SendDailySummary extends Command
{
    public function handle(AdminAlerts $alerts): int
    {
        $day = now()->subDay();
        $range = [$day->copy()->startOfDay(), $day->copy()->endOfDay()];

        // A payment row is last touched when Stripe confirms it.
        $payments = Payment::where('status', 'succeeded')->whereBetween('updated_at', $range);
        $refunds = Refund::where('status', 'succeeded')->whereBetween('created_at', $range);

        $alerts->dailySummary(
            day: $day,
            orders: $payments->count(),
            revenue: (float) $payments->sum('amount'),
            refunds: $refunds->count(),
            refunded: (float) $refunds->sum('amount'),
            sheetErrors: SheetSyncErrors::countOn($day),
            unpaid: VendorOrder::with('order')->awaitingPayment()->oldest('submitted_at')->get(),
        );

        return self::SUCCESS;
    }
}
