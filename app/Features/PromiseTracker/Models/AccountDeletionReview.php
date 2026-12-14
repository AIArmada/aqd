<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property list<string> $blockers
 * @property Carbon|null $reviewed_at
 */
final class AccountDeletionReview extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'account_deletion_reviews';

    #[\Override]
    protected $fillable = ['user_id', 'blockers', 'reviewed_at'];

    protected function casts(): array
    {
        return ['blockers' => 'array', 'reviewed_at' => 'datetime'];
    }
}
