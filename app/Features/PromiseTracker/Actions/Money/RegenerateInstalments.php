<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Money;

use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RegenerateInstalments
{
    public function __construct(private readonly GenerateInstalmentSchedule $generateInstalmentSchedule, private readonly RecordWriteLock $writeLock) {}

    /** @return array<int, Instalment> */
    public function handle(User $user, Obligation $obligation, GenerateInstalmentScheduleData $data): array
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('update', $obligation->record);

        return DB::transaction(function () use ($user, $obligation, $data): array {
            $locked = $this->writeLock->obligation($obligation);
            $locked->loadMissing('record.profile');
            Gate::forUser($user)->authorize('update', $locked->record);
            $hasPaidInstalment = $locked->instalments()->where('paid_minor', '>', 0)->exists();
            $hasAllocation = $locked->instalments()->whereHas('allocations')->exists();

            if ($hasPaidInstalment || $hasAllocation) {
                throw ValidationException::withMessages(['schedule' => 'A schedule cannot be regenerated after a payment has been allocated.']);
            }

            $locked->instalments()->delete();

            return $this->generateInstalmentSchedule->handle($user, $locked, $data);
        });
    }
}
