<?php

namespace App\Providers;

use App\Events\BusinessConfigChanged;
use App\Listeners\NotificationSubscriber;
use App\Listeners\PushBusinessConfigChanged;
use App\Models\Setting;
use App\Observers\SettingObserver;
use Illuminate\Support\Facades\Event;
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
        // Map real business events to in-app notifications.
        Event::subscribe(NotificationSubscriber::class);

        // Broadcast a config snapshot whenever any Setting changes, so every
        // signed-in client updates its UI in realtime (no browser refresh).
        Event::listen(BusinessConfigChanged::class, PushBusinessConfigChanged::class);
        Setting::observe(SettingObserver::class);
    }
}
