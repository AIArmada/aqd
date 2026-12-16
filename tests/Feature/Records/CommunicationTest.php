<?php

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\ScheduleReminderData;
use App\Features\Aqd\Actions\Data\UpdateRecordDetailsData;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Actions\Records\UpdateRecordDetails;
use App\Features\Aqd\Actions\Reminders\ScheduleReminder;
use App\Features\Aqd\Domain\Communication\MessageTemplates;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use App\Features\Aqd\Domain\Enums\ReminderChannel;
use App\Features\Aqd\EntryPoints\Livewire\Records\Show as RecordShow;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\ObligationShare;
use App\Features\Aqd\Models\PartyContact;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\Reminder;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Notifications\ReminderDue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

/** @return array{0: FinancialProfile, 1: Record, 2: Obligation} */
function communicationRecord(User $user, string $purpose = 'Travel costs', Direction $direction = Direction::Payable): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Aminah',
        'purpose' => $purpose,
        'direction' => $direction->value,
        'amount' => '125.50',
        'dueOn' => today()->addDays(4)->toDateString(),
    ], 'MYR'));

    return [$profile, $record, $record->obligations->firstOrFail()];
}

test('message templates render placeholders in English and Bahasa Melayu', function () {
    $user = User::factory()->create();
    [, $record, $obligation] = communicationRecord($user);
    $templates = app(MessageTemplates::class);

    $english = $templates->preview('en', 'gentle_reminder', $record, $obligation, 'https://example.test/share');
    $malay = $templates->preview('ms', 'balance_update', $record, $obligation);

    expect($english['selected'])->toBe('balance_update')
        ->and($english['message'])->toContain('Aminah', 'Travel costs', 'I owe you RM125.50')
        ->and($english['message'])->not->toContain('https://example.test/share')
        ->and($english['templates'])->not->toContain('gentle_reminder', 'firm_reminder', 'receipt_thanks', 'forgiveness_notice')
        ->and($malay['message'])->toContain('Aminah', 'Travel costs', 'RM125.50', 'menyemak butiran ini bersama')
        ->and($malay['templates'])->not->toContain('hardship_request');
});

test('WhatsApp link normalizes Malaysian local numbers and is hidden without a phone contact', function () {
    $user = User::factory()->create();
    [$profile, $record] = communicationRecord($user);
    $party = $record->counterparties()->firstOrFail();
    PartyContact::factory()->create([
        'party_id' => $party->getKey(),
        'created_by' => $user->getKey(),
        'label' => 'mobile',
        'value' => '012-345 6789',
        'is_primary' => true,
    ]);

    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee('https://wa.me/60123456789?text=', false)
        ->set('messageTemplate', 'hardship_request')
        ->assertSet('messageTemplate', 'balance_update');

    $party->contacts()->firstOrFail()->forceFill(['label' => 'email', 'value' => 'aminah@example.test'])->save();
    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertDontSee('https://wa.me/', false)
        ->assertSee('Copy message');

    $profile->forceFill(['base_currency' => 'USD', 'country_code' => 'MY'])->save();
    $party->contacts()->firstOrFail()->forceFill(['label' => 'mobile', 'value' => '012-345 6789'])->save();
    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee('https://wa.me/60123456789?text=', false);

    $profile->forceFill(['country_code' => 'US'])->save();
    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertDontSee('https://wa.me/', false);

    $party->contacts()->firstOrFail()->forceFill(['value' => '+1 415 555 0100'])->save();
    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee('https://wa.me/14155550100?text=', false);
});

test('mail reminders use the mail channel and include record details and the action link', function () {
    $user = User::factory()->create();
    [$profile, $record, $obligation] = communicationRecord($user);
    $reminder = app(ScheduleReminder::class)->handle($user, $obligation, ScheduleReminderData::fromInput([
        'remindOn' => today()->toDateString(),
        'channel' => ReminderChannel::Mail->value,
    ]));
    $notification = new ReminderDue([
        'title' => $record->title,
        'amount_snapshot' => ['MYR' => 12550],
        'due_on_snapshot' => $obligation->due_on->toDateString(),
        'action_url' => route('records.show', ['profile' => $profile, 'record' => $record]),
    ], $reminder->channel);
    $mail = $notification->toMail($user);

    expect($notification->via($user))->toBe(['mail'])
        ->and($mail->subject)->toBe(__('app.reminder_email_subject'))
        ->and($mail->introLines)->toBe([__('app.reminder_email_body')])
        ->and($mail->actionUrl)->toBe(route('home'));

    Notification::fake();
    expect(Artisan::call('reminders:send-due'))->toBe(0);
    Notification::assertSentTo($user, ReminderDue::class, static fn (ReminderDue $sentNotification, array $channels): bool => $channels === ['mail'] && $sentNotification->payload['title'] === $record->title);
    expect(Reminder::query()->whereKey($reminder->getKey())->firstOrFail()->status->value)->toBe('sent');
});

