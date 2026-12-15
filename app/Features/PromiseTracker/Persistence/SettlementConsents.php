<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\ProposalConsentLevel;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProposalConsent;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Multi-party consent ledger for tri-party settlements.
 *
 * A settlement applies only with every involved party's explicit consent:
 * the profile commits by sending the offer, and each external party
 * consents through a verified share or a profile-recorded out-of-band
 * confirmation that names how consent was obtained. Any side can veto
 * by declining instead.
 */
final readonly class SettlementConsents
{
    public function __construct(private ActivityLogger $activityLogger) {}

    /**
     * Required consenting parties are read from the immutable snapshot taken
     * into the proposal terms at creation. A missing snapshot fails closed:
     * no party set can be derived, so nothing counts as consented.
     *
     * @return array{from_party_id: string|null, to_party_id: string|null}
     */
    public function requiredParties(RecordProposal $proposal): array
    {
        $terms = $proposal->terms;

        return [
            'from_party_id' => is_string($terms['required_from_party_id'] ?? null) ? $terms['required_from_party_id'] : null,
            'to_party_id' => is_string($terms['required_to_party_id'] ?? null) ? $terms['required_to_party_id'] : null,
        ];
    }

    /** @return list<string> */
    public function missing(RecordProposal $proposal): array
    {
        $required = $this->requiredParties($proposal);
        if ($required['from_party_id'] === null || $required['to_party_id'] === null) {
            return ['unresolved-consent-snapshot'];
        }

        $consented = $proposal->consents()->whereNotNull('party_id')->pluck('party_id')->map(static fn (mixed $id): string => (string) $id)->all();

        return array_values(array_diff(array_values($required), $consented));
    }

    public function record(
        RecordProposal $proposal,
        Party $party,
        string $name,
        ProposalConsentLevel $level,
        ?string $note,
        ?User $recordedBy,
        ?RecordShare $share,
    ): ProposalConsent {
        if (! in_array((string) $party->getKey(), array_values(array_filter($this->requiredParties($proposal))), true)) {
            throw ValidationException::withMessages(['party' => 'Only a party named in this settlement can consent to it.']);
        }
        if ($proposal->consents()->where('party_id', $party->getKey())->exists()) {
            throw ValidationException::withMessages(['party' => 'This party has already consented.']);
        }

        return DB::transaction(function () use ($proposal, $party, $name, $level, $note, $recordedBy, $share): ProposalConsent {
            $proposal->loadMissing('record.profile');
            $consent = ProposalConsent::query()->create([
                'proposal_id' => $proposal->getKey(),
                'party_id' => $party->getKey(),
                'name' => $name,
                'level' => $level->value,
                'channel_note' => $note,
                'consented_at' => now(),
                'recorded_by_user_id' => $recordedBy?->getKey(),
                'origin_share_id' => $share?->getKey(),
            ]);
            $this->activityLogger->record(
                $proposal->record->profile,
                $recordedBy,
                $consent,
                'settlement_consent_recorded',
                after: [
                    'proposal_id' => $proposal->getKey(),
                    'party_id' => $party->getKey(),
                    'level' => $level->value,
                ],
            );

            return $consent;
        });
    }
}
