<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bounded scheduled materialization of due recurrence occurrences.
 *
 * Each eligible recurring parent is processed in its profile timezone with
 * its own transaction, parents in id order. A parent that fails rolls back
 * alone and is counted as skipped, so one tenant can never block or corrupt
 * another; a later run retries it because generated sequences are only
 * advanced inside the parent transaction.
 */
final readonly class MaterializeDueOccurrences
{
    public function __construct(private GenerateOccurrences $generateOccurrences) {}

    /** @return array{generated: int, skipped: int, parents: int} */
    public function handle(): array
    {
        $generated = 0;
        $skipped = 0;
        $parents = 0;

        $timezones = FinancialProfile::query()
            ->where('is_archived', false)
            ->distinct()
            ->orderBy('timezone')
            ->pluck('timezone');

        foreach ($timezones as $timezone) {
            $today = CarbonImmutable::today((string) $timezone)->toDateString();

            Obligation::query()
                ->where('kind', ObligationKind::Recurring->value)
                ->where('status', ObligationStatus::Open->value)
                ->where('subject_type', SubjectType::Money->value)
                ->whereHas('record', fn (Builder $query): Builder => $query
                    ->where('is_archived', false)
                    ->whereHas('profile', fn (Builder $profile): Builder => $profile
                        ->where('is_archived', false)
                        ->where('timezone', (string) $timezone)))
                ->whereHas('recurrence', fn (Builder $query): Builder => $query->where('start_on', '<=', $today))
                ->orderBy('id')
                ->eachById(function (Obligation $parent) use (&$generated, &$skipped, &$parents): void {
                    try {
                        $created = $this->generateOccurrences->handleSystem($parent);
                        $generated += count($created);
                        $parents++;
                    } catch (Throwable $exception) {
                        $skipped++;
                        Log::notice('Scheduled recurrence materialization skipped a promise.', [
                            'obligation_id' => (string) $parent->getKey(),
                            'record_id' => (string) $parent->record_id,
                            'reason' => $exception::class,
                            'message' => $exception->getMessage(),
                        ]);
                    }
                });
        }

        return ['generated' => $generated, 'skipped' => $skipped, 'parents' => $parents];
    }
}
