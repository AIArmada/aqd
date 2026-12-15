<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Reminders;

use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;
use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Domain\Communication\QuietHours;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ReminderDue;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

final readonly class SendDueReminders
{
    public function __construct(private readonly MoneyBalanceQuery $moneyBalanceQuery, private readonly RecordWriteLock $writeLock, private readonly SetNotificationPreference $preferences) {}

    public function handle(): int
    {
        $moneyBalanceQuery = $this->moneyBalanceQuery;
        $count = 0;
        $this->dismissInactiveReminders();

        $timezones = FinancialProfile::query()->distinct()->orderBy('timezone')->pluck('timezone');
        foreach ($timezones as $timezone) {
            $today = Carbon::now((string) $timezone)->toDateString();

            Reminder::query()
                ->whereIn('status', [ReminderStatus::Pending->value, ReminderStatus::Snoozed->value])
                ->whereRaw('COALESCE(snoozed_until, remind_on) <= ?', [$today])
                ->whereHas('obligation.record.profile', function (Builder $query) use ($timezone): void {
                    $query->where('timezone', $timezone);
                })
                ->whereHas('obligation', fn (Builder $query): Builder => $query->where('status', ObligationStatus::Open->value))
                ->eachById(function (Reminder $reminder) use (&$count, $moneyBalanceQuery): void {
                    DB::transaction(function () use ($reminder, &$count, $moneyBalanceQuery): void {
                        $locked = $this->lockReminder($reminder);
                        if ($locked === null || ! in_array($locked->status, [ReminderStatus::Pending, ReminderStatus::Snoozed], true)) {
                            return;
                        }

                        $locked->loadMissing(['obligation.record.profile.members']);
                        $obligation = $locked->obligation;
                        $record = $obligation->record;
                        $profile = $record->profile;
                        if ($profile->is_archived || $record->is_archived || $obligation->status !== ObligationStatus::Open
                            || ($locked->snoozed_until ?? $locked->remind_on)->toDateString() > today($profile->timezone)->toDateString()) {
                            return;
                        }

                        if ($record->visibility === RecordVisibility::Private
                            && $record->created_by !== $profile->owner_user_id
                            && ! $profile->members->contains(fn (ProfileMember $member): bool => $member->user_id === $record->created_by
                                && $member->accepted_at !== null
                                && $member->revoked_at === null
                                && in_array($member->role, [MemberRole::Owner, MemberRole::Editor], true))) {
                            return;
                        }

                        $recipients = $this->recipients($locked, $profile, $record);
                        $channel = $locked->channel === ReminderChannel::Mail ? NotificationChannel::Email : NotificationChannel::InApp;
                        $now = Carbon::now((string) $profile->timezone)->toImmutable();
                        $quietRecipients = $recipients->filter(fn (User $recipient): bool => $this->preferences->isQuietNow($recipient, NotificationType::ReminderDue, $channel, $now));
                        $sendTo = $recipients->reject(fn (User $recipient): bool => $quietRecipients->contains('id', $recipient->getKey()));

                        if ($quietRecipients->isNotEmpty() && $sendTo->isEmpty()) {
                            // Every eligible recipient is in quiet hours: defer
                            // instead of consuming the reminder silently.
                            $deferUntil = $quietRecipients
                                ->map(function (User $recipient) use ($channel, $now): ?CarbonImmutable {
                                    $window = $this->preferences->quietWindowFor($recipient, NotificationType::ReminderDue, $channel);

                                    return $window === null ? null : QuietHours::endsAt($window['start'], $window['end'], $now);
                                })
                                ->filter()
                                ->sort()
                                ->last();
                            if ($deferUntil !== null) {
                                $locked->forceFill(['status' => ReminderStatus::Snoozed, 'snoozed_until' => $deferUntil->toDateString()])->save();

                                return;
                            }
                        }

                        if ($sendTo->isNotEmpty()) {
                            Notification::send($sendTo, new ReminderDue(
                                $this->payload($locked, $moneyBalanceQuery),
                                $locked->channel,
                            ));
                            $count += $sendTo->count();
                        }

                        $locked->forceFill(['status' => ReminderStatus::Sent])->save();
                    });
                });
        }

        return $count;
    }

    private function lockReminder(Reminder $reminder): ?Reminder
    {
        $obligation = Obligation::query()->whereKey($reminder->obligation_id)->first();
        if ($obligation === null) {
            return null;
        }

        $lockedObligation = $this->writeLock->findObligation($obligation);
        if ($lockedObligation === null) {
            return null;
        }

        $locked = Reminder::query()->whereKey($reminder->getKey())->where('obligation_id', $lockedObligation->getKey())->lockForUpdate()->first();
        $locked?->setRelation('obligation', $lockedObligation);

        return $locked;
    }

    /** @return Collection<int, User> */
    private function recipients(Reminder $reminder, FinancialProfile $profile, Record $record): Collection
    {
        $recipientIds = collect([$profile->owner_user_id]);
        $writableMembers = $profile->members->filter(fn (ProfileMember $member): bool => $member->accepted_at !== null
            && $member->revoked_at === null
            && in_array($member->role, [MemberRole::Owner, MemberRole::Editor], true));
        $recipientIds = $recipientIds->merge($writableMembers->pluck('user_id'));

        $creatorIsWritableMember = $profile->owner_user_id === $reminder->created_by
            || $writableMembers->contains(fn (ProfileMember $member): bool => $member->user_id === $reminder->created_by);
        if ($creatorIsWritableMember) {
            $recipientIds->push($reminder->created_by);
        }

        return User::query()
            ->whereIn('id', $recipientIds->unique()->values())
            ->whereDoesntHave('notificationPreferences', function (Builder $query) use ($reminder): void {
                $channel = $reminder->channel === ReminderChannel::Mail ? NotificationChannel::Email : NotificationChannel::InApp;
                $query->where('category', NotificationType::ReminderDue->value)
                    ->where('channel', $channel->value)
                    ->where('is_enabled', false);
            })
            ->get()
            ->filter(fn (User $recipient): bool => Gate::forUser($recipient)->allows('view', $record))
            ->values();
    }

    private function dismissInactiveReminders(): void
    {
        Reminder::query()
            ->whereIn('status', [ReminderStatus::Pending->value, ReminderStatus::Snoozed->value])
            ->whereHas('obligation', fn (Builder $query): Builder => $query->whereIn('status', [
                ObligationStatus::Settled->value,
                ObligationStatus::Paused->value,
                ObligationStatus::Disputed->value,
            ]))
            ->eachById(function (Reminder $reminder): void {
                DB::transaction(function () use ($reminder): void {
                    $locked = $this->lockReminder($reminder);
                    if ($locked === null || ! in_array($locked->status, [ReminderStatus::Pending, ReminderStatus::Snoozed], true)) {
                        return;
                    }

                    $locked->loadMissing('obligation');
                    if (in_array($locked->obligation->status, [ObligationStatus::Settled, ObligationStatus::Paused, ObligationStatus::Disputed], true)) {
                        $locked->forceFill(['status' => ReminderStatus::Dismissed])->save();
                    }
                });
            });
    }

    /** @return array<string, mixed> */
    private function payload(Reminder $reminder, MoneyBalanceQuery $moneyBalanceQuery): array
    {
        $obligation = $reminder->obligation;
        $record = $obligation->record;
        $positionsSnapshot = [];

        foreach ($moneyBalanceQuery->forObligation($obligation) as $currency => $amount) {
            if ($amount !== 0) {
                $positionsSnapshot[$currency] = [
                    'amount_minor' => abs($amount),
                    'direction' => $obligation->direction->forBalance($amount)->value,
                ];
            }
        }

        $hasInstalments = $obligation->instalments()->exists();
        $nextInstalmentDate = $hasInstalments
            ? $obligation->instalments()
                ->whereColumn('paid_minor', '<', 'amount_minor')
                ->orderBy('sequence')
                ->value('due_on')
            : null;

        return [
            'reminder_id' => $reminder->getKey(),
            'profile_id' => $record->profile->getKey(),
            'profile_name' => $record->profile->name,
            'record_id' => $record->getKey(),
            'title' => $record->title,
            'positions_snapshot' => $positionsSnapshot,
            'direction_snapshot' => $obligation->subject_type === SubjectType::Money ? null : $obligation->direction->value,
            'due_on_snapshot' => $hasInstalments ? $nextInstalmentDate : $obligation->due_on?->toDateString(),
            'action_url' => route('promises.show', ['profile' => $record->profile, 'record' => $record]),
        ];
    }
}
