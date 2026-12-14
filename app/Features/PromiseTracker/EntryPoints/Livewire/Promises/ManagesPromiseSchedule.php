<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\ScheduleReminderData;
use App\Features\PromiseTracker\Actions\Data\SnoozeReminderData;
use App\Features\PromiseTracker\Actions\Money\GenerateInstalmentSchedule;
use App\Features\PromiseTracker\Actions\Money\RegenerateInstalments;
use App\Features\PromiseTracker\Actions\Reminders\DismissReminder;
use App\Features\PromiseTracker\Actions\Reminders\ScheduleReminder;
use App\Features\PromiseTracker\Actions\Reminders\SnoozeReminder;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

trait ManagesPromiseSchedule
{
    public string $reminderDate = '';

    public int $instalmentCount = 3;

    public string $instalmentFrequency = 'monthly';

    public ?string $instalmentFirstDueOn = null;

    public string $instalmentPayDayOfMonth = '';

    public string $reminderChannel = 'database';

    public function scheduleReminder(ScheduleReminder $scheduleReminder): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $scheduleReminder->handle($user, $this->selectedObligation(), ScheduleReminderData::fromInput([
            'remindOn' => $this->reminderDate,
            'channel' => $this->reminderChannel,
        ]));
        $this->record->refresh();
    }

    public function generateInstalments(GenerateInstalmentSchedule $generateInstalmentSchedule): void
    {
        $generateInstalmentSchedule->handle($this->user(), $this->moneyObligation(), $this->instalmentScheduleData());
        $this->record->refresh();
    }

    public function regenerateInstalments(RegenerateInstalments $regenerateInstalments): void
    {
        $regenerateInstalments->handle($this->user(), $this->moneyObligation(), $this->instalmentScheduleData());
        $this->record->refresh();
    }

    public function dismissReminder(string $reminderId, DismissReminder $dismissReminder): void
    {
        abort_unless(Str::isUuid($reminderId), 404);
        $reminder = $this->selectedObligation()->reminders()->whereKey($reminderId)->firstOrFail();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $dismissReminder->handle($user, $reminder);
        $this->record->refresh();
    }

    public function snoozeReminder(string $reminderId, SnoozeReminder $snoozeReminder): void
    {
        abort_unless(Str::isUuid($reminderId), 404);
        $reminder = $this->selectedObligation()->reminders()->whereKey($reminderId)->firstOrFail();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $snoozeReminder->handle($user, $reminder, SnoozeReminderData::fromInput(['until' => $this->reminderDate]));
        $this->record->refresh();
    }

    private function instalmentScheduleData(): GenerateInstalmentScheduleData
    {
        return GenerateInstalmentScheduleData::fromInput([
            'count' => $this->instalmentCount,
            'frequency' => $this->instalmentFrequency,
            'firstDueOn' => $this->instalmentFirstDueOn,
            'payDayOfMonth' => $this->instalmentPayDayOfMonth,
        ]);
    }
}
