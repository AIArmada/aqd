<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum EvidenceProvenance: string
{
    case Recollection = 'recollection';
    case SupportingDocument = 'supporting_document';
    case Acknowledgement = 'acknowledgement';
    case VersionAcceptance = 'version_acceptance';
    case IdentityVerification = 'identity_verification';
    case ExternalTransaction = 'external_transaction';
}
