<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Features\PromiseTracker\Actions\Auth\SeedDemoAccount;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ReferenceDataSeeder::class);

        if (! app()->environment('local', 'testing')) {
            $this->call(StaffRolesAndPermissionsSeeder::class);

            return;
        }

        [$user, $profile] = app(SeedDemoAccount::class)->handle();

        $this->call(StaffRolesAndPermissionsSeeder::class);

        if ($profile->records()->exists()) {
            return;
        }

        $createPromise = app(CreatePromise::class);
        $createPromise->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Home financing',
            'partyId' => null,
            'direction' => Direction::Payable->value,
            'amount' => '4280.00',
            'dueOn' => today()->addDays(9)->toDateString(),
            'note' => 'A manual promise tracked from confirmed movements.',
        ], (string) $profile->base_currency));
        $createPromise->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Family support',
            'partyId' => null,
            'direction' => Direction::Receivable->value,
            'amount' => '1150.00',
            'dueOn' => null,
            'note' => 'A simple receivable tracked from confirmed movements.',
        ], (string) $profile->base_currency));
    }
}
