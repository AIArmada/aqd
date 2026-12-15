<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Parties;

use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Parties\AddPartyContact;
use App\Features\PromiseTracker\Actions\Parties\AddPartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\AddPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\ArchiveParty;
use App\Features\PromiseTracker\Actions\Parties\AttestPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyContactData;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyRelationshipData;
use App\Features\PromiseTracker\Actions\Parties\Data\PaymentDestinationData;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyContact;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\RemovePaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\RestoreParty;
use App\Features\PromiseTracker\Actions\Parties\RevealPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\SavePartyPrivateNote;
use App\Features\PromiseTracker\Actions\Parties\SetPrimaryContact;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRelationshipKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\PaymentDestinationKind;
use App\Features\PromiseTracker\Domain\Enums\RecordArchiveFilter;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Presenters\PaymentDestinationPresenter;
use App\Features\PromiseTracker\Domain\Queries\OffsetSuggestions;
use App\Features\PromiseTracker\Domain\Queries\PartyExposure;
use App\Features\PromiseTracker\Domain\Queries\PartyRecordHistory;
use App\Features\PromiseTracker\Domain\Queries\PartySearch;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

final class Show extends Component
{
    use WithPagination;

    public FinancialProfile $profile;

    public Party $party;

    #[Locked]
    public string $noteOwnerId;

    public string $privateNote = '';

    public bool $privateNoteSaved = false;

    public string $recordSearch = '';

    public string $recordFilter = RecordArchiveFilter::Active->value;

    public bool $showContactForm = false;

    public string $contactLabel = '';

    public string $contactValue = '';

    public bool $contactIsPrimary = false;

    public bool $showDestinationForm = false;

    public string $destinationKind = PaymentDestinationKind::BankAccount->value;

    public string $destinationLabel = '';

    public string $destinationDetails = '';

    public bool $showRelationshipForm = false;

    public string $relationshipSearch = '';

    public ?string $relationshipPartyId = null;

    public string $relationshipKind = PartyRelationshipKind::AssistantOf->value;

    /** @var array<string, string> */
    public array $offsetAmounts = [];

    /** @var array<string, bool> */
    public array $offsetAgreementAttestations = [];

    /** @var array<string, string> */
    public array $offsetSubmissionKeys = [];

    private ?string $revealedDestinationId = null;

    private ?string $revealedDestinationValue = null;

    public function mount(FinancialProfile $profile, Party $party): void
    {
        $this->profile = $profile;
        $this->party = $party;
        $this->noteOwnerId = (string) $this->user()->getKey();
        $this->authorizeRead();
        $this->privateNote = PartyPrivateNote::query()->where('party_id', $party->getKey())->where('user_id', $this->noteOwnerId)->first()->note ?? '';
    }

    public function updatedPrivateNote(): void
    {
        $this->privateNoteSaved = false;
    }

    public function savePrivateNote(SavePartyPrivateNote $save): void
    {
        $this->authorizeRead();
        $save->handle($this->user(), $this->party, $this->privateNote);
        $this->privateNote = trim($this->privateNote);
        $this->resetValidation('privateNote');
        $this->privateNoteSaved = true;
    }

    public function updatedRecordSearch(): void
    {
        $this->resetPage('recordsPage');
    }

    public function updatedRecordFilter(): void
    {
        $this->resetPage('recordsPage');
    }

