<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportCases;

use App\Features\PromiseTracker\Actions\Staff\CloseSupportCase;
use App\Features\PromiseTracker\Actions\Staff\RequestSupportAccess;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\EntryPoints\Filament\Pages\SupportCaseWorkspace;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportCases\Pages\ManageSupportCases;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class SupportCaseResource extends Resource
{
    #[\Override]
    protected static ?string $model = SupportCase::class;

    #[\Override]
    protected static ?string $recordTitleAttribute = 'subject';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('staff.support');
    }

    public static function getModelLabel(): string
    {
        return __('staff.support_case');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staff.support_cases');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('profile_id')
                ->label(__('staff.financial_profile'))
                ->relationship('profile', 'name')
                ->searchable()
                ->required(),
            TextInput::make('subject')->label(__('staff.subject'))->maxLength(160)->required(),
            Textarea::make('reason')->label(__('staff.reason'))->rows(4)->required(),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = Filament::auth()->user();

        if ($actor instanceof User) {
            app(SupportAuditLogger::class)->record($actor, 'support_case.list_viewed');
        }

        return parent::getEloquentQuery();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('subject')->label(__('staff.subject'))->searchable()->limit(70),
                TextColumn::make('profile.name')->label(__('staff.profile'))->limit(50),
                TextColumn::make('opener.name')->label(__('staff.opened_by'))->placeholder(__('app.deleted_account')),
                TextColumn::make('status')->label(__('staff.status'))->badge()->formatStateUsing(fn (SupportCaseStatus $state): string => (string) __('staff.case_statuses.'.$state->value)),
                TextColumn::make('created_at')->label(__('staff.created_at'))->dateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('workspace')
                    ->label(__('staff.open_workspace'))
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (SupportCase $record): string => SupportCaseWorkspace::getUrl(['record' => $record])),
                Action::make('requestAccess')
                    ->label(__('staff.request_profile_access'))
                    ->requiresConfirmation()
                    ->visible(fn (SupportCase $record): bool => auth()->user()?->can('supportAccess.request') === true
                        && $record->isOpen()
                        && $record->activeGrant() === null
                        && ! $record->grants()->where('status', 'pending')->exists())
                    ->action(function (SupportCase $record): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(RequestSupportAccess::class)->handle($actor, $record);
                    }),
                Action::make('close')
                    ->label(__('staff.close_case'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (SupportCase $record): bool => auth()->user()?->can('supportCase.update') === true && $record->isOpen())
                    ->action(function (SupportCase $record): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(CloseSupportCase::class)->handle($actor, $record);
                    }),
            ]);
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['subject'];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return $record instanceof SupportCase ? SupportCaseWorkspace::getUrl(['record' => $record]) : null;
    }

    public static function getPages(): array
    {
        return ['index' => ManageSupportCases::route('/')];
    }
}
