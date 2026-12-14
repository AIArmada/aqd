<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAccessGrants\Pages;

use App\Features\PromiseTracker\EntryPoints\Filament\Resources\SupportAccessGrants\SupportAccessGrantResource;
use Filament\Resources\Pages\ManageRecords;

class ManageSupportAccessGrants extends ManageRecords
{
    #[\Override]
    protected static string $resource = SupportAccessGrantResource::class;
}
