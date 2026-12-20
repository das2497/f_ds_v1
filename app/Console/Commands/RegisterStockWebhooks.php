<?php

namespace App\Console\Commands;

use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\ProductStockMonitor;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Run once by hand on the live site; the schedule then repeats it daily
 * with --renew, which also adds new products.
 */
#[Signature('app:register-stock-webhooks
    {--renew : Do nothing unless the webhooks were registered before}
    {--replace : Take over a Printful webhook that points to another site}')]
#[Description('Ask CJ and Printful to report stock changes to this site as they happen.')]
class RegisterStockWebhooks extends Command
{
    public function handle(StockWebhooks $webhooks, AliExpressService $aliExpress): int
    {
        if ($this->option('renew') && StockWebhooks::token() === null) {
            return self::SUCCESS;
        }

        if (! Str::startsWith(route('home'), 'https://')) {
            $this->error('Vendors can only reach a public HTTPS address. Run this on the live site, with that address saved on the Gateway Settings page.');

            return self::FAILURE;
        }

        $failed = false;

        foreach (StockWebhooks::VENDORS as $vendor) {
            $label = ProductStockMonitor::VENDORS[$vendor];

            try {
                $count = $webhooks->register($vendor, (bool) $this->option('replace'));
                $this->info("{$label}: ".match ($count) {
                    null => 'not connected, skipped.',
                    0 => 'no products to watch.',
                    default => "watching {$count} product(s).",
                });
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("{$label}: {$e->getMessage()}");
                Log::warning('Stock webhook registration failed', ['vendor' => $vendor, 'message' => Str::limit($e->getMessage(), 500)]);
            }
        }

        if (! $this->option('renew') && $aliExpress->configured()) {
            $this->info('AliExpress: enter this address under App Console > Webhooks, with message types 51, 53 and 61. Keep it private.');
            $this->line(StockWebhooks::callbackUrl('aliexpress'));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
