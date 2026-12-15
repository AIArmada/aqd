<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $key
 * @property string $action
 * @property string $request_hash
 * @property array<string, mixed>|null $result
 * @property-read FinancialProfile $profile
 * @property-read User $user
 */
final class SubmissionKey extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'submission_keys';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $fillable = ['key', 'profile_id', 'user_id', 'action', 'request_hash', 'result'];

    protected function casts(): array
    {
        return ['result' => 'array'];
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
