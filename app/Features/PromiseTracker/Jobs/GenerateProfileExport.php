<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Jobs;

use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProfileExportStorage;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use OverflowException;
use RuntimeException;

final class GenerateProfileExport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $profileId,
        public string $userId,
        public string $format,
        public string $exportId,
        public int $expiresAt,
    ) {}

    public function handle(ProfileExport $export, ProfileAccess $profileAccess): void
    {
        if ($this->expiresAt <= now()->timestamp) {
            return;
        }

        $storage = app(ProfileExportStorage::class);
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }
        $profile = $profileAccess->accessibleProfiles($user)->whereKey($this->profileId)->first();
        if ($profile === null) {
            return;
        }
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('The export stream could not be opened.');
        }

        try {
            try {
                $manifest = $export->write($profile, $user, $this->format, $stream);
            } catch (OverflowException) {
                $storage->fail($this->profileId, $this->exportId, $this->format, $this->expiresAt);

                return;
            }
            if (! $export->manifestVisible($profile, $user, $manifest)) {
                return;
            }
            rewind($stream);
            $storage->put(
                $this->profileId,
                $this->exportId,
                $this->format,
                $this->expiresAt,
                $stream,
                $manifest,
            );
        } finally {
            fclose($stream);
        }
    }
}
