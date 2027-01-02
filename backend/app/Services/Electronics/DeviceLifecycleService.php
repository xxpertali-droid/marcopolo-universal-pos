<?php

namespace App\Services\Electronics;

use App\Models\DeviceLifecycleEvent;
use App\Models\ProductSerial;

/**
 * Writes the append-only lifecycle history of a serialised device.
 *
 * Every meaningful transition (registration, purchase, sale, refund, warranty,
 * repair, trade-in, buyback, activation, RMA, status change) calls record() so
 * a device's full timeline can be reconstructed from one table.
 */
class DeviceLifecycleService
{
    public function record(
        ProductSerial $serial,
        string $event,
        ?string $description = null,
        array $metadata = [],
        ?int $userId = null
    ): DeviceLifecycleEvent {
        return DeviceLifecycleEvent::create([
            'serial_id' => $serial->id,
            'event' => $event,
            'description' => $description,
            'metadata' => $metadata ?: null,
            'user_id' => $userId,
        ]);
    }

    /**
     * Record a status change, including the previous status in the metadata.
     */
    public function statusChanged(
        ProductSerial $serial,
        string $from,
        string $to,
        ?int $userId = null,
        ?string $description = null
    ): DeviceLifecycleEvent {
        return $this->record(
            $serial,
            'status_changed',
            $description ?? "Status changed from {$from} to {$to}",
            ['from' => $from, 'to' => $to],
            $userId
        );
    }
}
