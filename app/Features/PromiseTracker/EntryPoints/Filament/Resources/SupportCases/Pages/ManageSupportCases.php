<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportCases\Pages;

use App\Features\PromiseTracker\Actions\Staff\OpenSupportCase;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportCases\SupportCaseResource;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Validation\ValidationException;

class ManageSupportCases extends ManageRecords
{
    #[\Override]
    protected static string $resource = SupportCaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('staff.open_support_case'))
                ->using(function (array $data): SupportCase {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);

                    $profileId = $data['profile_id'] ?? null;

                    if (! is_string($profileId)) {
                        throw ValidationException::withMessages(['profile_id' => __('staff.select_financial_profile')]);
                    }

                    return app(OpenSupportCase::class)->handle(
                        $actor,
                        FinancialProfile::query()->whereKey($profileId)->firstOrFail(),
                        $data['subject'],
                        $data['reason'],
                    );
                }),
        ];
    }
}
