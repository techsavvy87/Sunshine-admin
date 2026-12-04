<?php

return [

    /*
    |--------------------------------------------------------------------------
    | PawPrint (WordPress) platform invoicing
    |--------------------------------------------------------------------------
    |
    | The PawPrint WordPress site sends this facility its monthly platform
    | subscription invoices. Both values are THE SAME for every facility
    | platform — copy them once from WordPress Admin → Facility Owners →
    | Platform Connection (or put them in your standard deployment config).
    |
    | These invoices are unrelated to the customer (pet owner) appointment
    | invoices stored in the `invoices` table.
    |
    */

    // WordPress public signing key (one base64 line). Verifies that invoices
    // really come from PawPrint; it cannot be used to create them.
    'public_key' => env('PAWPRINT_PUBLIC_KEY'),

    // Maximum age (seconds) of a signed request before it is rejected.
    'signature_tolerance' => (int) env('PAWPRINT_SIGNATURE_TOLERANCE', 300),

    /*
    | Online payment (Stripe "Pay Now") with STRIPE_SUBSCRIPTION_SECRET_KEY.
    | The paid status returns to WordPress using the callback address and
    | per-invoice secret WordPress includes in each signed invoice.
    */
    'payments_enabled' => (bool) env('PAWPRINT_PAYMENTS_ENABLED', true),

    // Only for local development: allow a non-HTTPS WordPress URL.
    'allow_insecure_wordpress_url' => (bool) env('PAWPRINT_ALLOW_INSECURE_WP_URL', false),

];
