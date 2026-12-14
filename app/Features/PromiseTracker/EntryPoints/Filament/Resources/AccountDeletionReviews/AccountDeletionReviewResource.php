<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\AccountDeletionReviews;

use App\Features\PromiseTracker\Actions\Staff\ReviewAccountDeletion;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\AccountDeletionReviews\Pages\ManageAccountDeletionReviews;
use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class AccountDeletionReviewResource extends Resource
{
    #[\Override]
    protected static ?string $model = AccountDeletionReview::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('staff.support');
    }

    public static function getModelLabel(): string
    {
        return __('staff.account_deletion_review');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staff.account_deletion_reviews');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);
        Gate::forUser($actor)->authorize('viewAny', AccountDeletionReview::class);
        app(SupportAuditLogger::class)->record($actor, 'account_deletion.list_viewed');

        return parent::getEloquentQuery();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user_id')->label(__('staff.account_id'))->searchable(),
                TextColumn::make('blockers')->label(__('staff.blockers'))->formatStateUsing(fn (string $state): string => (string) __($state))->listWithLineBreaks(),
                TextColumn::make('created_at')->label(__('staff.created_at'))->dateTime()->sortable(),
                TextColumn::make('reviewed_at')->label(__('staff.reviewed_at'))->dateTime()->placeholder(__('staff.member_statuses.pending'))->sortable(),
            ])
            ->recordActions([
                Action::make('review')
                    ->label(__('staff.check_current_blockers'))
                    ->requiresConfirmation()
                    ->visible(fn (AccountDeletionReview $record): bool => auth()->user()?->can('review', $record) === true)
                    ->action(function (AccountDeletionReview $record): void {
                        $actor = Filament::auth()->user();
                        abort_unless($actor instanceof User, 403);
                        app(ReviewAccountDeletion::class)->handle($actor, $record);
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAccountDeletionReviews::route('/')];
    }
}
