<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use Database\Factories\ObligationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property Direction $direction
 * @property ObligationStatus $status
 * @property ClosureReason|null $closure_reason
 * @property SubjectType $subject_type
 * @property ObligationKind $kind
 * @property Carbon|null $due_on
 * @property Carbon|null $activated_at
 * @property Carbon|null $pause_until_on
 * @property-read Collection<int, MoneyMovement> $moneyMovements
 * @property-read Collection<int, QuantityReturn> $quantityReturns
 * @property-read Collection<int, Attachment> $attachments
 * @property-read Collection<int, Reminder> $reminders
 * @property-read Collection<int, Instalment> $instalments
 * @property-read Collection<int, ObligationShare> $shares
 * @property-read Record $record
 */
final class Obligation extends Model
{
    #[\Override]
    protected $table = 'obligations';

    /** @use HasFactory<ObligationFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['record_id', 'direction', 'title', 'status', 'closure_reason', 'due_on', 'subject_type', 'kind', 'activated_at', 'activation_note', 'parent_obligation_id', 'occurrence_sequence', 'pause_until_on'];

    protected function casts(): array
    {
        return [
            'direction' => Direction::class,
            'status' => ObligationStatus::class,
            'closure_reason' => ClosureReason::class,
            'subject_type' => SubjectType::class,
            'kind' => ObligationKind::class,
            'due_on' => 'date',
            'pause_until_on' => 'date',
            'activated_at' => 'datetime',
            'occurrence_sequence' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return ! $this->kind->requiresActivation() || $this->activated_at !== null;
    }

    /**
     * @param  Builder<Obligation>  $query
     * @return Builder<Obligation>
     */
    public function scopeActiveKind(Builder $query): Builder
    {
        return $query->where(function (Builder $nested): void {
            $nested->where('kind', ObligationKind::Fixed->value)
                ->orWhere(function (Builder $activated): void {
                    $activated->whereIn('kind', [ObligationKind::Conditional->value, ObligationKind::Contingent->value])
                        ->whereNotNull('activated_at');
                });
        });
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return HasOne<MoneySubject, $this> */
    public function moneySubject(): HasOne
    {
        return $this->hasOne(MoneySubject::class);
    }

    public function requireMoneySubject(): MoneySubject
    {
        $subject = $this->moneySubject;
        if (! $subject instanceof MoneySubject) {
            throw new \LogicException('The monetary obligation has no money subject.');
        }

        return $subject;
    }

    /** @return HasOne<QuantitySubject, $this> */
    public function quantitySubject(): HasOne
    {
        return $this->hasOne(QuantitySubject::class);
    }

    /** @return HasOne<CommitmentSubject, $this> */
    public function commitmentSubject(): HasOne
    {
        return $this->hasOne(CommitmentSubject::class);
    }

    /** @return HasMany<MoneyMovement, $this> */
    public function moneyMovements(): HasMany
    {
        return $this->hasMany(MoneyMovement::class)->orderByDesc('occurred_on')->orderByDesc('created_at');
    }

    /** @return HasMany<QuantityReturn, $this> */
    public function quantityReturns(): HasMany
    {
        return $this->hasMany(QuantityReturn::class);
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** @return HasMany<Reminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class);
    }

    /** @return HasMany<Instalment, $this> */
    public function instalments(): HasMany
    {
        return $this->hasMany(Instalment::class)->orderBy('sequence');
    }

    /** @return HasMany<ObligationShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(ObligationShare::class)->orderBy('party_id');
    }

    /** @return HasOne<ObligationChargeTerm, $this> */
    public function chargeTerms(): HasOne
    {
        return $this->hasOne(ObligationChargeTerm::class);
    }

    /** @return BelongsTo<Obligation, $this> */
    public function parentObligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class, 'parent_obligation_id');
    }

    /** @return HasMany<Obligation, $this> */
    public function occurrences(): HasMany
    {
        return $this->hasMany(Obligation::class, 'parent_obligation_id')->orderBy('occurrence_sequence');
    }

    /** @return HasOne<ObligationRecurrence, $this> */
    public function recurrence(): HasOne
    {
        return $this->hasOne(ObligationRecurrence::class);
    }
}
