<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $profile_id
 * @property string $offered_by
 * @property string $recipient_member_id
 * @property Carbon $expires_at
 * @property-read FinancialProfile $profile
 * @property-read ProfileMember $recipient
 */
final class ProfileOwnershipOffer extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'profile_ownership_offers';

    #[\Override]
    protected $fillable = ['profile_id', 'offered_by', 'recipient_member_id', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return BelongsTo<ProfileMember, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(ProfileMember::class, 'recipient_member_id');
    }
}