test('due date stays editable after confirmed money movements and records activity', function () {
    $user = User::factory()->create();
    [$profile, $record, $obligation] = communicationRecord($user);
    $movement = $obligation->moneyMovements()->firstOrFail();
    $originalAmount = $movement->amount_minor;
    $newDue = today()->addDays(20)->toDateString();

    app(UpdateRecordDetails::class)->handle($user, $record, UpdateRecordDetailsData::fromInput([
        'recordId' => $record->getKey(),
        'obligationId' => $obligation->getKey(),
        'title' => 'Travel costs revised',
        'dueOn' => $newDue,
    ]));

    expect($record->fresh()->title)->toBe('Travel costs revised')
        ->and($obligation->fresh()->due_on->toDateString())->toBe($newDue)
        ->and($movement->fresh()->amount_minor)->toBe($originalAmount);
    $this->assertDatabaseHas('activity_entries', [
        'subject_id' => $record->getKey(),
        'action' => 'record_details_updated',
    ]);
});

test('messages reflect actual confirmed receipt and forgiveness rather than outstanding balance', function () {
    $user = User::factory()->create();
    [, $record, $obligation] = communicationRecord($user, direction: Direction::Receivable);
    MoneyMovement::factory()->for($obligation)->create([
        'entry' => MoneyEntry::Collection,
        'recorded_by' => $user->getKey(),
        'amount_minor' => 2500,
    ]);
    MoneyMovement::factory()->for($obligation)->create([
        'entry' => MoneyEntry::Forgiveness,
        'recorded_by' => $user->getKey(),
        'amount_minor' => 500,
    ]);
    MoneyMovement::factory()->for($obligation)->create([
        'entry' => MoneyEntry::Collection,
        'recorded_by' => $user->getKey(),
        'amount_minor' => 9999,
        'status' => MovementStatus::Voided,
        'void_reason' => 'Incorrect entry',
    ]);

    $templates = app(MessageTemplates::class);
    $receipt = $templates->preview('en', 'receipt_thanks', $record, $obligation);
    $forgiveness = $templates->preview('en', 'forgiveness_notice', $record, $obligation);
    $reminder = $templates->preview('en', 'firm_reminder', $record, $obligation);
    expect($receipt['message'])->toContain('recorded receiving RM25.00')
        ->and($receipt['message'])->not->toContain('RM99.99')
        ->and($forgiveness['message'])->toContain('forgiveness entry of RM5.00')
        ->and($reminder['selected'])->toBe('balance_update')
        ->and($reminder['message'])->toContain('you owe me RM95.50')
        ->and($reminder['templates'])->toContain('gentle_reminder')
        ->and($reminder['templates'])->not->toContain('hardship_request', 'firm_reminder');
});

test('direct messages cannot misattribute a split obligation or a different record', function () {
    $user = User::factory()->create();
    [$profile, $record, $obligation] = communicationRecord($user);
    [, $otherRecord] = communicationRecord($user, 'Other record');
    $templates = app(MessageTemplates::class);
    expect($templates->preview('en', 'balance_update', $otherRecord, $obligation)['templates'])->toBe([]);

    ObligationShare::factory()->for($obligation)->create([
        'party_id' => $record->counterparties()->firstOrFail()->getKey(),
    ]);
    expect($templates->preview('en', 'balance_update', $record, $obligation->fresh())['templates'])->toBe([]);
    Livewire::actingAs($user)->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee(__('templates.unavailable'))
        ->assertDontSee('Copy message');
});

test('the composer only offers a share invitation for a live link created in the current detail session', function () {
    $user = User::factory()->create();
    [$profile, $record] = communicationRecord($user);
    $component = Livewire::actingAs($user)->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->assertDontSee(__('templates.labels.share_invite'))
        ->call('createShare')
        ->assertSee(__('templates.labels.share_invite'))
        ->set('messageTemplate', 'share_invite');
    $share = $record->shares()->firstOrFail();

    $component->call('revokeShare', $share->getKey())
        ->assertSet('shareUrl', '')
        ->assertSet('messageTemplate', 'balance_update')
        ->assertDontSee(__('templates.labels.share_invite'));
});
