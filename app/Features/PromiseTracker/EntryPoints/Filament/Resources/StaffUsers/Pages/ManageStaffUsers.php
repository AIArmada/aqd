<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\StaffUsers\Pages;

use App\Features\PromiseTracker\Actions\Staff\AssignStaffRole;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\StaffUsers\StaffUserResource;
use App\Features\PromiseTracker\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ManageStaffUsers extends ManageRecords
{
    #[\Override]
    protected static string $resource = StaffUserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('provisionStaff')
                ->label(__('staff.provision_staff'))
                ->visible(fn (): bool => Filament::auth()->user()?->can('staffAccess.assign') === true)
                ->schema([
                    TextInput::make('email')->label(__('staff.verified_account_email'))->email()->required(),
                    Select::make('role_name')->label(__('staff.staff_role'))->options(StaffUserResource::roleOptions())->required(),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    $actor = Filament::auth()->user();
                    abort_unless($actor instanceof User, 403);
                    Gate::forUser($actor)->authorize('staffAccess.assign');

                    $target = User::query()->where('email', StringNormalizer::lowercase(trim($data['email'])))->whereNotNull('email_verified_at')->first();

                    if ($target === null) {
                        throw ValidationException::withMessages(['email' => __('staff.account_unavailable')]);
                    }

                    app(AssignStaffRole::class)->handle($actor, $target, $data['role_name']);
                }),
        ];
    }
}
