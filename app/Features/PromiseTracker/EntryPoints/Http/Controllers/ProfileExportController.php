<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Profiles\RecoverPrivateWorkspace;
use App\Features\PromiseTracker\Domain\Queries\DepartedWorkspaceQuery;
use App\Features\PromiseTracker\Domain\Queries\ProfileArchiveLimits;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Jobs\GenerateProfileExport;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProfileExportStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\View\View;
use OverflowException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class ProfileExportController extends Controller
{
    public function csv(FinancialProfile $profile, ProfileExport $export): Response
    {
        Gate::authorize('view', $profile);
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        if ($export->rowCount($profile, $user) > ProfileExport::ROW_CAP) {
            return $this->queue($profile, $user, 'csv');
        }

        try {
            $contents = $export->toCsv($profile, $user);
        } catch (OverflowException) {
            return $this->queue($profile, $user, 'csv');
        }

        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ipromise-profile.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function json(FinancialProfile $profile, ProfileExport $export): Response
    {
        Gate::authorize('view', $profile);
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        if ($export->rowCount($profile, $user) > ProfileExport::ROW_CAP) {
            return $this->queue($profile, $user, 'json');
        }

        try {
            $contents = $export->toJson($profile, $user);
        } catch (OverflowException) {
            return $this->queue($profile, $user, 'json');
        }

        return response($contents, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ipromise-profile.json"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function zip(FinancialProfile $profile, ProfileExport $export): BinaryFileResponse
    {
        Gate::authorize('view', $profile);
        $user = request()->user() ?? Auth::user();
        abort_unless($user instanceof User, 401);

        return $this->archive($profile, $user, $export, 'ipromise-profile.zip');
    }

    public function recoveryIndex(DepartedWorkspaceQuery $departed): View
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        return view('settings.private-recovery', [
            'memberships' => $departed->forUser($user)->latest('revoked_at')->get(),
        ]);
    }

    public function recover(string $membership, DepartedWorkspaceQuery $departed, ProfileExport $export): BinaryFileResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($membership), 404);
        $member = $departed->forUser($user)->whereKey($membership)->firstOrFail();

        return $this->archive($member->profile, $user, $export->forDepartedCreator(), 'ipromise-private-recovery.zip');
    }

    public function transfer(string $membership, RecoverPrivateWorkspace $recover): RedirectResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($membership), 404);
        request()->validate(['confirm' => ['accepted']]);
        $profile = $recover->handle($user, $membership);

        return redirect()->route('today.index', $profile);
    }

    private function archive(FinancialProfile $profile, User $user, ProfileExport $export, string $filename): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'promise-profile-export-');
        if ($path === false) {
            throw new RuntimeException('A temporary export file could not be created.');
        }

        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException('The ZIP export could not be opened.');
        }

        $jsonPath = null;
        $limits = new ProfileArchiveLimits;

        try {
            $temporaryPath = tempnam(sys_get_temp_dir(), 'promise-export-json-');
            if ($temporaryPath === false) {
                throw new RuntimeException('A temporary JSON file could not be created.');
            }
            $jsonPath = $temporaryPath;
            $stream = fopen($jsonPath, 'wb');
            if ($stream === false) {
                throw new RuntimeException('The temporary JSON file could not be opened.');
            }
            try {
                $manifest = $export->write($profile, $user, 'json', $stream, archive: true);
            } finally {
                fclose($stream);
            }
            $manifestBytes = filesize($jsonPath);
            abort_unless($manifestBytes !== false && $limits->add('export.json', $manifestBytes), 422, __('promises.export_zip_too_large'));
            if (! $archive->addFile($jsonPath, 'export.json')) {
                throw new RuntimeException('The export payload could not be added to the ZIP.');
            }
            $disk = Storage::disk('private');
            $attachmentKeys = array_fill_keys($manifest->attachmentIds, true);
            foreach ($export->attachmentFiles($profile, $user, $manifest->recordIds) as $attachment) {
                if (! isset($attachmentKeys[$attachment->getKey()]) || $attachment->link_url !== null) {
                    continue;
                }
                if ($attachment->disk_path === null || ! $disk->exists($attachment->disk_path)) {
                    throw new RuntimeException('A stored attachment is missing from private storage.');
                }

                $entryName = 'files/'.$attachment->getKey().'/'.basename($attachment->original_name);
                abort_unless($limits->add($entryName, $disk->size($attachment->disk_path)), 422, __('promises.export_zip_too_large'));
                if (! $archive->addFile($disk->path($attachment->disk_path), $entryName)) {
                    throw new RuntimeException('An attachment could not be added to the ZIP.');
                }
            }
            if (! $archive->close()) {
                throw new RuntimeException('The ZIP export could not be finalized.');
            }
            clearstatcache(true, $path);
            $archiveBytes = filesize($path);
            abort_unless($archiveBytes !== false && $archiveBytes <= ProfileArchiveLimits::MAX_ARCHIVE_KIB * 1024, 422, __('promises.export_zip_too_large'));
            if (! $export->manifestVisible($profile, $user, $manifest)) {
                throw new RuntimeException('The visible archive scope changed before download.');
            }
        } catch (Throwable $exception) {
            try {
                $archive->close();
            } catch (Throwable) {
            }
            @unlink($path);
            if ($exception instanceof OverflowException) {
                abort(422, __('promises.export_zip_too_large'));
            }
            throw $exception;
        } finally {
            if ($jsonPath !== null) {
                @unlink($jsonPath);
            }
        }

        return response()->download($path, $filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    public function download(FinancialProfile $profile, string $format, string $export, ProfileExport $profileExport, ProfileExportStorage $storage): StreamedResponse
    {
        Gate::authorize('view', $profile);
        abort_unless(in_array($format, ['csv', 'json'], true), 404);
        $user = request()->user();
        abort_unless($user instanceof User, 401);
        abort_unless(hash_equals((string) $user->getKey(), (string) request()->query('user_id', '')), 404);

        $bundle = $storage->open($profile->getKey(), $export, $format, request()->integer('expires'));
        if ($bundle === null && $storage->hasFailure($profile->getKey(), $export, $format, request()->integer('expires'))) {
            abort(422, __('promises.export_too_large'));
        }
        abort_if($bundle === null, 404);
        $contents = $bundle['contents'];
        try {
            abort_unless($profileExport->manifestVisible($profile, $user, $bundle['manifest']), 404);
        } catch (Throwable $exception) {
            fclose($contents);

            throw $exception;
        }

        return response()->streamDownload(static function () use ($contents): void {
            try {
                fpassthru($contents);
            } finally {
                fclose($contents);
            }
        }, "ipromise-profile.{$format}", [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function queue(FinancialProfile $profile, User $user, string $format): Response
    {
        $exportId = (string) Str::uuid();
        $expiresAt = now()->addDay()->startOfMinute();
        GenerateProfileExport::dispatch($profile->getKey(), $user->getKey(), $format, $exportId, $expiresAt->getTimestamp());

        return response([
            'status' => 'queued',
            'message' => __('promises.export_queued'),
            'download_url' => URL::temporarySignedRoute('profile.exports.download', $expiresAt, [
                'profile' => $profile,
                'format' => $format,
                'export' => $exportId,
                'user_id' => $user->getKey(),
            ]),
        ], 202, ['Cache-Control' => 'private, no-store']);
    }
}
