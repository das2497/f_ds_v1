<?php

namespace App\Services\Payment;

use App\Models\AppSetting;
use App\Services\SiteAddress;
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

    private const NEEDS_DOMAIN_SETTING_KEY = 'stripe.payment_methods_needing_domain';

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
     * @return list<string> switched on in Stripe, but hidden there until this shop's domain is registered
     */
    public function needingDomain(): array
    {
        return json_decode((string) AppSetting::get(self::NEEDS_DOMAIN_SETTING_KEY), true) ?: [];
    }

    /** The domain to register in Stripe. */
    public function domain(): string
    {
        return (string) parse_url(SiteAddress::url(), PHP_URL_HOST);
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
        [$active, $needingDomain] = $this->stripe->configured() ? $this->fetch() : [[], []];

        $this->save($active, $needingDomain);

        return $active;
    }

    /** For when the Stripe account changes: the saved list is another account's. */
    public function forget(): void
    {
        $this->save([], []);
    }

    /**
     * @return array{0: list<string>, 1: list<string>} active methods, then ones waiting for the domain
     */
    private function fetch(): array
    {
        $client = new StripeClient($this->stripe->secretKey());

        $configuration = $this->defaultConfiguration($client);

        if ($configuration === null) {
            return [[], []];
        }

        $domain = $client->paymentMethodDomains->all([
            'domain_name' => $this->domain(),
            'enabled' => true,
        ])->data[0] ?? null;

        // "available" is Stripe's own verdict: switched on and allowed for this account.
        $available = array_filter(self::DISPLAYABLE, fn (string $method) => $configuration[$method]['available'] ?? false);
        $needingDomain = array_filter(
            $available,
            fn (string $method) => in_array($method, self::NEEDS_REGISTERED_DOMAIN, true) && ($domain[$method]['status'] ?? null) !== 'active',
        );

        return [array_values(array_diff($available, $needingDomain)), array_values($needingDomain)];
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
     * @param  list<string>  $active
     * @param  list<string>  $needingDomain
     */
    private function save(array $active, array $needingDomain): void
    {
        AppSetting::set(self::SETTING_KEY, json_encode($active));
        AppSetting::set(self::NEEDS_DOMAIN_SETTING_KEY, json_encode($needingDomain));
    }
}
