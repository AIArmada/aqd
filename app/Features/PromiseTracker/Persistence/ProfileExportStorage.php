<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Queries\ProfileExportManifest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use Throwable;

final class ProfileExportStorage
{
    public static function path(string $profileId, string $exportId, string $format, int $expiresAt): string
    {
        return "exports/{$expiresAt}/{$profileId}/{$exportId}.{$format}.export";
    }

    public static function failurePath(string $profileId, string $exportId, string $format, int $expiresAt): string
    {
        return self::path($profileId, $exportId, $format, $expiresAt).'.failed';
    }

    public function fail(string $profileId, string $exportId, string $format, int $expiresAt): void
    {
        if ($expiresAt <= now()->timestamp) {
            return;
        }

        Storage::disk('private')->put(self::failurePath($profileId, $exportId, $format, $expiresAt), 'export_too_large');
    }

    public function hasFailure(string $profileId, string $exportId, string $format, int $expiresAt): bool
    {
        return $expiresAt > now()->timestamp
            && Storage::disk('private')->exists(self::failurePath($profileId, $exportId, $format, $expiresAt));
    }

    /** @param resource $contents */
    public function put(string $profileId, string $exportId, string $format, int $expiresAt, $contents, ProfileExportManifest $manifest): void
    {
        if ($expiresAt <= now()->timestamp) {
            return;
        }

        $path = self::path($profileId, $exportId, $format, $expiresAt);
        $staging = $path.'.'.Str::uuid().'.pending';
        $bundle = fopen('php://temp', 'w+');
        if ($bundle === false) {
            throw new RuntimeException('The export bundle stream could not be opened.');
        }

        try {
            $header = $manifest->toJson()."\n";
            if (fwrite($bundle, $header) !== strlen($header) || stream_copy_to_stream($contents, $bundle) === false || ! rewind($bundle)) {
                throw new RuntimeException('The export bundle could not be assembled.');
            }
            if (! Storage::disk('private')->put($staging, $bundle)) {
                throw new RuntimeException('The export bundle could not be staged.');
            }
            if ($expiresAt <= now()->timestamp) {
                return;
            }
            if (! Storage::disk('private')->move($staging, $path)) {
                throw new RuntimeException('The export bundle could not be published.');
            }
            $failure = self::failurePath($profileId, $exportId, $format, $expiresAt);
            if (Storage::disk('private')->exists($failure)) {
                Storage::disk('private')->delete($failure);
            }
        } finally {
            fclose($bundle);
            if (Storage::disk('private')->exists($staging)) {
                Storage::disk('private')->delete($staging);
            }
        }
    }

    /** @return array{manifest: ProfileExportManifest, contents: resource}|null */
    public function open(string $profileId, string $exportId, string $format, int $expiresAt): ?array
    {
        if ($expiresAt <= now()->timestamp) {
            return null;
        }

        $disk = Storage::disk('private');
        $path = self::path($profileId, $exportId, $format, $expiresAt);
        try {
            $stream = $disk->readStream($path);
        } catch (UnableToReadFile) {
            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }

        $header = fgets($stream);
        $manifest = is_string($header) && str_ends_with($header, "\n") ? ProfileExportManifest::fromJson($header) : null;
        if ($manifest === null) {
            fclose($stream);

            return null;
        }

        return ['manifest' => $manifest, 'contents' => $stream];
    }

    public function expire(): int
    {
        $disk = Storage::disk('private');
        $failures = 0;
        $now = now()->timestamp;

        foreach ($disk->directories('exports') as $directory) {
            $name = basename($directory);
            if (! ctype_digit($name) || (int) $name > $now) {
                continue;
            }

            try {
                if (! $disk->deleteDirectory($directory)) {
                    throw new RuntimeException('Unable to dispose of expired exports.');
                }
            } catch (Throwable $exception) {
                report($exception);
                $failures++;
            }
        }

        return $failures;
    }
}
