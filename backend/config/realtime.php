<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Realtime config fan-out
    |--------------------------------------------------------------------------
    |
    | The Universal POS pushes business-config changes to a lightweight
    | WebSocket fan-out server so every signed-in user's UI updates instantly
    | (no browser refresh, no polling). The backend POSTs the config snapshot
    | to the server over HTTP; the server broadcasts it to the private channel.
    |
    | In production this transport can be swapped for Laravel Reverb/Pusher —
    | the BusinessConfigChanged event + frontend subscription are transport
    | agnostic. This config is disabled under phpunit (.env.testing) so tests
    | never open a socket.
    |
    */

    'enabled' => (bool) env('REALTIME_ENABLED', true),

    // When true, realtime publishing is permitted even while running the test
    // suite. RealtimeConfigTest sets this in setUp so it can exercise the real
    // publish/authorize path; every other test runs with it false, so the
    // fan-out HTTP call never fires under phpunit and never pollutes
    // Http::fake() assertions (e.g. CurrencyTest's assertNothingSent).
    'allow_in_tests' => (bool) env('REALTIME_ALLOW_IN_TESTS', false),

    // HTTP endpoint of the WebSocket fan-out server (publish + authorize).
    'ws_http_url' => env('REALTIME_WS_HTTP_URL', 'http://127.0.0.1:6001'),

    // Shared secret: the fan-out server only forwards publishes signed with it.
    'ws_secret' => env('REALTIME_WS_SECRET', 'change-me-in-prod'),

    // Base URL of this API (the fan-out server calls it to verify a token).
    'api_base_url' => env('APP_URL', 'http://127.0.0.1:8000'),

];
