<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Support\Facades\DB;
use LogicException;

final class OutstandingQuantity
{
    /** @return array{total: numeric-string, returned: numeric-string, remaining: numeric-string} */
    public function forObligation(Obligation $obligation): array
    {
        $obligation->loadMissing('quantitySubject');

        if ($obligation->quantitySubject === null) {
            throw new LogicException('Quantity obligations must have a quantity subject.');
        }

        $total = $this->numericQuantity((string) $obligation->quantitySubject->total);
        $sum = DB::table('quantity_returns')
            ->where('obligation_id', $obligation->getKey())
            ->where('status', MovementStatus::Confirmed->value)
            ->sum('quantity');
        $returned = bcadd('0', $this->numericQuantity((string) $sum), 4);

        return [
            'total' => $total,
            'returned' => $returned,
            'remaining' => bcsub($total, $returned, 4),
        ];
    }

    /** @return numeric-string */
    private function numericQuantity(string $quantity): string
    {
        if (! is_numeric($quantity)) {
            throw new LogicException('Quantity values must be numeric.');
        }

        return $quantity;
    }
}
