<?php

// Config files are loaded before the container's `env` binding exists, so
// read APP_ENV directly (app()->environment() would fail here).
$isProduction = env('APP_ENV', 'production') === 'production';

$frontendUrl = env('FRONTEND_URL');
$frontendUrl = is_string($frontendUrl) && $frontendUrl !== '' ? rtrim($frontendUrl, '/') : null;

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | In production only the deployed SPA origin (FRONTEND_URL, e.g.
    | https://example.com) is allowed. The Vite dev server and any
    | localhost/127.0.0.1/[::1] port are allowed OUTSIDE production only — they
    | must never be reachable from a production API. Authentication uses
    | Sanctum bearer tokens, so credentials are not needed.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_unique(array_merge(
        [$frontendUrl],
        $isProduction ? [] : ['http://localhost:5173', 'http://127.0.0.1:5173'],
    )))),

    'allowed_origins_patterns' => $isProduction ? [] : [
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
