<?php

namespace Tests\Support;

use App\Services\Subscription\StripeSubscriptionGateway;
use Stripe\StripeObject;

/**
 * In-memory stand-in for the Stripe account that collects platform invoices.
 */
class FakeStripeSubscriptionGateway extends StripeSubscriptionGateway
{
    /** @var array<string, array> */
    public array $checkoutSessions = [];

    public array $createdCheckoutSessions = [];

    public function createCheckoutSession(array $params): StripeObject
    {
        $this->createdCheckoutSessions[] = $params;

        return StripeObject::constructFrom(['id' => 'cs_test', 'url' => 'https://checkout.stripe.test/cs_test']);
    }

    public function retrieveCheckoutSession(string $sessionId): StripeObject
    {
        return StripeObject::constructFrom($this->checkoutSessions[$sessionId]);
    }
}
