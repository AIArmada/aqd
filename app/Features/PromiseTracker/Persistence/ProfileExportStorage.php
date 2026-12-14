<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Queries\ProfileExportManifest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use RuntimeException;

final class ProfileExportStorage
{
    public static function path(string $profileId, string $exportId, string $format): string
    {
        return "exports/{$profileId}/{$exportId}.{$format}.export";
    }

    /** @param resource $contents */
    public function put(string $profileId, string $exportId, string $format, $contents, ProfileExportManifest $manifest): void
    {
        $path = self::path($profileId, $exportId, $format);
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
            if (! Storage::disk('private')->put($staging, $bundle) || ! Storage::disk('private')->move($staging, $path)) {
                throw new RuntimeException('The export bundle could not be published.');
            }
        } finally {
            fclose($bundle);
            if (Storage::disk('private')->exists($staging)) {
                Storage::disk('private')->delete($staging);
            }
        }
    }

    /** @return array{manifest: ProfileExportManifest, contents: resource}|null */
    public function open(string $profileId, string $exportId, string $format): ?array
    {
        $disk = Storage::disk('private');
        $path = self::path($profileId, $exportId, $format);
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
}
