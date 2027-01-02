<?php

namespace App\Providers;

use App\Events\BusinessConfigChanged;
use App\Listeners\NotificationSubscriber;
use App\Listeners\PushBusinessConfigChanged;
use App\Models\Setting;
use App\Observers\SettingObserver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Production behind a TLS-terminating host/proxy: force generated URLs
        // (e.g. asset('storage/...') image URLs) to https so browsers never see
        // mixed content. Controlled by FORCE_HTTPS in .env (config-cached safe).
        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        // Map real business events to in-app notifications.
        Event::subscribe(NotificationSubscriber::class);

        // Broadcast a config snapshot whenever any Setting changes, so every
        // signed-in client updates its UI in realtime (no browser refresh).
        Event::listen(BusinessConfigChanged::class, PushBusinessConfigChanged::class);
        Setting::observe(SettingObserver::class);

        // Password reset emails link to the SPA's /reset-password page (token +
        // email in the query string). There is no server-rendered reset view.
        ResetPassword::createUrlUsing(function ($notifiable, string $token): string {
            $frontend = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

            return $frontend.'/reset-password?token='.$token.'&email='.urlencode($notifiable->getEmailForPasswordReset());
        });
    }
}
