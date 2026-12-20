<?php

namespace App\Console\Commands;

use App\Services\Vendor\AliExpressService;
use App\Services\Vendor\ProductStockMonitor;
use App\Services\Vendor\StockWebhooks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Run once by hand on the live site, here or on the Gateway Settings page; the schedule then repeats it daily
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

        if (! StockWebhooks::reachable()) {
            $this->error('Vendors can only reach a public HTTPS address. Run this on the live site, with that address saved on the Gateway Settings page.');

            return self::FAILURE;
        }

        $results = $webhooks->registerAll((bool) $this->option('replace'));

        foreach ($results as $vendor => $result) {
            $line = ProductStockMonitor::VENDORS[$vendor].": {$result['message']}";
            $result['ok'] ? $this->info($line) : $this->error($line);
        }

        if (! $this->option('renew') && $aliExpress->configured()) {
            $this->info('AliExpress: enter this address under App Console > Webhooks, with message types 51, 53 and 61. Keep it private.');
            $this->line(StockWebhooks::callbackUrl('aliexpress'));
        }

        return collect($results)->every('ok') ? self::SUCCESS : self::FAILURE;
    }
}
