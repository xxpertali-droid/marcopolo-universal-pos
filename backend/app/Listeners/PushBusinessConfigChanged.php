<?php

namespace App\Listeners;

use App\Events\BusinessConfigChanged;
use App\Services\RealtimeService;

/**
 * Push a config change to every connected client (WebSocket fan-out).
 */
class PushBusinessConfigChanged
{
    public function handle(BusinessConfigChanged $event): void
    {
        RealtimeService::publish($event->snapshot);
    }
}
