<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use Database\Factories\ProposalConsentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property ShareVerificationLevel $level
 * @property Carbon $consented_at
 * @property-read RecordProposal $proposal
 * @property-read Party|null $party
 */
final class ProposalConsent extends Model
{
    #[\Override]
    protected $table = 'proposal_consents';

    /** @use HasFactory<ProposalConsentFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['proposal_id', 'party_id', 'name', 'level', 'channel_note', 'consented_at', 'recorded_by_user_id', 'origin_share_id'];

    protected function casts(): array
    {
        return ['level' => ShareVerificationLevel::class, 'consented_at' => 'datetime'];
    }

    /** @return BelongsTo<RecordProposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(RecordProposal::class, 'proposal_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
