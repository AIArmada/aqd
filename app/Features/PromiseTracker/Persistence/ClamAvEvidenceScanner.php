<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Attachments\EvidenceScanner;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;

final readonly class ClamAvEvidenceScanner implements EvidenceScanner
{
    public function scan(string $path, ?string $mime): QuarantineStatus
    {
        if (! $this->enabled()) {
            return QuarantineStatus::ScanUnavailable;
        }
        if (! is_file($path) || filesize($path) === false || filesize($path) > $this->maxBytes()) {
            return QuarantineStatus::ScanUnavailable;
        }

        $socket = @stream_socket_client('tcp://'.$this->host().':'.$this->port(), $errno, $errstr, $this->timeoutSeconds());
        if ($socket === false) {
            return QuarantineStatus::ScanUnavailable;
        }
        stream_set_timeout($socket, (int) $this->timeoutSeconds(), (int) (($this->timeoutSeconds() - (int) $this->timeoutSeconds()) * 1_000_000));

        try {
            if (fwrite($socket, "zINSTREAM\0") === false) {
                return QuarantineStatus::ScanUnavailable;
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return QuarantineStatus::ScanUnavailable;
            }
            try {
                while (! feof($handle)) {
                    $chunk = fread($handle, 65536);
                    if ($chunk === false) {
                        return QuarantineStatus::ScanUnavailable;
                    }
                    if ($chunk === '') {
                        break;
                    }
                    if (fwrite($socket, pack('N', strlen($chunk)).$chunk) === false) {
                        return QuarantineStatus::ScanUnavailable;
                    }
                }
            } finally {
                fclose($handle);
            }
            if (fwrite($socket, pack('N', 0)) === false) {
                return QuarantineStatus::ScanUnavailable;
            }
            $response = stream_get_contents($socket) ?: '';
        } catch (\Throwable) {
            return QuarantineStatus::ScanUnavailable;
        } finally {
            fclose($socket);
        }

        if (str_contains($response, 'FOUND')) {
            return QuarantineStatus::ScanRejected;
        }
        if (str_contains($response, 'OK')) {
            return QuarantineStatus::ScanClean;
        }

        return QuarantineStatus::ScanUnavailable;
    }

    private function enabled(): bool
    {
        return (bool) config('ipromise.av.enabled', false);
    }

    private function host(): string
    {
        $host = config('ipromise.av.host', '127.0.0.1');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private function port(): int
    {
        $port = config('ipromise.av.port', 3310);

        return is_numeric($port) ? (int) $port : 3310;
    }

    private function timeoutSeconds(): float
    {
        $timeout = config('ipromise.av.timeout_ms', 10000);

        return is_numeric($timeout) ? max(1, ((int) $timeout) / 1000) : 10.0;
    }

    private function maxBytes(): int
    {
        $max = config('ipromise.av.max_bytes', 26214400);

        return is_numeric($max) ? max(1024, (int) $max) : 26214400;
    }
}
