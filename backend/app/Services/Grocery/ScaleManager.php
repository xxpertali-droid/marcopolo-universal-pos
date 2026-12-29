<?php

namespace App\Services\Grocery;

use App\Models\Setting;

/**
 * Resolves the configured scale driver. The manual driver is always available
 * and never fabricates hardware connectivity.
 */
class ScaleManager
{
    /**
     * @var array<string, ScaleDriverInterface>
     */
    private array $drivers;

    public function __construct()
    {
        $this->drivers = [
            'manual' => new ManualScaleDriver(),
            'serial' => new SerialScaleDriver(),
            'tcp' => new TcpScaleDriver(),
        ];
    }

    public function driver(?string $key = null): ScaleDriverInterface
    {
        $key = $key ?: (string) Setting::value('scale_driver', 'manual');
        if (! isset($this->drivers[$key])) {
            throw new \InvalidArgumentException("Unknown scale driver \"{$key}\".");
        }

        return $this->drivers[$key];
    }

    public function activeKey(): string
    {
        $key = (string) Setting::value('scale_driver', 'manual');

        return isset($this->drivers[$key]) ? $key : 'manual';
    }

    /**
     * @return array<int, array{key:string,label:string,available:bool,active:bool,requirements:array}>
     */
    public function catalog(): array
    {
        $active = $this->activeKey();
        $rows = [];
        foreach ($this->drivers as $key => $driver) {
            $rows[] = [
                'key' => $key,
                'label' => $driver->label(),
                'available' => $driver->available(),
                'active' => $key === $active,
                'requirements' => $driver->requirements(),
            ];
        }

        return $rows;
    }

    /**
     * Read the configured scale. The manual driver returns the supplied manual
     * weight (or throws when none was supplied).
     */
    public function read(?float $manualWeightKg = null): float
    {
        $driver = $this->driver();
        if ($driver->key() === 'manual') {
            if ($manualWeightKg === null || $manualWeightKg <= 0) {
                throw new ScaleUnavailableException('Enter a weight manually (the manual scale driver has no hardware reading).');
            }

            return round($manualWeightKg, 3);
        }

        if (! $driver->available()) {
            throw new ScaleUnavailableException('The configured scale is not connected.');
        }

        return $driver->readWeightKg();
    }
}
