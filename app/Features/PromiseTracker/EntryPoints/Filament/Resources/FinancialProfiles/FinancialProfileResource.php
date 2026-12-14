<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\FinancialProfiles;

use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\FinancialProfiles\Pages\ManageFinancialProfiles;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use UnitEnum;

class FinancialProfileResource extends Resource
{
    #[\Override]
    protected static ?string $model = FinancialProfile::class;

    #[\Override]
    protected static ?string $recordTitleAttribute = 'name';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('staff.directory');
    }

    public static function getModelLabel(): string
    {
        return __('staff.financial_profile');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staff.financial_profiles');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = Filament::auth()->user();

        if ($actor instanceof User) {
            app(SupportAuditLogger::class)->record($actor, 'profile_directory.viewed', metadata: ['resource' => 'financial_profiles']);
        }

        return parent::getEloquentQuery()->with('owner')->withCount(['members', 'records' => fn (Builder $query) => $query->where('visibility', RecordVisibility::Shared->value)]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('staff.name'))->searchable()->sortable(),
                TextColumn::make('owner.name')->label(__('staff.owner_name'))->searchable(),
                TextColumn::make('owner.email')->label(__('staff.owner_email'))->searchable(),
                TextColumn::make('base_currency')->label(__('staff.base_currency')),
                TextColumn::make('timezone')->label(__('staff.timezone')),
                TextColumn::make('members_count')->label(__('staff.members'))->numeric(),
                TextColumn::make('records_count')->label(__('staff.shared_records'))->numeric(),
                TextColumn::make('created_at')->label(__('staff.created_at'))->dateTime()->sortable(),
            ]);
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'owner.name', 'owner.email'];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return $record instanceof FinancialProfile ? static::getUrl('index') : null;
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof FinancialProfile) {
            return [];
        }

        return [(string) __('staff.member_roles.owner') => $record->owner->name, (string) __('staff.owner_email') => $record->owner->email];
    }

    /** @return Collection<int, GlobalSearchResult> */
    public static function getGlobalSearchResults(string $search): Collection
    {
        $results = parent::getGlobalSearchResults($search);
        $actor = Filament::auth()->user();

        if ($actor instanceof User) {
            app(SupportAuditLogger::class)->record($actor, 'profile_directory.searched', metadata: ['resource' => 'financial_profiles', 'count' => $results->count()]);
        }

        return $results;
    }

    public static function getPages(): array
    {
        return ['index' => ManageFinancialProfiles::route('/')];
    }
}
