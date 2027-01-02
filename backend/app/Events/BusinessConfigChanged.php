<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised whenever the business configuration changes (module enabled/disabled,
 * business type switched, settings/flags/module permissions updated).
 *
 * The snapshot is the canonical GET /settings payload, so every connected
 * client applies it directly — no follow-up request, no stale config.
 */
class BusinessConfigChanged
{
    use Dispatchable;

    /**
     * @param array<string, mixed> $snapshot
     */
    public function __construct(
        public array $snapshot,
    ) {
    }
}