    public function archive(ArchiveParty $archiveParty): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->party = $archiveParty->handle($user, $this->party);
    }

    public function restore(RestoreParty $restoreParty): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->party = $restoreParty->handle($user, $this->party);
    }

    public function updatedRelationshipSearch(): void
    {
        $this->relationshipPartyId = null;
    }

    public function selectRelationshipParty(string $partyId): void
    {
        Gate::authorize('manageRelationships', $this->party);
        $party = $this->profile->parties()->inNamespace($this->party->private_owner_id)
            ->whereKey($partyId)
            ->where('status', PartyStatus::Active->value)
            ->where('id', '<>', $this->party->getKey())
            ->firstOrFail();

        $this->relationshipSearch = $party->display_name;
        $this->relationshipPartyId = $party->getKey();
    }

    public function addContact(AddPartyContact $addPartyContact): void
    {
        $addPartyContact->handle($this->user(), $this->party, PartyContactData::fromInput([
            'label' => $this->contactLabel,
            'value' => $this->contactValue,
            'isPrimary' => $this->contactIsPrimary,
        ]));
        $this->contactLabel = '';
        $this->contactValue = '';
        $this->contactIsPrimary = false;
        $this->showContactForm = false;
        $this->refreshParty();
    }

    public function removeContact(string $contactId, RemovePartyContact $removePartyContact): void
    {
        $contact = $this->party->contacts()->whereKey($contactId)->firstOrFail();
        $removePartyContact->handle($this->user(), $contact);
        $this->refreshParty();
    }

    public function setPrimaryContact(string $contactId, SetPrimaryContact $setPrimaryContact): void
    {
        $contact = $this->party->contacts()->whereKey($contactId)->firstOrFail();
        $setPrimaryContact->handle($this->user(), $contact);
        $this->refreshParty();
    }

    public function addDestination(AddPaymentDestination $addPaymentDestination): void
    {
        $addPaymentDestination->handle($this->user(), $this->party, PaymentDestinationData::fromInput([
            'kind' => $this->destinationKind,
            'label' => $this->destinationLabel,
            'details' => $this->destinationDetails,
        ]));
        $this->destinationKind = PaymentDestinationKind::BankAccount->value;
        $this->destinationLabel = '';
        $this->destinationDetails = '';
        $this->showDestinationForm = false;
        $this->refreshParty();
    }

    public function attestDestination(string $destinationId, AttestPaymentDestination $attestPaymentDestination): void
    {
        $destination = $this->party->paymentDestinations()->whereKey($destinationId)->firstOrFail();
        $attestPaymentDestination->handle($this->user(), $destination);
        $this->refreshParty();
    }

    public function removeDestination(string $destinationId, RemovePaymentDestination $removePaymentDestination): void
    {
        $destination = $this->party->paymentDestinations()->whereKey($destinationId)->firstOrFail();
        $removePaymentDestination->handle($this->user(), $destination);
        $this->refreshParty();
    }

    public function revealDestination(string $destinationId, RevealPaymentDestination $revealPaymentDestination): void
    {
        $destination = $this->party->paymentDestinations()->whereKey($destinationId)->firstOrFail();
        $this->revealedDestinationId = $destination->getKey();
        $this->revealedDestinationValue = $revealPaymentDestination->handle($this->user(), $destination);
    }

    public function addRelationship(AddPartyRelationship $addPartyRelationship): void
    {
        if ($this->relationshipPartyId === null) {
            throw ValidationException::withMessages(['relationship' => 'Choose a person from this profile.']);
        }

        $addPartyRelationship->handle($this->user(), $this->party, PartyRelationshipData::fromInput([
            'toPartyId' => $this->relationshipPartyId,
            'kind' => $this->relationshipKind,
        ]));
        $this->relationshipSearch = '';
        $this->relationshipPartyId = null;
        $this->relationshipKind = PartyRelationshipKind::AssistantOf->value;
        $this->showRelationshipForm = false;
        $this->refreshParty();
    }

    public function removeRelationship(string $relationshipId, RemovePartyRelationship $removePartyRelationship): void
    {
        $relationship = PartyRelationship::query()
            ->where('profile_id', $this->profile->getKey())
            ->whereKey($relationshipId)
            ->where(function (Builder $query): void {
                $query->where('from_party_id', $this->party->getKey())
                    ->orWhere('to_party_id', $this->party->getKey());
            })
            ->firstOrFail();
        $removePartyRelationship->handle($this->user(), $relationship);
        $this->refreshParty();
    }

    public function applyOffset(string $payableId, string $receivableId, OffsetObligations $offsetObligations, OffsetSuggestions $offsetSuggestions): void
    {
        Gate::authorize('update', $this->party);
        $suggestions = $offsetSuggestions->forParty($this->party, $this->user());
        $key = $payableId.':'.$receivableId;
        $suggestion = collect($suggestions)->firstWhere('key', $key);
        if ($suggestion === null) {
            abort(404);
        }

        $amount = $this->offsetAmounts[$key] ?? $this->majorAmount((int) $suggestion['amount_minor'], (string) $suggestion['currency']);
        $offsetObligations->handle($this->user(), OffsetObligationsData::fromInput([
            'payableObligationId' => $payableId,
            'receivableObligationId' => $receivableId,
            'amount' => $amount,
            'currency' => $suggestion['currency'],
            'occurredOn' => today($this->profile->timezone)->toDateString(),
            'agreementAttested' => $this->offsetAgreementAttestations[$key] ?? false,
        ]), $this->offsetSubmissionKeys[$key] ??= (string) Str::uuid());
        $this->offsetSubmissionKeys[$key] = (string) Str::uuid();
        unset($this->offsetAmounts[$key], $this->offsetAgreementAttestations[$key]);
        $this->party->refresh();
    }

    public function render(PartyExposure $partyExposure, PartySearch $partySearch, PaymentDestinationPresenter $paymentDestinationPresenter, RecordVisibilityQuery $recordVisibilityQuery, OffsetSuggestions $offsetSuggestions, PartyRecordHistory $partyRecordHistory): View
    {
        $this->authorizeRead();
        $this->party->load([
            'contacts' => function (HasMany $query): void {
                $query->orderByDesc('is_primary')->orderBy('label')->orderBy('id');
            },
            'paymentDestinations' => function (HasMany $query): void {
                $query->with('attester')->latest('created_at')->latest('id');
            },
            'relationshipsFrom.toParty',
            'relationshipsTo.fromParty',
        ]);

        $search = trim($this->recordSearch);
        $records = $recordVisibilityQuery->forParty($this->party, $this->user())
            ->when($search !== '', fn (Builder $query): Builder => $query->whereRaw('strpos(lower(records.title), lower(?)) > 0', [$search]));
        $records = match ($this->recordFilter) {
            RecordArchiveFilter::Archived->value => $records->where('is_archived', true),
            RecordArchiveFilter::All->value => $records,
            default => $records->where('is_archived', false),
        };
        $records = $records->with([
            'obligations' => fn (HasMany $query) => $query->where('subject_type', SubjectType::Money->value)
                ->where('status', ObligationStatus::Open->value)->whereDoesntHave('shares')->with('moneySubject'),
            'partyLinks' => fn (HasMany $query) => $query->where('party_id', $this->party->getKey())
                ->where('role', PartyRole::Counterparty->value)->where('is_primary', true),
        ])->withCount('obligations')
            ->latest('records.created_at')
            ->latest('records.id')
            ->paginate(30, pageName: 'recordsPage');

        $destinations = $this->party->paymentDestinations->map(fn (PaymentDestination $destination): array => [
            'id' => $destination->getKey(),
            'kind' => __('app.destination_kinds.'.$destination->kind->value),
            'label' => $destination->label,
            'masked' => $paymentDestinationPresenter->masked($destination),
            'is_attested' => $destination->isAttested(),
            'attested_by' => $destination->attester?->name,
        ]);

        $assists = $this->party->relationshipsFrom->map(fn (PartyRelationship $relationship): array => [
            'id' => $relationship->getKey(),
            'from_id' => $relationship->from_party_id,
            'from_name' => $this->party->display_name,
            'to_id' => $relationship->to_party_id,
            'to_name' => $relationship->toParty->display_name,
            'kind' => __('app.relationship_kinds.'.$relationship->kind->value),
        ]);
        $assistedBy = $this->party->relationshipsTo->map(fn (PartyRelationship $relationship): array => [
            'id' => $relationship->getKey(),
            'from_id' => $relationship->from_party_id,
            'from_name' => $relationship->fromParty->display_name,
            'to_id' => $relationship->to_party_id,
            'to_name' => $this->party->display_name,
            'kind' => __('app.relationship_kinds.'.$relationship->kind->value),
        ]);

        $revealedDestinationId = $this->revealedDestinationId;
        $revealedDestinationValue = $this->revealedDestinationValue;
        $this->revealedDestinationId = null;
        $this->revealedDestinationValue = null;
        $partyOffsetSuggestions = Gate::allows('update', $this->party) ? $offsetSuggestions->forParty($this->party, $this->user()) : [];
        foreach ($partyOffsetSuggestions as $suggestion) {
            $this->offsetAmounts[$suggestion['key']] ??= $this->majorAmount($suggestion['amount_minor'], $suggestion['currency']);
        }

        $exposure = $partyExposure->forParty($this->party, $this->user());
        $net = [];
        foreach (array_unique(array_merge(array_keys($exposure['to_pay']), array_keys($exposure['to_receive']))) as $currency) {
            $net[$currency] = ($exposure['to_receive'][$currency] ?? 0) - ($exposure['to_pay'][$currency] ?? 0);
        }
        ksort($net);

        return view('livewire.parties.show', [
            'records' => $records,
            'recordHistory' => $partyRecordHistory->forParty($this->party, $this->user()),
            'exposure' => $exposure,
            'net' => $net,
            'offsetSuggestions' => $partyOffsetSuggestions,
            'destinations' => $destinations,
            'assists' => $assists,
            'assistedBy' => $assistedBy,
            'relationshipMatches' => $this->relationshipPartyId === null
                ? $partySearch->forProfile($this->profile, $this->relationshipSearch, $this->party->private_owner_id, $this->party->getKey())
                : new Collection,
            'destinationKinds' => PaymentDestinationKind::cases(),
            'relationshipKinds' => PartyRelationshipKind::cases(),
            'revealedDestinationId' => $revealedDestinationId,
            'revealedDestinationValue' => $revealedDestinationValue,
        ])->layout('layouts.app', ['title' => $this->party->display_name]);
    }

    private function authorizeRead(): void
    {
        abort_unless($this->noteOwnerId === (string) $this->user()->getKey(), 403);
        abort_unless($this->party->profile_id === $this->profile->getKey() && Gate::allows('view', $this->party), 404);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function refreshParty(): void
    {
        $this->party->refresh();
    }

    private function majorAmount(int $amountMinor, string $currency): string
    {
        $precision = Money::precisionFor($currency);
        if ($precision === 0) {
            return (string) $amountMinor;
        }

        $divisor = 10 ** $precision;

        return intdiv($amountMinor, $divisor).'.'.str_pad((string) ($amountMinor % $divisor), $precision, '0', STR_PAD_LEFT);
    }
}
