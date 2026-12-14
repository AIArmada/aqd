<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Imports;

use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\DismissImportRow;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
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

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        Gate::authorize('view', $profile);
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

        return view('livewire.imports.index', [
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
