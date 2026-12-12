<?php

return [
    'enforce_https' => (bool) env('SECURITY_ENFORCE_HTTPS', false),
    'enforce_canonical_host' => (bool) env('SECURITY_ENFORCE_CANONICAL_HOST', false),
    'csp_enabled' => (bool) env('SECURITY_CSP_ENABLED', env('APP_ENV') === 'production'),
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    'content_security_policy' => env(
        'SECURITY_CONTENT_SECURITY_POLICY',
        "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self' 'unsafe-inline' https://checkout.razorpay.com; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; font-src 'self' https://fonts.bunny.net data:; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self' https://api.razorpay.com; frame-src https://api.razorpay.com https://checkout.razorpay.com; upgrade-insecure-requests",
    ),
];
