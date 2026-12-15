<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use Database\Factories\LegacyAccessRequestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property LegacyAccessStatus $status
 * @property Carbon|null $access_expires_at
 * @property Carbon|null $verification_expires_at
 * @property Carbon|null $verification_window_started_at
 * @property Carbon|null $decided_at
 * @property-read FinancialProfile $profile
 * @property-read TrustedContact $trustedContact
 * @property-read User|null $decider
 */
final class LegacyAccessRequest extends Model
{
    #[\Override]
    protected $table = 'legacy_access_requests';

    /** @use HasFactory<LegacyAccessRequestFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'financial_profile_id', 'trusted_contact_id', 'status', 'reason', 'proof_reference',
        'verification_code_hash', 'verification_expires_at', 'verification_attempts', 'verification_resends', 'verification_window_started_at',
        'access_expires_at', 'decided_by', 'decision_note', 'decided_at',
    ];

    #[\Override]
    protected $hidden = ['verification_code_hash'];

    protected function casts(): array
    {
        return [
            'status' => LegacyAccessStatus::class,
            'verification_expires_at' => 'datetime',
            'verification_attempts' => 'integer',
            'verification_resends' => 'integer',
            'verification_window_started_at' => 'datetime',
            'access_expires_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function effectiveStatus(): LegacyAccessStatus
    {
        if ($this->status === LegacyAccessStatus::Approved && $this->access_expires_at !== null && $this->access_expires_at->isPast()) {
            return LegacyAccessStatus::Expired;
        }

        return $this->status;
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class, 'financial_profile_id');
    }

    /** @return BelongsTo<TrustedContact, $this> */
    public function trustedContact(): BelongsTo
    {
        return $this->belongsTo(TrustedContact::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
