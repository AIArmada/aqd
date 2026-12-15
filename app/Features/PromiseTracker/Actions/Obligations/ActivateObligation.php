<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\ActivateObligationData;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ActivateObligation
{
    public function __construct(
        private readonly RecordWriteLock $writeLock,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function handle(User $user, Obligation $obligation, ActivateObligationData $data): Obligation
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('update', $obligation->record);

        return DB::transaction(function () use ($user, $obligation, $data): Obligation {
            $locked = $this->writeLock->obligation($obligation);
            $locked->loadMissing('record.profile');
            Gate::forUser($user)->authorize('update', $locked->record);

            if (! $locked->kind->requiresActivation()) {
                throw ValidationException::withMessages(['obligation' => 'Only conditional and contingent promises require activation.']);
            }
            if ($locked->activated_at !== null) {
                throw ValidationException::withMessages(['obligation' => 'This promise is already active.']);
            }

            $locked->forceFill([
                'activated_at' => now(),
                'activation_note' => $data->note ?? $locked->activation_note,
            ])->save();
            $this->activityLogger->record(
                $locked->record->profile,
                $user,
                $locked,
                'obligation_activated',
                after: ['obligation_id' => $locked->getKey(), 'kind' => $locked->kind->value],
            );

            return $locked;
        });
    }
}
