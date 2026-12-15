<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Imports;

use App\Features\PromiseTracker\Actions\Data\AllocateCaptureRowData;
use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Imports\AllocateCaptureRow;
use App\Features\PromiseTracker\Actions\Imports\AssignImportRow;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureFromExtraction;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Imports\DismissImportRow;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\DismissProposedMovement;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\PaymentReconciliation;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

final class Index extends Component
{
    use WithFileUploads;

    public FinancialProfile $profile;

    public ?TemporaryUploadedFile $file = null;

    public ?TemporaryUploadedFile $restoreFile = null;

    public string $captureParty = '';

    public string $captureAmount = '';

    public string $captureCurrency = '';

    public string $captureDate = '';

    public string $captureDirection = '';

    public string $captureDescription = '';

    public string $captureReference = '';

    /** @var array<string, string> */
    public array $assignObligationId = [];

    /** @var array<string, string> */
    public array $assignAmount = [];

    /** @var array<string, string> */
    public array $assignDate = [];

    /** @var array<string, string> */
    public array $assignParty = [];

    /** @var array<string, string> */
    public array $assignCurrency = [];

    /** @var array<string, string> */
    public array $assignDirection = [];

    public ?TemporaryUploadedFile $extractFile = null;

    public string $extractSource = 'statement';

