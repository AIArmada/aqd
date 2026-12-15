<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use Database\Factories\ObligationShareFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $obligation_id
 * @property string $party_id
 * @property int $share_bps
 * @property ShareMode $mode
 * @property int|null $fixed_minor
 * @property int|null $baseline_minor
 * @property-read Obligation $obligation
 * @property-read Party $party
 */
final class ObligationShare extends Model
{
    #[\Override]
    protected $table = 'obligation_shares';

    /** @use HasFactory<ObligationShareFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['obligation_id', 'party_id', 'share_bps', 'mode', 'fixed_minor', 'baseline_minor'];

    protected function casts(): array
    {
        return ['share_bps' => 'integer', 'mode' => ShareMode::class, 'fixed_minor' => 'integer', 'baseline_minor' => 'integer'];
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
