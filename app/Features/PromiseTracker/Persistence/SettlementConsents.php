<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProposalConsent;
use App\Features\PromiseTracker\Models\RecordParty;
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

    /** @return array{from_party_id: string|null, to_party_id: string|null} */
    public function requiredParties(RecordProposal $proposal): array
    {
        $terms = $proposal->terms;
        $from = $this->leg((string) ($terms['from_obligation_id'] ?? ''));
        $to = $this->leg((string) ($terms['to_obligation_id'] ?? ''));

        return [
            'from_party_id' => $from === null ? null : $this->primaryCounterpartyId($from),
            'to_party_id' => $to === null ? null : $this->primaryCounterpartyId($to),
        ];
    }

    /** @return list<string> */
    public function missing(RecordProposal $proposal): array
    {
        $required = array_values(array_filter($this->requiredParties($proposal)));
        if ($required === []) {
            return [];
        }

        $consented = $proposal->consents()->whereNotNull('party_id')->pluck('party_id')->map(static fn (mixed $id): string => (string) $id)->all();

        return array_values(array_diff($required, $consented));
    }

    public function record(
        RecordProposal $proposal,
        Party $party,
        string $name,
        ShareVerificationLevel $level,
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

    private function leg(string $obligationId): ?Obligation
    {
        if ($obligationId === '') {
            return null;
        }

        return Obligation::query()->whereKey($obligationId)->first();
    }

    private function primaryCounterpartyId(Obligation $obligation): ?string
    {
        $id = RecordParty::query()
            ->where('record_id', $obligation->record_id)
            ->where('role', PartyRole::Counterparty->value)
            ->where('is_primary', true)
            ->value('party_id');

        return $id === null ? null : (string) $id;
    }
}
