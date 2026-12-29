<?php

namespace App\Services\Grocery;

use App\Models\Setting;
use InvalidArgumentException;
use RuntimeException;

/**
 * Digital weighing scale integration contract.
 *
 * Hardware is NEVER faked: a driver that cannot reach a physical scale raises
 * a ScaleUnavailableException, and the caller falls back to manual weight
 * entry. Supported drivers:
 *
 *   - manual: the cashier types the weight (always available)
 *   - serial: RS-232 / USB-serial scale streaming "<weight>\r\n" (requires
 *     ext-dio and a configured COM port; see docs/GROCERY_SCALE_INTEGRATION.md)
 *   - tcp:    network scale exposing a line-based weight stream on host:port
 */
interface ScaleDriverInterface
{
    /** Machine key: manual | serial | tcp */
    public function key(): string;

    /** Human label shown in the POS/device picker. */
    public function label(): string;

    /** Whether this driver can physically read right now. */
    public function available(): bool;

    /**
     * Read one stable weight in kilograms.
     *
     * @throws ScaleUnavailableException when hardware/connection is unavailable
     * @throws InvalidArgumentException on a malformed driver configuration
     */
    public function readWeightKg(): float;

    /** Hardware requirements, surfaced to admins. */
    public function requirements(): array;
}
