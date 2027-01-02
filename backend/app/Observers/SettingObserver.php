<?php

namespace App\Observers;

use App\Events\BusinessConfigChanged;
use App\Models\Setting;
use App\Services\BusinessConfigService;

/**
 * Broadcasts a config snapshot whenever a Setting row changes.
 *
 * Setting::set() is the single write path for every piece of business
 * configuration (business_type, module_overrides, business flags, tax rate,
 * currency, ...), so observing the model's `saved` hook catches every config
 * mutation with one registration — there is no second place to forget to
 * dispatch from.
 */
class SettingObserver
{
    public function saved(Setting $setting): void
    {
        // Only broadcast when realtime is enabled (off under phpunit / when the
        // fan-out server is intentionally disabled). The dispatch is cheap; the
        // HTTP publish is gated inside RealtimeService.
        if (! config('realtime.enabled')) {
            return;
        }

        BusinessConfigChanged::dispatch(BusinessConfigService::snapshot());
    }
}
