<?php

namespace App\Services\Grocery;

class ManualScaleDriver implements ScaleDriverInterface
{
    public function key(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return 'Manual weight entry';
    }

    public function available(): bool
    {
        return true;
    }

    public function readWeightKg(): float
    {
        throw new ScaleUnavailableException('Manual entry requires a cashier-supplied weight.');
    }

    public function requirements(): array
    {
        return [
            'description' => 'No hardware required. The cashier types the measured weight at the POS.',
        ];
    }
}
