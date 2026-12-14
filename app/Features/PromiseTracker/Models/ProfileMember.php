<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use Carbon\CarbonInterface;
use Database\Factories\ProfileMemberFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property MemberRole $role
 * @property CarbonInterface|null $accepted_at
 * @property CarbonInterface|null $revoked_at
 * @property-read User|null $user
 * @property-read FinancialProfile $profile
 */
final class ProfileMember extends Model
{
    #[\Override]
    protected $table = 'profile_members';

    /** @use HasFactory<ProfileMemberFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['role', 'accepted_at', 'revoked_at'];

    protected function casts(): array
    {
        return ['role' => MemberRole::class, 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
