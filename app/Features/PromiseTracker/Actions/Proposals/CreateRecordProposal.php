<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Proposals;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class CreateRecordProposal
{
    public function __construct(
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Obligation $obligation, CreateRecordProposalData $data): RecordProposal
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data): RecordProposal {
            $locked = $this->writeLock->obligation($obligation);
            $locked->loadMissing('record.profile');
            Gate::forUser($user)->authorize('recordMovement', $locked);

            $proposal = $this->lifecycle->create(
                $locked->record,
                $locked,
                ProposalOrigin::Profile,
                $user,
                null,
                (string) $user->name,
                $data,
            );

            if ($proposal->status->value === 'sent') {
                $this->lifecycle->notifyProfile($locked->record, $proposal, NotificationType::ProposalSent, $user);
            }

            return $proposal;
        });
    }
}
