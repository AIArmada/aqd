<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\User;

final readonly class ChargePrincipalChange
{
    public function __construct(
        private ChargeTermsHash $chargeTermsHash,
        private ActivityLogger $activityLogger,
        private ChargeProposalInvalidator $proposalInvalidator,
    ) {}

    public function handle(Obligation $obligation, ?User $user): void
    {
        $terms = ObligationChargeTerm::query()
            ->whereKey($obligation->getKey())
            ->lockForUpdate()
            ->first();
        if (! $terms instanceof ObligationChargeTerm) {
            return;
        }

        $before = [
            'mode' => $terms->mode,
            'is_formal' => $terms->is_formal,
            'fixed_total_agreed_upfront_at' => $terms->fixed_total_agreed_upfront_at?->toIso8601String(),
        ];
        $mode = $terms->mode === 'auto_apply' ? 'auto_propose' : $terms->mode;
        $terms->forceFill([
            'mode' => $mode,
            'is_formal' => false,
            'fixed_total_agreed_upfront_at' => null,
            'fixed_total_agreed_upfront_by' => null,
        ]);
        $obligation->setRelation('chargeTerms', $terms);
        $newHash = $this->chargeTermsHash->forObligation($obligation);
        $terms->forceFill([
            'terms_hash' => $newHash,
            'last_charge_on' => null,
            'next_charge_on' => null,
        ])->save();
        $this->proposalInvalidator->invalidateAll($obligation, $user, 'Principal changed');

        $this->activityLogger->record(
            $obligation->record->profile,
            $user,
            $terms,
            'charge_terms_invalidated',
            before: $before,
            after: [
                'mode' => $terms->mode,
                'is_formal' => false,
                'fixed_total_agreed_upfront_at' => null,
                'terms_hash' => $newHash,
            ],
        );
    }
}
