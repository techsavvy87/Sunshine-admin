<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Invoice Payments
    |--------------------------------------------------------------------------
    |
    | Stripe account that collects the facility's platform invoices, and the
    | switch for restricting access when an invoice is past its grace period.
    | This is independent from the pet owner -> facility payments, which use
    | the keys under services.stripe.
    |
    */

    'enabled' => (bool) env('SUBSCRIPTION_ENABLED', true),

    'secret_key' => env('STRIPE_SUBSCRIPTION_SECRET_KEY'),
    'public_key' => env('STRIPE_SUBSCRIPTION_PUBLIC_KEY'),
    'webhook_secret' => env('STRIPE_SUBSCRIPTION_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),

    // Identifies this facility in Stripe metadata so a shared Stripe account
    // never applies another facility's payment events to this install.
    'facility_key' => env('SUBSCRIPTION_FACILITY_KEY', Str::slug(env('APP_NAME', 'facility'))),

];
