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
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class HandoverPackageController extends Controller
{
    public function download(Request $request, ExportEncryptedHandover $export): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        /** @var array{passphrase: string, profile_id: string} $validated */
        $validated = Validator::make($request->all(), [
            'passphrase' => ['required', 'string', 'min:12', 'max:1024', 'confirmed'],
            'profile_id' => ['required', 'uuid'],
        ])->validate();

        $profile = FinancialProfile::query()
            ->whereKey($validated['profile_id'])
            ->where('owner_user_id', $user->getKey())
            ->firstOrFail();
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
            'passphrase' => ['required', 'string', 'min:12', 'max:1024'],
        ])->validate();

        try {
            $payload = $decrypt->handle($validated['package'], $validated['passphrase']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['passphrase' => $exception->getMessage()]);
        }

        return response()->json($payload, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
