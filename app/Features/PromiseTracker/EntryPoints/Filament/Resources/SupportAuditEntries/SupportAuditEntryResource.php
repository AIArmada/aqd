<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAuditEntries;

use App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAuditEntries\Pages\ManageSupportAuditEntries;
use App\Features\PromiseTracker\Models\SupportAuditEntry;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SupportAuditEntryResource extends Resource
{
    #[\Override]
    protected static ?string $model = SupportAuditEntry::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('staff.support');
    }

    public static function getModelLabel(): string
    {
        return __('staff.support_audit_entry');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staff.support_audit_entries');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('action')->label(__('staff.action'))->searchable(),
                TextColumn::make('actor.name')->label(__('staff.actor'))->placeholder(__('app.deleted_account')),
                TextColumn::make('supportCase.subject')->label(__('staff.case'))->limit(60),
                TextColumn::make('metadata.resource')->label(__('staff.viewed_data')),
                TextColumn::make('metadata.status')->label(__('staff.status')),
                TextColumn::make('created_at')->label(__('staff.created_at'))->dateTime()->sortable(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSupportAuditEntries::route('/')];
    }
}
