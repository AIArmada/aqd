<?php

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Models\BillingEvent;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

pest()->use(DatabaseMigrations::class);

/**
 * Runs one billing-event delivery in a separate PHP process against the
 * same disposable database, proving cross-connection concurrency behaviour.
 *
 * @param  array<string, mixed>  $event
 */
function runBillingDeliveryProcess(array $event): array
{
    $scriptPath = tempnam(sys_get_temp_dir(), 'billing-delivery-').'.php';
    file_put_contents($scriptPath, <<<'PHP'
<?php
require $_SERVER['BILLING_BASE_PATH'].'/vendor/autoload.php';
$app = require $_SERVER['BILLING_BASE_PATH'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$event = json_decode(base64_decode($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$profile = App\Features\PromiseTracker\Models\FinancialProfile::query()->whereKey($event['profile_id'])->firstOrFail();
$result = app(App\Features\PromiseTracker\Actions\Billing\ApplyBillingWebhookEvent::class)->handle(
    $profile,
    (string) $event['event_id'],
    App\Features\PromiseTracker\Domain\Enums\EntitlementTier::from($event['tier']),
    App\Features\PromiseTracker\Domain\Enums\EntitlementStatus::from($event['status']),
    isset($event['current_period_ends_at']) ? Illuminate\Support\Carbon::parse($event['current_period_ends_at']) : null,
    $event['provider_reference'] ?? null,
    (int) $event['sequence'],
    Illuminate\Support\Carbon::parse($event['occurred_at']),
);
echo $result;
PHP);

    $env = array_filter($_ENV + $_SERVER, static fn (mixed $value): bool => is_string($value));
    foreach (['host', 'port', 'database', 'username', 'password'] as $key) {
        $env['DB_'.strtoupper($key)] = (string) config('database.connections.pgsql.'.$key);
    }
    $env['APP_KEY'] = (string) config('app.key');
    $env['DB_CONNECTION'] = 'pgsql';
    $env['BILLING_BASE_PATH'] = base_path();

    $process = proc_open(
        [PHP_BINARY, $scriptPath, base64_encode((string) json_encode($event, JSON_THROW_ON_ERROR))],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        base_path(),
        $env,
    );
    expect($process)->toBeResource();
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    @unlink($scriptPath);

    return ['exit' => $exit, 'stdout' => trim($stdout), 'stderr' => trim($stderr)];
}

test('concurrent duplicate billing deliveries across processes apply exactly once', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $event = [
        'profile_id' => $profile->getKey(),
        'event_id' => 'evt-concurrent-process',
        'tier' => 'plus',
        'status' => 'active',
        'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
        'provider_reference' => 'sub_concurrent',
        'sequence' => 1,
        'occurred_at' => now()->subMinute()->toIso8601String(),
    ];

    // Launch both deliveries before reading either result so they truly race
    // on the per-profile lock and the durable unique event key.
    $scriptPath = tempnam(sys_get_temp_dir(), 'billing-delivery-').'.php';
    file_put_contents($scriptPath, <<<'PHP'
<?php
require $_SERVER['BILLING_BASE_PATH'].'/vendor/autoload.php';
$app = require $_SERVER['BILLING_BASE_PATH'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$event = json_decode(base64_decode($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$profile = App\Features\PromiseTracker\Models\FinancialProfile::query()->whereKey($event['profile_id'])->firstOrFail();
$result = app(App\Features\PromiseTracker\Actions\Billing\ApplyBillingWebhookEvent::class)->handle(
    $profile,
    (string) $event['event_id'],
    App\Features\PromiseTracker\Domain\Enums\EntitlementTier::from($event['tier']),
    App\Features\PromiseTracker\Domain\Enums\EntitlementStatus::from($event['status']),
    isset($event['current_period_ends_at']) ? Illuminate\Support\Carbon::parse($event['current_period_ends_at']) : null,
    $event['provider_reference'] ?? null,
    (int) $event['sequence'],
    Illuminate\Support\Carbon::parse($event['occurred_at']),
);
echo $result;
PHP);

    $env = array_filter($_ENV + $_SERVER, static fn (mixed $value): bool => is_string($value));
    foreach (['host', 'port', 'database', 'username', 'password'] as $key) {
        $env['DB_'.strtoupper($key)] = (string) config('database.connections.pgsql.'.$key);
    }
    $env['APP_KEY'] = (string) config('app.key');
    $env['DB_CONNECTION'] = 'pgsql';
    $env['BILLING_BASE_PATH'] = base_path();

    $launch = function () use ($scriptPath, $event, $env): array {
        $process = proc_open(
            [PHP_BINARY, $scriptPath, base64_encode((string) json_encode($event, JSON_THROW_ON_ERROR))],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            base_path(),
            $env,
        );
        expect($process)->toBeResource();
        fclose($pipes[0]);

        return [$process, $pipes[1], $pipes[2]];
    };

    [$first, $firstOut, $firstErr] = $launch();
    [$second, $secondOut, $secondErr] = $launch();
    $results = [
        trim((string) stream_get_contents($firstOut)),
        trim((string) stream_get_contents($secondOut)),
    ];
    $errors = trim((string) stream_get_contents($firstErr)).trim((string) stream_get_contents($secondErr));
    $exits = [proc_close($first), proc_close($second)];
    @unlink($scriptPath);

    expect($exits)->toBe([0, 0], $errors)
        ->and($results)->toContain('applied')
        ->toContain('duplicate')
        ->and(BillingEvent::query()->where('event_id', 'evt-concurrent-process')->count())->toBe(1)
        ->and($profile->activityEntries()->where('action', 'profile_entitlement_set')->count())->toBe(1)
        ->and(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->status)
        ->toBe(EntitlementStatus::Active);
});

test('out-of-order billing deliveries converge on the newest sequence', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $activation = [
        'profile_id' => $profile->getKey(),
        'event_id' => 'evt-concurrent-activate',
        'tier' => 'plus',
        'status' => 'active',
        'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
        'provider_reference' => 'sub_order',
        'sequence' => 1,
        'occurred_at' => now()->subMinutes(2)->toIso8601String(),
    ];
    $cancellation = [
        'profile_id' => $profile->getKey(),
        'event_id' => 'evt-concurrent-cancel',
        'tier' => 'plus',
        'status' => 'cancelled',
        'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
        'provider_reference' => 'sub_order',
        'sequence' => 2,
        'occurred_at' => now()->subMinute()->toIso8601String(),
    ];

    $first = runBillingDeliveryProcess($cancellation);
    $second = runBillingDeliveryProcess($activation);

    expect([$first['exit'], $second['exit']])->toBe([0, 0], $first['stderr'].$second['stderr'])
        ->and(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->status)
        ->toBe(EntitlementStatus::Cancelled)
        ->and(BillingEvent::query()->where('financial_profile_id', $profile->getKey())->count())->toBe(2)
        ->and(BillingEvent::query()->where('event_id', 'evt-concurrent-cancel')->firstOrFail()->applied)->toBeTrue();
});
