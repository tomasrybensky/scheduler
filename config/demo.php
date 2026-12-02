<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Live demo
    |--------------------------------------------------------------------------
    |
    | Enables the demo page's live endpoints and the demo-only tasks. The demo
    | reads and writes real locks in the lock store (config/locking.php).
    |
    */

    'enabled' => (bool) env('DEMO_ENABLED', true),

    // Requests per minute per IP for the endpoints that start work.
    'rate_limit' => (int) env('DEMO_RATE_LIMIT', 20),

];
