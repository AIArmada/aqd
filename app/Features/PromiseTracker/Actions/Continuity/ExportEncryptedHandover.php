<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Domain\Queries\HandoverPackageData;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\HandoverPackageCrypto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ExportEncryptedHandover
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly HandoverPackageCrypto $crypto,
        private readonly HandoverPackageData $packageData,
    ) {}

    /** @return array{filename: string, contents: string} */
    public function handle(User $user, FinancialProfile $profile, string $passphrase): array
    {
        Gate::forUser($user)->authorize('update', $profile);
        if (strlen($passphrase) < 12) {
            throw ValidationException::withMessages(['passphrase' => 'Choose at least 12 characters for the handover package passphrase.']);
        }

        $payload = json_encode($this->packageData->forProfile($profile), JSON_THROW_ON_ERROR);
        $contents = $this->crypto->encrypt($payload, $passphrase);
        $filename = 'ipromise-handover-'.now()->format('Ymd-His').'.json';

        DB::transaction(function () use ($user, $profile): void {
            $locked = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $locked);
            $this->activityLogger->record(
                $locked,
                $user,
                $locked,
                'handover_package_exported',
                after: ['format' => 'ipromise-handover', 'version' => 1],
            );
        });

        return ['filename' => $filename, 'contents' => $contents];
    }
}
