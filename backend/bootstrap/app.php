<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum bearer-token authentication is used, so the stateful-domain
        // cookie middleware is intentionally not registered.

        // Baseline security headers on every response (nosniff, no framing,
        // no-referrer, strict CSP on JSON).
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            // `active` → 403 when the authenticated account is not active
            // (deactivation takes effect even for already-issued tokens).
            'active' => \App\Http\Middleware\EnsureUserIsActive::class,
            'module' => \App\Http\Middleware\ModuleMiddleware::class,
            // `flag:<key>` → 403 unless the business option is enabled in Settings.
            'flag' => \App\Http\Middleware\FlagMiddleware::class,
            // `set-locale` → app locale follows the signed-in user's language so
            // API validation messages are translated (en / ur).
            'set-locale' => \App\Http\Middleware\SetLocale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always render API requests (even without an Accept header) as JSON,
        // so unauthenticated requests return a clean 401 rather than a redirect.
        $exceptions->shouldRenderJsonWhen(function (Request $request) {
            return $request->is('api/*') || $request->expectsJson();
        });

        // Sanctum redirects unauthenticated users to a route named 'login' which
        // does not exist in this API-only app; return a clean JSON 401 instead.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }
        });
    })->create();
