<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\SubmissionKey;
use App\Features\PromiseTracker\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class SubmissionKeys
{
    /**
     * @template TFresh
     * @template TReplay
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(): TFresh  $write
     * @param  Closure(TFresh): array<string, mixed>  $store
     * @param  Closure(array<string, mixed>): TReplay  $replay
     * @return TFresh|TReplay
     */
    public function run(
        User $user,
        FinancialProfile $profile,
        string $action,
        ?string $key,
        array $payload,
        Closure $write,
        Closure $store,
        Closure $replay,
    ): mixed {
        if ($key === null) {
            return $write();
        }

        if ($key === '' || strlen($key) > 64) {
            throw ValidationException::withMessages(['submission' => __('promises.submission_key_invalid')]);
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Submission keys require an owning action transaction.');
        }

        $hash = hash('sha256', (string) json_encode($this->canonical($payload), JSON_THROW_ON_ERROR));

        try {
            DB::transaction(function () use ($key, $profile, $user, $action, $hash): void {
                SubmissionKey::query()->create([
                    'key' => $key,
                    'profile_id' => $profile->getKey(),
                    'user_id' => $user->getKey(),
                    'action' => $action,
                    'request_hash' => $hash,
                    'result' => null,
                ]);
            });
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $stored = $this->scoped($profile, $user, $action, $key)->first();
            if ($stored === null) {
                throw $exception;
            }

            if (! hash_equals($stored->request_hash, $hash)) {
                throw ValidationException::withMessages(['submission' => __('promises.submission_key_conflict')]);
            }

            if (! is_array($stored->result)) {
                throw ValidationException::withMessages(['submission' => __('promises.submission_processing')]);
            }

            return $replay($stored->result);
        }

        $value = $write();
        $this->scoped($profile, $user, $action, $key)->update([
            'result' => json_encode($store($value), JSON_THROW_ON_ERROR),
        ]);

        return $value;
    }

    /** @return Builder<SubmissionKey> */
    private function scoped(FinancialProfile $profile, User $user, string $action, string $key): Builder
    {
        return SubmissionKey::query()
            ->where('profile_id', $profile->getKey())
            ->where('user_id', $user->getKey())
            ->where('action', $action)
            ->where('key', $key);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function canonical(array $payload): array
    {
        foreach ($payload as $field => $value) {
            if (is_array($value)) {
                $payload[$field] = $this->canonical($value);
            }
        }
        ksort($payload);

        return $payload;
    }
}
