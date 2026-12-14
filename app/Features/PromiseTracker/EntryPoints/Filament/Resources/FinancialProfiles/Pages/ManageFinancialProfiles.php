<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\FinancialProfiles\Pages;

use App\Features\PromiseTracker\EntryPoints\Filament\Resources\FinancialProfiles\FinancialProfileResource;
use Filament\Resources\Pages\ManageRecords;

class ManageFinancialProfiles extends ManageRecords
{
    #[\Override]
    protected static string $resource = FinancialProfileResource::class;
}
