<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Publishes business-config snapshots to the WebSocket fan-out server.
 *
 * The call is fire-and-forget: a config change must never fail the request
 * that caused it, so a dead fan-out server is swallowed (reported) rather than
 * surfacing to the admin. The frontend's own reconnect logic re-syncs from
 * GET /settings when the socket comes back, so no update is lost.
 */
class RealtimeService
{
    /**
     * The private channel every client of THIS install subscribes to.
     *
     * Derived from the app key so it is stable across business-type switches
     * (the tenant never changes) but unique per install — an install's channel
     * can never receive another install's config (tenant isolation).
     */
    public static function channel(): string
    {
        return 'config.'.substr(sha1((string) config('app.key')), 0, 12);
    }

    /**
     * Push a config snapshot to every client subscribed to the channel.
     */
    public static function publish(array $snapshot): void
    {
        if (! config('realtime.enabled')) {
            return;
        }

        // Never open a socket under the test suite unless the test explicitly
        // opted in. The config default is baked before PHPUnit flips APP_ENV to
        // testing (the console bootstrap), so a config-file-time check cannot
        // see the test environment — this runtime gate can. Without it, the
        // fan-out POST is recorded by Http::fake() in unrelated tests and breaks
        // assertions like CurrencyTest's Http::assertNothingSent().
        if (app()->runningUnitTests() && ! config('realtime.allow_in_tests')) {
            return;
        }

        try {
            $response = Http::asJson()
                ->timeout(2)
                ->post(config('realtime.ws_http_url').'/publish', [
                    'channel' => self::channel(),
                    'secret' => config('realtime.ws_secret'),
                    'event' => 'business.config.changed',
                    'data' => $snapshot,
                ]);

            // A non-2xx (e.g. 403 wrong secret, 400 malformed) is NOT a network
            // exception, so the catch below never sees it. Without this check a
            // misconfigured fan-out (mismatched REALTIME_WS_SECRET) would fail
            // SILENTLY — the config change would still save but no client would
            // ever be notified. Log it so the misconfiguration is visible.
            if ($response->failed() || $response->status() !== 200) {
                report(new \RuntimeException(sprintf(
                    'Realtime fan-out rejected the config publish (HTTP %d). Check REALTIME_WS_SECRET matches the fan-out server.',
                    $response->status()
                )));
            }
        } catch (\Throwable $e) {
            // Never break a settings save because the fan-out server is down.
            report($e);
        }
    }
}
