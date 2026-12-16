<?php

namespace App\Jobs;

use App\Services\RealtimeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Delivers a content-free "notifications changed" pulse to the realtime
 * fan-out server.
 *
 * Queued (QUEUE_CONNECTION=database) so a notification created on the POS hot
 * path (every sale) never blocks the request on a synchronous HTTP POST to the
 * fan-out server. If no queue worker is running, the pulse is simply dropped —
 * the frontend's polling remains the reliable fallback, so an update is never
 * lost, only delayed.
 */
class PublishNotificationPulse implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $userId)
    {
        //
    }

    public function handle(): void
    {
        RealtimeService::publishNotification($this->userId);
    }
}
