<?php

namespace App\Services\Grocery;

use App\Models\Setting;

/**
 * Network scale driver: a scale (or serial-to-Ethernet bridge) that exposes a
 * line-based weight stream on TCP host:port, e.g. "1.250\r\n".
 */
class TcpScaleDriver implements ScaleDriverInterface
{
    public function key(): string
    {
        return 'tcp';
    }

    public function label(): string
    {
        return 'Network (TCP) weighing scale';
    }

    public function available(): bool
    {
        return $this->host() !== '' && $this->port() > 0;
    }

    public function readWeightKg(): float
    {
        if (! $this->available()) {
            throw new ScaleUnavailableException('No network scale configured (scale_tcp_host / scale_tcp_port).');
        }

        $socket = @fsockopen($this->host(), $this->port(), $errno, $errstr, 2.0);
        if (! $socket) {
            throw new ScaleUnavailableException("Unable to connect to scale {$this->host()}:{$this->port()} — {$errstr}");
        }

        stream_set_timeout($socket, 2);
        $line = '';
        try {
            for ($i = 0; $i < 20; $i++) {
                $chunk = fread($socket, 64);
                if ($chunk !== false && $chunk !== '') {
                    $line .= $chunk;
                    if (str_contains($line, "\n")) {
                        break;
                    }
                }
                usleep(100_000);
            }
        } finally {
            fclose($socket);
        }

        if (preg_match('/(-?\d+(?:\.\d+)?)\s*(kg|g)?/i', $line, $m)) {
            $value = (float) $m[1];
            if (strtolower($m[2] ?? '') === 'g') {
                $value /= 1000;
            }
            if ($value > 0) {
                return round($value, 3);
            }
        }

        throw new ScaleUnavailableException('No readable weight was received from the network scale.');
    }

    public function requirements(): array
    {
        return [
            'description' => 'TCP scale or serial-to-Ethernet bridge streaming a line-based weight value.',
            'host' => $this->host(),
            'port' => $this->port(),
        ];
    }

    private function host(): string
    {
        return trim((string) Setting::value('scale_tcp_host', ''));
    }

    private function port(): int
    {
        return (int) Setting::value('scale_tcp_port', 0);
    }
}
