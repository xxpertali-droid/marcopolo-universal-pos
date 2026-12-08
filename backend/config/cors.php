<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing.
    | The React frontend runs on http://localhost:5173 (Vite dev server) and
    | calls the API on http://localhost:8000, so those origins are allowed.
    | Authentication uses Sanctum bearer tokens, so credentials are not needed.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => [
        env('FRONTEND_URL', 'http://localhost:5173'),
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ],

    'allowed_origins_patterns' => [
        // Any localhost/127.0.0.1/[::1] port — the Vite dev server's port and
        // loopback family (IPv4/IPv6) can shift, and the dashboard/settings break
        // with "Failed to load …" (CORS) otherwise. Auth is bearer-token based
        // (supports_credentials is false), so allowing any loopback origin is safe.
        '~^https?://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$~',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
