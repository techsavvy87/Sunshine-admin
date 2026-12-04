<?php

namespace App\Services\Subscription;

use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Thin wrapper around the Stripe account that collects platform invoice
 * payments. Kept separate from services.stripe, which handles pet owner ->
 * facility payments.
 */
class StripeSubscriptionGateway
{
    private ?StripeClient $client = null;

    public function createCheckoutSession(array $params): StripeObject
    {
        return $this->client()->checkout->sessions->create($params);
    }

    public function retrieveCheckoutSession(string $sessionId): StripeObject
    {
        return $this->client()->checkout->sessions->retrieve($sessionId);
    }

    private function client(): StripeClient
    {
        return $this->client ??= new StripeClient(config('subscription.secret_key'));
    }
}
