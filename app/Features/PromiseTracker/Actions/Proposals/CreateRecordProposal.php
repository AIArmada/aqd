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
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class CreateRecordProposal
{
    public function __construct(
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, Obligation $obligation, CreateRecordProposalData $data, ?string $submissionKey = null): RecordProposal
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data, $submissionKey): RecordProposal {
            $locked = $this->writeLock->obligation($obligation);
            $locked->loadMissing('record.profile');
            Gate::forUser($user)->authorize('recordMovement', $locked);

            return $this->submissions->run(
                $user,
                $locked->record->profile,
                'proposal.create',
                $submissionKey,
                [
                    'obligation_id' => (string) $locked->getKey(),
                    'kind' => $data->kind->value,
                    'terms' => $data->terms,
                    'rationale' => $data->rationale,
                    'expires_on' => $data->expiresAt->toDateString(),
                    'send' => $data->send,
                ],
                function () use ($user, $locked, $data): RecordProposal {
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
                },
                fn (RecordProposal $proposal): array => ['proposal_id' => (string) $proposal->getKey()],
                function (array $stored) use ($user, $locked): RecordProposal {
                    $fresh = Obligation::query()->whereKey($locked->getKey())->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return RecordProposal::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['proposal_id'])->firstOrFail();
                },
            );
        });
    }
}
