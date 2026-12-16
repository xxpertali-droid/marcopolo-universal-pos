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

        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'module' => \App\Http\Middleware\ModuleMiddleware::class,
            // `flag:<key>` → 403 unless the business option is enabled in Settings.
            'flag' => \App\Http\Middleware\FlagMiddleware::class,
        ]);

        // Resolve the request locale from the signed-in user's preference (or the
        // client's X-Locale header) so validation & other framework messages are
        // returned in the user's chosen language (en / roman-ur / ur).
        $middleware->api(append: [
            \App\Http\Middleware\SetLocale::class,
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
