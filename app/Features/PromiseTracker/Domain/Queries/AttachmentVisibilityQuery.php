<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use Illuminate\Database\Eloquent\Builder;

final class AttachmentVisibilityQuery
{
    /**
     * @param  Builder<Record>  $recordIds
     * @return Builder<Attachment>
     */
    public function forRecords(FinancialProfile $profile, Builder $recordIds, bool $includeProfileAttachments = true): Builder
    {
        $obligationIds = Obligation::query()->whereIn('record_id', clone $recordIds)->select('obligations.id');
        $movementIds = MoneyMovement::query()->whereIn('obligation_id', clone $obligationIds)->select('money_movements.id');
        $returnIds = QuantityReturn::query()->whereIn('obligation_id', clone $obligationIds)->select('quantity_returns.id');

        return Attachment::query()->where('attachments.profile_id', $profile->getKey())
            ->where(function (Builder $query) use ($profile, $recordIds, $obligationIds, $movementIds, $returnIds, $includeProfileAttachments): void {
                if ($includeProfileAttachments) {
                    $query->where(function (Builder $parent) use ($profile): void {
                        $parent->where('attachable_type', (new FinancialProfile)->getMorphClass())
                            ->where('attachable_id', $profile->getKey());
                    });
                }
                $query->orWhere(function (Builder $parent) use ($recordIds): void {
                    $parent->where('attachable_type', (new Record)->getMorphClass())
                        ->whereIn('attachable_id', clone $recordIds);
                })->orWhere(function (Builder $parent) use ($obligationIds): void {
                    $parent->where('attachable_type', (new Obligation)->getMorphClass())
                        ->whereIn('attachable_id', clone $obligationIds);
                })->orWhere(function (Builder $parent) use ($movementIds): void {
                    $parent->where('attachable_type', (new MoneyMovement)->getMorphClass())
                        ->whereIn('attachable_id', clone $movementIds);
                })->orWhere(function (Builder $parent) use ($returnIds): void {
                    $parent->where('attachable_type', (new QuantityReturn)->getMorphClass())
                        ->whereIn('attachable_id', clone $returnIds);
                });
            });
    }
}