    /** @var array<string, list<array{obligationId: string, amount: string}>> */
    public array $splitRows = [];

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        $this->captureCurrency = $profile->base_currency;
        Gate::authorize('view', $profile);
    }

    public function capture(CreateCaptureItem $createCaptureItem): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $createCaptureItem->handle($user, $this->profile, CaptureItemData::fromInput([
            'source' => 'manual',
            'partyName' => $this->captureParty !== '' ? $this->captureParty : null,
            'amount' => $this->captureAmount !== '' ? $this->captureAmount : null,
            'currency' => $this->captureCurrency !== '' ? $this->captureCurrency : null,
            'occurredOn' => $this->captureDate !== '' ? $this->captureDate : null,
            'direction' => $this->captureDirection !== '' ? $this->captureDirection : null,
            'description' => $this->captureDescription !== '' ? $this->captureDescription : null,
            'externalReference' => $this->captureReference !== '' ? $this->captureReference : null,
        ]));
        $this->reset(['captureParty', 'captureAmount', 'captureDate', 'captureDirection', 'captureDescription', 'captureReference']);
    }

    public function assignRow(string $rowId, AssignImportRow $assignImportRow): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $row = $this->row($rowId);
        $assignImportRow->handle($user, $row, AssignImportRowData::fromInput([
            'obligationId' => ($this->assignObligationId[$rowId] ?? '') !== '' ? $this->assignObligationId[$rowId] : null,
            'amount' => ($this->assignAmount[$rowId] ?? '') !== '' ? $this->assignAmount[$rowId] : null,
            'occurredOn' => ($this->assignDate[$rowId] ?? '') !== '' ? $this->assignDate[$rowId] : null,
            'partyName' => ($this->assignParty[$rowId] ?? '') !== '' ? $this->assignParty[$rowId] : null,
            'currency' => ($this->assignCurrency[$rowId] ?? '') !== '' ? $this->assignCurrency[$rowId] : null,
            'direction' => ($this->assignDirection[$rowId] ?? '') !== '' ? $this->assignDirection[$rowId] : null,
        ]));
    }

    public function upload(ImportCsv $importCsv): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $importCsv->handle($user, $this->profile, ImportCsvData::fromInput(['file' => $this->file]));
        $this->reset('file');
    }

    public function restore(ImportProfileExport $importProfileExport): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $profile = $importProfileExport->handle($user, ImportProfileExportData::fromInput(['file' => $this->restoreFile]));
        $this->reset('restoreFile');
        $this->redirectRoute('promises.index', ['profile' => $profile], navigate: true);
    }

    public function confirmMovement(string $movementId, ConfirmProposedMovement $confirm): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($movementId), 404);
        $movement = MoneyMovement::query()
            ->whereKey($movementId)
            ->whereHas('obligation.record', fn (Builder $query): Builder => $query->where('profile_id', $this->profile->getKey()))
            ->firstOrFail();
        $confirm->handle($user, $movement);
    }

    public function dismissMovement(string $movementId, DismissProposedMovement $dismiss): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($movementId), 404);
        $movement = MoneyMovement::query()
            ->whereKey($movementId)
            ->whereHas('obligation.record', fn (Builder $query): Builder => $query->where('profile_id', $this->profile->getKey()))
            ->firstOrFail();
        $dismiss->handle($user, $movement);
    }

    public function extractUpload(CreateCaptureFromExtraction $createFromExtraction): void
    {
        Gate::authorize('createObligation', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($this->extractFile !== null, 422);
        abort_unless($this->extractFile->getSize() <= 5_000_000, 422);
        $sourceForRules = CaptureSource::tryFrom($this->extractSource) ?? CaptureSource::Statement;
        $allowedMimes = match ($sourceForRules) {
            CaptureSource::Pdf => ['application/pdf'],
            CaptureSource::Image => ['image/png', 'image/jpeg', 'image/webp'],
            CaptureSource::Voice => ['text/plain', 'audio/webm', 'audio/mpeg', 'audio/wav', 'audio/x-wav'],
            default => ['text/plain', 'application/pdf'],
        };
        abort_unless(in_array($this->extractFile->getMimeType(), $allowedMimes, true), 422);
        $path = $this->extractFile->getRealPath();
        abort_unless(is_file($path), 422);
        $content = file_get_contents($path);
        abort_unless(is_string($content), 422);
        $source = CaptureSource::tryFrom($this->extractSource) ?? CaptureSource::Statement;
        $createFromExtraction->handle($user, $this->profile, $source, $content, null, $this->extractFile->getClientOriginalName());
        $this->reset('extractFile');
    }

    public function addSplitRow(string $rowId): void
    {
        abort_unless(Str::isUuid($rowId), 404);
        $this->splitRows[$rowId] ??= [['obligationId' => '', 'amount' => ''], ['obligationId' => '', 'amount' => '']];
        $this->splitRows[$rowId][] = ['obligationId' => '', 'amount' => ''];
    }

    public function allocateRow(string $rowId, AllocateCaptureRow $allocate): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $row = $this->row($rowId);
        $allocations = [];
        foreach ($this->splitRows[$rowId] ?? [] as $split) {
            if ($split['obligationId'] !== '' && $split['amount'] !== '') {
                $allocations[] = ['obligationId' => $split['obligationId'], 'amount' => $split['amount'], 'entry' => null];
            }
        }
        $allocate->handle($user, $row, AllocateCaptureRowData::fromInput(['allocations' => $allocations]));
        unset($this->splitRows[$rowId]);
    }

    public function confirm(string $rowId, ConfirmImportRow $confirmImportRow): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $row = $this->row($rowId);
        $confirmImportRow->handle($user, $row);
    }

    public function dismiss(string $rowId, DismissImportRow $dismissImportRow): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $dismissImportRow->handle($user, $this->row($rowId));
    }

    public function render(RecordVisibilityQuery $recordVisibilityQuery): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(app(ProfileAccess::class)->accessibleProfiles($user)->whereKey($this->profile->getKey())->exists(), 403);
        $visibleRecordIds = $recordVisibilityQuery
            ->forUser(Record::query(), $user)
            ->select('records.id');

        $assignableObligations = Obligation::query()
            ->whereIn('record_id', $recordVisibilityQuery->forUser(Record::query(), $user)->where('records.profile_id', $this->profile->getKey())->select('records.id'))
            ->where('subject_type', SubjectType::Money->value)
            ->whereIn('status', [ObligationStatus::Open->value, ObligationStatus::Paused->value])
            ->with('moneySubject')
            ->orderBy('title')
            ->get();

        return view('livewire.imports.index', [
            'reconciliation' => app(PaymentReconciliation::class)->forProfile($this->profile, $user),
            'assignableObligations' => $assignableObligations,
            'batches' => $this->profile->importBatches()->where('created_by', $user->getKey())
                ->with([
                    'rows.suggestedObligation' => function (Relation $obligations) use ($visibleRecordIds): void {
                        $obligations->whereIn('record_id', $visibleRecordIds);
                    },
                ])
                ->latest()
                ->get(),
        ])->layout('layouts.app', ['title' => __('app.import_title')]);
    }

    private function row(string $rowId): ImportRow
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($rowId), 404);
        Gate::authorize('createObligation', $this->profile);

        return ImportRow::query()
            ->whereKey($rowId)
            ->whereHas('batch', fn (Builder $query): Builder => $query->where('profile_id', $this->profile->getKey())->where('created_by', $user->getKey()))
            ->firstOrFail();
    }
}
