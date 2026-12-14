<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Resources\AccountDeletionReviews\Pages;

use App\Features\PromiseTracker\EntryPoints\Filament\Resources\AccountDeletionReviews\AccountDeletionReviewResource;
use Filament\Resources\Pages\ManageRecords;

class ManageAccountDeletionReviews extends ManageRecords
{
    #[\Override]
    protected static string $resource = AccountDeletionReviewResource::class;
}
