<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Domain\Attachments\AttachmentDownloadPolicy;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AttachmentController extends Controller
{
    public function download(FinancialProfile $profile, Attachment $attachment): RedirectResponse|StreamedResponse
    {
        abort_unless($attachment->profile->is($profile), 404);
        abort_unless(app(AttachmentDownloadPolicy::class)->canDownload($attachment), 404);
        abort_unless(Gate::allows('view', $attachment), 404);

        if ($attachment->link_url !== null) {
            return redirect()->away($attachment->link_url)
                ->header('Cache-Control', 'private, no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        abort_unless($attachment->disk_path !== null && Storage::disk('private')->exists($attachment->disk_path), 404);

        return Storage::disk('private')->download(
            $attachment->disk_path,
            $attachment->original_name,
            [
                'Content-Type' => $attachment->mime ?? 'application/octet-stream',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
