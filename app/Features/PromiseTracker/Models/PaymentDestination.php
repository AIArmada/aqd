<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\PaymentDestinationKind;
use Database\Factories\PaymentDestinationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property PaymentDestinationKind $kind
 * @property string $details_encrypted
 * @property string|null $attested_by
 * @property-read Party $party
 */
final class PaymentDestination extends Model
{
    #[\Override]
    protected $table = 'payment_destinations';

    /** @use HasFactory<PaymentDestinationFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['party_id', 'kind', 'label', 'details_encrypted', 'attested_by', 'attested_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'kind' => PaymentDestinationKind::class,
            'details_encrypted' => 'encrypted',
            'attested_at' => 'datetime',
        ];
    }

    public function isAttested(): bool
    {
        return $this->attested_by !== null && $this->attested_at !== null;
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<User, $this> */
    public function attester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
