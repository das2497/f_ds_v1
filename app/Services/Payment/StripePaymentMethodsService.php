<?php

namespace App\Services\Payment;

use App\Models\AppSetting;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentMethodConfiguration;
use Stripe\StripeClient;

/**
 * Which payment methods are switched on in Stripe, so the storefront only
 * shows icons for ones a shopper will really be offered. Pages read a saved
 * copy; Stripe itself is only asked by refresh().
 */
class StripePaymentMethodsService
{
    private const SETTING_KEY = 'stripe.active_payment_methods';

    /** Methods the storefront has an icon for, in display order. */
    private const DISPLAYABLE = [
        'card', 'apple_pay', 'google_pay', 'link', 'paypal', 'amazon_pay', 'klarna', 'affirm', 'afterpay_clearpay', 'cashapp',
    ];

    /** Stripe hides these at checkout until the shop's domain is registered. */
    private const NEEDS_REGISTERED_DOMAIN = ['apple_pay', 'google_pay', 'link', 'paypal', 'amazon_pay'];

    public function __construct(private readonly StripePaymentService $stripe) {}

    /**
     * @return list<string> Stripe's names, e.g. "card", "apple_pay"; empty until the first refresh
     */
    public function active(): array
    {
        return json_decode((string) AppSetting::get(self::SETTING_KEY), true) ?: [];
    }

    /**
     * Asks Stripe and saves the answer. When Stripe can't be reached the last
     * known list is kept.
     *
     * @return list<string>
     *
     * @throws ApiErrorException
     */
    public function refresh(): array
    {
        $active = $this->stripe->configured() ? $this->fetch() : [];

        $this->save($active);

        return $active;
    }

    /** For when the Stripe account changes: the saved list is another account's. */
    public function forget(): void
    {
        $this->save([]);
    }

    /**
     * @return list<string>
     */
    private function fetch(): array
    {
        $client = new StripeClient($this->stripe->secretKey());

        $configuration = $this->defaultConfiguration($client);

        if ($configuration === null) {
            return [];
        }

        $domain = $client->paymentMethodDomains->all([
            'domain_name' => parse_url((string) config('app.url'), PHP_URL_HOST),
            'enabled' => true,
        ])->data[0] ?? null;

        return array_values(array_filter(self::DISPLAYABLE, function (string $method) use ($configuration, $domain): bool {
            // "available" is Stripe's own verdict: switched on and allowed for this account.
            if (! ($configuration[$method]['available'] ?? false)) {
                return false;
            }

            return ! in_array($method, self::NEEDS_REGISTERED_DOMAIN, true)
                || ($domain[$method]['status'] ?? null) === 'active';
        }));
    }

    /** The one checkout uses, since its payments don't name another. */
    private function defaultConfiguration(StripeClient $client): ?PaymentMethodConfiguration
    {
        foreach ($client->paymentMethodConfigurations->all(['limit' => 100])->autoPagingIterator() as $configuration) {
            if ($configuration->is_default && $configuration->active && $configuration->application === null) {
                return $configuration;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $methods
     */
    private function save(array $methods): void
    {
        AppSetting::set(self::SETTING_KEY, json_encode($methods));
    }
}
