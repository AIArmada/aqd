<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Continuity\DecryptHandoverPackage;
use App\Features\PromiseTracker\Actions\Continuity\ExportEncryptedHandover;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class HandoverPackageController extends Controller
{
    public function download(Request $request, ExportEncryptedHandover $export): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        /** @var array{passphrase: string} $validated */
        $validated = Validator::make($request->all(), [
            'passphrase' => ['required', 'string', 'min:12', 'confirmed'],
        ])->validate();

        $profile = FinancialProfile::query()->where('owner_user_id', $user->getKey())->orderBy('created_at')->firstOrFail();
        $result = $export->handle($user, $profile, $validated['passphrase']);

        return response($result['contents'], 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(Request $request, DecryptHandoverPackage $decrypt): JsonResponse
    {
        abort_unless($request->user() instanceof User, 401);
        /** @var array{package: string, passphrase: string} $validated */
        $validated = Validator::make($request->all(), [
            'package' => ['required', 'string', 'max:25000000'],
            'passphrase' => ['required', 'string', 'min:12'],
        ])->validate();

        try {
            $payload = $decrypt->handle($validated['package'], $validated['passphrase']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['passphrase' => $exception->getMessage()]);
        }

        return response()->json($payload);
    }
}
