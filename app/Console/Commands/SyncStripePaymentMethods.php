<?php

namespace App\Console\Commands;

use App\Services\Payment\StripePaymentMethodsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Stripe\Exception\ApiErrorException;

#[Signature('app:sync-stripe-payment-methods')]
#[Description('Save which payment methods are switched on in Stripe, for the storefront payment icons.')]
class SyncStripePaymentMethods extends Command
{
    public function handle(StripePaymentMethodsService $paymentMethods): int
    {
        try {
            $active = $paymentMethods->refresh();
        } catch (ApiErrorException $e) {
            report($e);
            $this->error('Stripe could not be read, so the last known list was kept: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Active payment methods: '.(implode(', ', $active) ?: 'none'));

        return self::SUCCESS;
    }
}
