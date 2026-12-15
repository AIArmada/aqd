<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use Database\Factories\RecordProposalFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property ProposalKind $kind
 * @property ProposalStatus $status
 * @property ProposalOrigin $origin
 * @property array<string, mixed> $terms
 * @property Carbon $expires_at
 * @property Carbon|null $responded_at
 * @property Carbon|null $applied_at
 * @property-read Record $record
 * @property-read Obligation $obligation
 * @property-read User|null $originatorUser
 * @property-read RecordShare|null $originatorShare
 */
final class RecordProposal extends Model
{
    #[\Override]
    protected $table = 'record_proposals';

    /** @use HasFactory<RecordProposalFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'record_id', 'obligation_id', 'origin', 'originator_user_id', 'originator_share_id',
        'originator_name', 'recipient_party_id', 'kind', 'status', 'terms', 'terms_hash',
        'rationale', 'version', 'supersedes_id', 'expires_at', 'responded_name', 'responded_at', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ProposalKind::class,
            'status' => ProposalStatus::class,
            'origin' => ProposalOrigin::class,
            'terms' => 'array',
            'version' => 'integer',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function effectiveStatus(): ProposalStatus
    {
        if ($this->status->isOpen() && $this->expires_at->isPast()) {
            return ProposalStatus::Expired;
        }

        return $this->status;
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function originatorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'originator_user_id');
    }

    /** @return BelongsTo<RecordShare, $this> */
    public function originatorShare(): BelongsTo
    {
        return $this->belongsTo(RecordShare::class, 'originator_share_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function recipientParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'recipient_party_id');
    }

    /** @return BelongsTo<RecordProposal, $this> */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /** @return HasMany<ProposalConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(ProposalConsent::class, 'proposal_id')->orderBy('consented_at');
    }
}
