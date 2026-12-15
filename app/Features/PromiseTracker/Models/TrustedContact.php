<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use Database\Factories\TrustedContactFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property TrustedContactStatus $status
 * @property Carbon|null $verified_at
 * @property Carbon|null $review_due_at
 * @property Carbon|null $last_reviewed_at
 * @property Carbon|null $verification_expires_at
 * @property int $verification_attempts
 * @property int $verification_resends
 * @property Carbon|null $verification_window_started_at
 * @property-read FinancialProfile $profile
 * @property-read User $nominator
 */
final class TrustedContact extends Model
{
    #[\Override]
    protected $table = 'trusted_contacts';

    /** @use HasFactory<TrustedContactFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'financial_profile_id', 'nominated_by', 'name', 'email', 'status',
        'verification_code_hash', 'verification_expires_at', 'verification_attempts', 'verification_resends', 'verification_window_started_at',
        'verified_at', 'last_reviewed_at', 'review_due_at',
    ];

    #[\Override]
    protected $hidden = ['verification_code_hash'];

    protected function casts(): array
    {
        return [
            'status' => TrustedContactStatus::class,
            'verification_expires_at' => 'datetime',
            'verification_attempts' => 'integer',
            'verification_resends' => 'integer',
            'verification_window_started_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_reviewed_at' => 'datetime',
            'review_due_at' => 'datetime',
        ];
    }

    public function reviewIsCurrent(): bool
    {
        return $this->status === TrustedContactStatus::Verified
            && $this->review_due_at !== null
            && $this->review_due_at->isFuture();
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class, 'financial_profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function nominator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nominated_by');
    }

    /** @return HasMany<LegacyAccessRequest, $this> */
    public function accessRequests(): HasMany
    {
        return $this->hasMany(LegacyAccessRequest::class);
    }
}
