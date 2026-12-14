<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAuditEntries\Pages;

use App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAuditEntries\SupportAuditEntryResource;
use Filament\Resources\Pages\ManageRecords;

class ManageSupportAuditEntries extends ManageRecords
{
    #[\Override]
    protected static string $resource = SupportAuditEntryResource::class;
}
