<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise as CreatePromiseAction;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Obligations\ObligationTemplates;
use App\Features\PromiseTracker\Domain\Queries\PartySearch;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class Create extends Component
{
    public FinancialProfile $profile;

    public string $partyName = '';

    public string $purpose = '';

    public ?string $partyId = null;

    public string $direction = Direction::Payable->value;

    public SubjectType $subjectType = SubjectType::Money;

    public string $amount = '';

    public string $currency = '';

    public ?string $dueOn = null;

    public string $note = '';

    public RecordVisibility $visibility = RecordVisibility::Private;

    public string $quantityName = '';

    public string $quantityTotal = '';

    public string $quantityUnit = '';

    public bool $isFractionable = false;

    public string $doneCriteria = '';

    public string $template = '';

    public string $kind = ObligationKind::Fixed->value;

    public string $activationNote = '';

    public string $recurrenceFrequency = 'monthly';

    public string $recurrenceInterval = '1';

    public string $recurrenceDueAdjustment = 'none';

    public string $recurrenceAmount = '';

    public string $recurrenceStartOn = '';

    public string $recurrenceEndOn = '';

    #[Locked]
    public bool $draftLoaded = false;

    #[Locked]
    public ?string $draftRevision = null;

    #[Locked]
    public string $createSubmissionKey = '';

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        Gate::authorize('createObligation', $profile);

        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $this->draftRevision = $this->storedDraftRevision($user);
        $this->createSubmissionKey = (string) Str::uuid();

        /** @var array<string, string> $prefill */
        $prefill = session()->pull('promise-prefill.'.$user->getKey().'.'.$profile->getKey(), []);
        $this->partyName = $prefill['partyName'] ?? '';
        $this->partyId = $prefill['partyId'] ?? null;
        $this->purpose = $prefill['purpose'] ?? '';
        $direction = $prefill['direction'] ?? request()->query('direction');
        $this->direction = (is_string($direction) ? Direction::tryFrom($direction) : null)->value ?? $this->direction;
        $subject = $prefill['subjectType'] ?? request()->query('subjectType');
        $this->subjectType = (is_string($subject) ? SubjectType::tryFrom($subject) : null) ?? $this->subjectType;
        $this->amount = $prefill['amount'] ?? '';
        $requestedCurrency = $prefill['currency'] ?? (string) $profile->base_currency;
        $this->currency = Currency::isSupported($requestedCurrency) ? $requestedCurrency : (string) $profile->base_currency;
        $this->dueOn = filled($prefill['dueOn'] ?? null) ? $prefill['dueOn'] : null;
        $this->note = $prefill['note'] ?? '';
        $visibility = $prefill['visibility'] ?? request()->query('visibility');
        $this->visibility = (is_string($visibility) ? RecordVisibility::tryFrom($visibility) : null) ?? $this->visibility;
        $this->quantityName = $prefill['quantityName'] ?? '';
        $this->quantityTotal = $prefill['quantityTotal'] ?? '';
        $this->quantityUnit = $prefill['quantityUnit'] ?? '';
        $this->isFractionable = ($prefill['isFractionable'] ?? '') === '1';
        $this->doneCriteria = $prefill['doneCriteria'] ?? '';
    }

    public function updatedPartyName(): void
    {
        $this->partyId = null;
    }

    public function updatedTemplate(?string $value): void
    {
        $template = $value !== null && $value !== '' ? ObligationTemplates::find($value) : null;
        if ($template === null) {
            return;
        }
        $this->subjectType = $template['subject_type'];
        $this->kind = $template['kind']->value;
        if ($this->purpose === '') {
            $this->purpose = $template['purpose'];
        }
        if ($template['recurrence_frequency'] !== null) {
            $this->recurrenceFrequency = $template['recurrence_frequency']->value;
            $this->recurrenceInterval = (string) $template['recurrence_interval'];
        }
    }

    public function updatedVisibility(): void
    {
        $this->partyId = null;
    }

    public function selectParty(string $partyId): void
    {
        Gate::authorize('createObligation', $this->profile);

        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($partyId), 404);
        $party = $this->profile->parties()->inNamespace($this->visibility->partyOwnerId($user->getKey()))
            ->whereKey($partyId)
            ->where('status', PartyStatus::Active->value)
            ->firstOrFail();

        $this->partyName = $party->display_name;
        $this->partyId = $party->getKey();
    }

    public function selectDirection(string $direction): void
    {
        $selected = Direction::tryFrom($direction);
        abort_if($selected === null, 422);
        $this->direction = $selected->value;
    }

    public function selectSubjectType(string $subjectType): void
    {
        $selected = SubjectType::tryFrom($subjectType);
        abort_if($selected === null, 422);
        $this->subjectType = $selected;
    }

    public function save(CreatePromiseAction $createPromise): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        if ($this->draftLoaded && $this->draftRevision !== $this->storedDraftRevision($user)) {
            throw ValidationException::withMessages(['draft' => __('promises.draft_conflict')]);
        }

        $data = CreatePromiseData::fromInput($this->captureInput(), $this->currency);

        $record = $createPromise->handle($user, $this->profile, $data, $this->createSubmissionKey !== '' ? $this->createSubmissionKey : null);
        $this->createSubmissionKey = (string) Str::uuid();

        if ($this->draftLoaded) {
            session()->forget($this->draftKey($user));
        }

        session()->flash('promise-created', __('promises.promise_created'));
        $this->redirectRoute('promises.show', ['profile' => $this->profile, 'record' => $record], navigate: true);
    }

    public function saveDraft(): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $currentRevision = $this->storedDraftRevision($user);
        if ($currentRevision !== $this->draftRevision || ($currentRevision !== null && ! $this->draftLoaded)) {
            throw ValidationException::withMessages(['draft' => __('promises.draft_conflict')]);
        }

        $input = $this->captureInput();
        Validator::make($input, [
            'partyName' => ['nullable', 'string', 'max:255'],
            'partyId' => ['nullable', 'uuid'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'direction' => ['required', Rule::enum(Direction::class)],
            'subjectType' => ['required', Rule::enum(SubjectType::class)],
            'amount' => ['nullable', 'string', 'max:64'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'dueOn' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:4000'],
            'visibility' => ['required', Rule::enum(RecordVisibility::class)],
            'quantityName' => ['nullable', 'string', 'max:255'],
            'quantityTotal' => ['nullable', 'string', 'max:64'],
            'quantityUnit' => ['nullable', 'string', 'max:60'],
            'isFractionable' => ['required', 'boolean'],
            'doneCriteria' => ['nullable', 'string', 'max:4000'],
            'template' => ['nullable', 'string', Rule::in(ObligationTemplates::keys())],
            'kind' => ['nullable', Rule::enum(ObligationKind::class)],
            'activationNote' => ['nullable', 'string', 'max:4000'],
            'recurrenceFrequency' => ['nullable', 'string', 'max:20'],
            'recurrenceInterval' => ['nullable', 'string', 'max:4'],
            'recurrenceDueAdjustment' => ['nullable', Rule::enum(DueAdjustment::class)],
            'recurrenceAmount' => ['nullable', 'string', 'max:64'],
            'recurrenceStartOn' => ['nullable', 'date_format:Y-m-d'],
            'recurrenceEndOn' => ['nullable', 'date_format:Y-m-d'],
        ])->validate();

        $this->draftRevision = (string) Str::uuid();
        session()->put($this->draftKey($user), ['revision' => $this->draftRevision, 'input' => $input]);
        $this->draftLoaded = true;
        $this->resetValidation('draft');
        $this->dispatch('promise-draft-saved');
    }

    public function resumeDraft(): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        /** @var array{partyName: string, partyId: ?string, purpose: string, direction: string, subjectType: string, amount: string, currency: string, dueOn: ?string, note: string, visibility: string, quantityName: string, quantityTotal: string, quantityUnit: string, isFractionable: bool, doneCriteria: string, template?: string, kind?: string, activationNote?: string, recurrenceFrequency?: string, recurrenceInterval?: string, recurrenceAmount?: string, recurrenceStartOn?: string, recurrenceEndOn?: string}|null $draft */
        $draft = session()->get($this->draftKey($user).'.input');
        $this->draftRevision = $this->storedDraftRevision($user);
        if ($draft === null || $this->draftRevision === null) {
            $this->draftLoaded = false;
            $this->resetValidation('draft');

            return;
        }

        $this->partyName = $draft['partyName'];
        $this->purpose = $draft['purpose'];
        $this->direction = $draft['direction'];
        $this->subjectType = SubjectType::from($draft['subjectType']);
        $this->amount = $draft['amount'];
        $this->currency = $draft['currency'];
        $this->dueOn = $draft['dueOn'];
        $this->note = $draft['note'];
        $this->visibility = RecordVisibility::from($draft['visibility']);
        $this->quantityName = $draft['quantityName'];
        $this->quantityTotal = $draft['quantityTotal'];
        $this->quantityUnit = $draft['quantityUnit'];
        $this->isFractionable = $draft['isFractionable'];
        $this->doneCriteria = $draft['doneCriteria'];
        $this->template = $draft['template'] ?? '';
        $this->kind = $draft['kind'] ?? ObligationKind::Fixed->value;
        $this->activationNote = $draft['activationNote'] ?? '';
        $this->recurrenceFrequency = $draft['recurrenceFrequency'] ?? 'monthly';
        $this->recurrenceInterval = $draft['recurrenceInterval'] ?? '1';
        $this->recurrenceAmount = $draft['recurrenceAmount'] ?? '';
        $this->recurrenceStartOn = $draft['recurrenceStartOn'] ?? '';
        $this->recurrenceEndOn = $draft['recurrenceEndOn'] ?? '';
        $this->partyId = null;

        if ($draft['partyId'] !== null) {
            $party = $this->profile->parties()->inNamespace($this->visibility->partyOwnerId($user->getKey()))
                ->whereKey($draft['partyId'])
                ->where('status', PartyStatus::Active->value)
                ->first();

            if ($party !== null) {
                $this->partyName = $party->display_name;
                $this->partyId = $party->getKey();
            }
        }

        $this->draftLoaded = true;
        $this->resetValidation();
        $this->dispatch('promise-draft-saved');
    }

    public function discardDraft(): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        if ($this->draftRevision !== $this->storedDraftRevision($user)) {
            throw ValidationException::withMessages(['draft' => __('promises.draft_conflict')]);
        }

        session()->forget($this->draftKey($user));
        $this->draftRevision = null;
        $this->draftLoaded = false;
        $this->resetValidation('draft');
    }

    private function draftKey(User $user): string
    {
        return 'promise-draft.'.$user->getKey().'.'.$this->profile->getKey();
    }

    private function storedDraftRevision(User $user): ?string
    {
        $revision = session()->get($this->draftKey($user).'.revision');

        return is_string($revision) ? $revision : null;
    }

    /** @return array<string, string|bool|null> */
    private function captureInput(): array
    {
        $isMoney = $this->subjectType === SubjectType::Money;
        $kind = ObligationKind::tryFrom($this->kind);
        $isRecurring = $isMoney && $kind === ObligationKind::Recurring;

        return [
            'partyName' => $this->partyName,
            'purpose' => $this->purpose,
            'partyId' => $this->partyId,
            'direction' => $this->direction,
            'subjectType' => $this->subjectType->value,
            'amount' => $this->amount,
            'dueOn' => $this->dueOn,
            'note' => $this->note,
            'visibility' => $this->visibility->value,
            'quantityName' => $this->quantityName,
            'quantityTotal' => $this->quantityTotal,
            'quantityUnit' => $this->quantityUnit,
            'isFractionable' => $this->isFractionable,
            'doneCriteria' => $this->doneCriteria,
            'currency' => $this->currency,
            'template' => $this->template !== '' ? $this->template : null,
            'kind' => $isMoney ? $this->kind : null,
            'activationNote' => $isMoney && $kind !== null && $kind->requiresActivation() ? ($this->activationNote !== '' ? $this->activationNote : null) : null,
            'recurrenceFrequency' => $isRecurring ? $this->recurrenceFrequency : null,
            'recurrenceInterval' => $isRecurring ? $this->recurrenceInterval : null,
            'recurrenceDueAdjustment' => $isRecurring ? $this->recurrenceDueAdjustment : null,
            'recurrenceAmount' => $isRecurring ? ($this->recurrenceAmount !== '' ? $this->recurrenceAmount : null) : null,
            'recurrenceStartOn' => $isRecurring ? ($this->recurrenceStartOn !== '' ? $this->recurrenceStartOn : null) : null,
            'recurrenceEndOn' => $isRecurring ? ($this->recurrenceEndOn !== '' ? $this->recurrenceEndOn : null) : null,
        ];
    }

    public function render(PartySearch $partySearch): View
    {
        Gate::authorize('createObligation', $this->profile);

        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $partyMatches = $this->partyId === null
            ? $partySearch->forProfile($this->profile, $this->partyName, $this->visibility->partyOwnerId($user->getKey()))
            : new Collection;

        $hasDraft = $this->storedDraftRevision($user) !== null;

        return view('livewire.promises.create', compact('partyMatches', 'hasDraft'))
            ->layout('layouts.app', ['title' => __('promises.create_title')]);
    }
}
