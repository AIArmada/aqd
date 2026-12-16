<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum ProposalConsentLevel: string
{
    case Claimed = 'claimed';
    case Verified = 'verified';
    case RecordedAttestation = 'recorded_attestation';
}
