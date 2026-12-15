<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\OutstandingQuantity;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ResumeDuePauses
{
    public function __construct(
        private ActivityLogger $activityLogger,
        private ObligationStatusMachine $statusMachine,
        private OutstandingBalance $outstandingBalance,
        private OutstandingQuantity $outstandingQuantity,
        private RecordWriteLock $writeLock,
    ) {}

    public function handle(): int
    {
        $count = 0;
        $timezones = FinancialProfile::query()->distinct()->orderBy('timezone')->pluck('timezone');
        foreach ($timezones as $timezone) {
            $today = today((string) $timezone)->toDateString();

            Obligation::query()
                ->where('status', ObligationStatus::Paused->value)
                ->whereNotNull('pause_until_on')
                ->where('pause_until_on', '<=', $today)
                ->whereHas('record.profile', fn (Builder $query): Builder => $query->where('timezone', (string) $timezone))
                ->eachById(function (Obligation $obligation) use (&$count, $today): void {
                    DB::transaction(function () use ($obligation, &$count, $today): void {
                        $locked = $this->writeLock->obligation($obligation);
                        $locked->loadMissing('record.profile', 'commitmentSubject');
                        if ($locked->status !== ObligationStatus::Paused
                            || $locked->pause_until_on === null
                            || $locked->pause_until_on->toDateString() > today($locked->record->profile->timezone)->toDateString()) {
                            return;
                        }

                        $next = $this->isSettled($locked) ? ObligationStatus::Settled : ObligationStatus::Open;
                        $locked->forceFill(['status' => $next, 'pause_until_on' => null])->save();
                        $this->activityLogger->record(
                            $locked->record->profile,
                            null,
                            $locked,
                            'obligation_status_changed',
                            before: ['status' => ObligationStatus::Paused->value, 'pause_until_on' => $today],
                            after: ['status' => $next->value, 'pause_until_on' => null],
                        );
                        $count++;
                    });
                });
        }

        return $count;
    }

    private function isSettled(Obligation $obligation): bool
    {
        return match ($obligation->subject_type) {
            SubjectType::Money => $this->statusMachine->isSettled($this->outstandingBalance->forObligation($obligation)),
            SubjectType::Quantity => bccomp(
                $this->outstandingQuantity->forObligation($obligation)['remaining'],
                '0',
                4,
            ) <= 0,
            SubjectType::Commitment => $obligation->commitmentSubject?->completed_at !== null,
        };
    }
}
