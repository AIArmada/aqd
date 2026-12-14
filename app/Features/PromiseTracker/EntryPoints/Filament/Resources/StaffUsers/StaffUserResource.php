<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\StaffUsers;

use App\Features\PromiseTracker\Actions\Staff\AssignStaffRole;
use App\Features\PromiseTracker\Actions\Staff\RevokeStaffRole;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\StaffUsers\Pages\ManageStaffUsers;
use App\Features\PromiseTracker\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class StaffUserResource extends Resource
{
    #[\Override]
    protected static ?string $model = User::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('staff.administration');
    }

    public static function getNavigationLabel(): string
    {
        return __('staff.staff_users');
    }

    public static function getModelLabel(): string
    {
        return __('staff.staff_user');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staff.staff_users');
    }

    /** @return array<string, string> */
    public static function roleOptions(): array
    {
        return array_combine(User::STAFF_ROLES, array_map(static fn (string $role): string => (string) __('staff.roles.'.$role), User::STAFF_ROLES));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', User::STAFF_ROLES)->where('guard_name', 'web'))
            ->with('roles');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('staff.name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__('staff.email'))->searchable()->sortable(),
                TextColumn::make('roles.name')->label(__('staff.staff_roles'))->formatStateUsing(fn (mixed $state, User $record): string => $record->getRoleNames()->intersect(User::STAFF_ROLES)->map(fn (string $role): string => (string) __('staff.roles.'.$role))->implode(', ')),
                TextColumn::make('email_verified_at')->label(__('staff.email_verified'))->dateTime(),
            ])
            ->recordActions([
                Action::make('assignRole')
                    ->label(__('staff.assign_role'))
                    ->visible(fn (): bool => Filament::auth()->user()?->can('staffAccess.assign') === true)
                    ->form([
                        Select::make('role_name')->label(__('staff.staff_role'))->options(static::roleOptions())->required(),
                    ])
                    ->action(function (array $data, User $record): void {
                        $actor = Filament::auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(AssignStaffRole::class)->handle($actor, $record, $data['role_name']);
                    }),
                Action::make('revokeRole')
                    ->label(__('staff.revoke_role'))
                    ->color('danger')
                    ->visible(fn (): bool => Filament::auth()->user()?->can('staffAccess.assign') === true)
                    ->form([
                        Select::make('role_name')->label(__('staff.staff_role'))->options(fn (User $record): array => $record->getRoleNames()->intersect(User::STAFF_ROLES)->mapWithKeys(fn (string $role): array => [$role => (string) __('staff.roles.'.$role)])->all())->required(),
                    ])
                    ->action(function (array $data, User $record): void {
                        $actor = Filament::auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(RevokeStaffRole::class)->handle($actor, $record, $data['role_name']);
                    }),
            ]);
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return ['index' => ManageStaffUsers::route('/')];
    }
}
