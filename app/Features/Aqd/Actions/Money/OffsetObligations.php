<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Money;

use App\Features\Aqd\Actions\Data\OffsetObligationsData;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ConfirmedMovementWriter;
use Illuminate\Support\Facades\DB;

final readonly class OffsetObligations
{
    public function __construct(private ConfirmedMovementWriter $writer) {}

    /** @return array{payable: MoneyMovement, receivable: MoneyMovement} */
    public function handle(User $user, OffsetObligationsData $data, ?string $submissionKey = null): array
    {
        return DB::transaction(fn (): array => $this->writer->offset($user, $data, $submissionKey));
    }
}
