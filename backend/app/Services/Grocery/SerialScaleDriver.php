<?php

namespace App\Services\Grocery;

use App\Models\Setting;

/**
 * RS-232 / USB-serial weighing scale driver.
 *
 * Requirements: PHP ext-dio, a scale configured to stream "<weight> kg\r\n" (or
 * "<weight>\r\n" in kg) at 9600 8N1, and setting scale_serial_port (e.g. COM3).
 * When the extension or port is missing this driver reports unavailable — it
 * never pretends to be connected.
 */
class SerialScaleDriver implements ScaleDriverInterface
{
    public function key(): string
    {
        return 'serial';
    }

    public function label(): string
    {
        return 'Serial / USB weighing scale';
    }

    public function available(): bool
    {
        return extension_loaded('dio') && $this->port() !== '';
    }

    public function readWeightKg(): float
    {
        if (! extension_loaded('dio')) {
            throw new ScaleUnavailableException('PHP ext-dio is not installed; serial scale integration is unavailable.');
        }
        $port = $this->port();
        if ($port === '') {
            throw new ScaleUnavailableException('No serial scale port configured (scale_serial_port).');
        }

        $handle = @dio_open($port, O_RDWR | O_NOCTTY | O_NONBLOCK);
        if (! $handle) {
            throw new ScaleUnavailableException("Unable to open scale port {$port}.");
        }

        try {
            $line = '';
            for ($i = 0; $i < 40; $i++) {
                $chunk = @dio_read($handle, 64);
                if ($chunk !== false && $chunk !== '') {
                    $line .= $chunk;
                    if (str_contains($line, "\n")) {
                        break;
                    }
                }
                usleep(100_000);
            }
        } finally {
            @dio_close($handle);
        }

        $weight = $this->parseWeight($line);
        if ($weight === null) {
            throw new ScaleUnavailableException('No readable weight was received from the serial scale.');
        }

        return $weight;
    }

    public function requirements(): array
    {
        return [
            'description' => 'PHP ext-dio, scale serial port (scale_serial_port), 9600 8N1 stream.',
            'extension' => 'dio',
            'extension_loaded' => extension_loaded('dio'),
            'port' => $this->port(),
        ];
    }

    private function port(): string
    {
        return trim((string) Setting::value('scale_serial_port', ''));
    }

    private function parseWeight(string $line): ?float
    {
        if (preg_match('/(-?\d+(?:\.\d+)?)\s*(kg|g)?/i', $line, $m)) {
            $value = (float) $m[1];
            $unit = strtolower($m[2] ?? '');
            if ($unit === 'g') {
                $value /= 1000;
            }

            return $value > 0 ? round($value, 3) : null;
        }

        return null;
    }
}
