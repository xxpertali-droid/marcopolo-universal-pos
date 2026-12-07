<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Exchange rate provider
    |--------------------------------------------------------------------------
    |
    | URL of an external exchange-rate API that returns `rates` as "units of
    | target currency per 1 unit of base currency" (e.g. open.er-api.com or
    | frankfurter.app). Set EXCHANGE_RATES_URL in .env to enable live refresh.
    | The {base} placeholder is replaced with the current base currency (use it
    | for path-based providers such as https://open.er-api.com/v6/latest/{base});
    | a URL without the placeholder receives ?base=<code> instead. When unset,
    | manual rates are used and the "Refresh" action reports that no provider is
    | configured (the last saved rate is always preserved).
    |
    */
    'rates_provider_url' => env('EXCHANGE_RATES_URL'),

    /*
    |--------------------------------------------------------------------------
    | Exchange rate provider TLS verification
    |--------------------------------------------------------------------------
    |
    | Whether cURL verifies the provider's TLS certificate. A self-hosted POS on
    | Windows/PHP often ships without a CA bundle, which makes the HTTPS call
    | fail with "cURL error 60" (unable to get local issuer certificate). Set
    | EXCHANGE_RATES_VERIFY_SSL=false to allow the live refresh in that case.
    | In production behind a proper CA bundle leave this at true. Note that
    | verification off still uses TLS encryption (only the certificate chain is
    | not validated), and the last saved rate is always kept on failure.
    |
    */
    'rates_verify_ssl' => env('EXCHANGE_RATES_VERIFY_SSL', true),
];
