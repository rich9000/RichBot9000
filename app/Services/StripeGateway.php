<?php

namespace App\Services;

use Stripe\PaymentIntent;
use Stripe\Stripe;

class StripeGateway
{
    public function purchasesEnabled(): bool
    {
        return (bool) config('services.stripe.secret') && (bool) config('services.stripe.key');
    }

    public function publishableKey(): ?string
    {
        $key = config('services.stripe.key');

        return $key ? (string) $key : null;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function createPaymentIntent(array $params): object
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        return PaymentIntent::create($params);
    }

    public function retrievePaymentIntent(string $id): object
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        return PaymentIntent::retrieve($id);
    }
}
