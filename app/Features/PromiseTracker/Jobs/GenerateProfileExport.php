<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Jobs;

use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProfileExportStorage;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class GenerateProfileExport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $profileId,
        public string $userId,
        public string $format,
        public string $exportId,
    ) {}

    public function handle(ProfileExport $export, ProfileAccess $profileAccess): void
    {
        $storage = app(ProfileExportStorage::class);
        $profile = FinancialProfile::query()->findOrFail($this->profileId);
        $user = User::query()->findOrFail($this->userId);
        $profileAccess->accessibleProfiles($user)->whereKey($profile->getKey())->firstOrFail();
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('The export stream could not be opened.');
        }

        try {
            $manifest = $export->write($profile, $user, $this->format, $stream);
            rewind($stream);
            $storage->put(
                $this->profileId,
                $this->exportId,
                $this->format,
                $stream,
                $manifest->toJson(),
            );
        } finally {
            fclose($stream);
        }
    }

    public static function path(string $profileId, string $exportId, string $format): string
    {
        return ProfileExportStorage::path($profileId, $exportId, $format);
    }

    public static function manifestPath(string $profileId, string $exportId): string
    {
        return ProfileExportStorage::manifestPath($profileId, $exportId);
    }
}
