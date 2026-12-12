<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Payment Processing
    |--------------------------------------------------------------------------
    |
    | Payments are intentionally disabled for the current registration flow.
    | The existing gateway implementation remains dormant so it can be
    | re-enabled later without rebuilding it.
    |
    */
    'enabled' => (bool) env('PAYMENTS_ENABLED', false),
];
