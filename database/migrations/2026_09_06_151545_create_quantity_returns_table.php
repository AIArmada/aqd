<?php

declare(strict_types=1);

use App\Features\Aqd\Domain\Enums\MovementStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quantity_returns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('obligation_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->date('occurred_on');
            $table->string('note', 4000)->nullable();
            $table->string('status', 20)->default(MovementStatus::Confirmed->value);
            $table->string('void_reason')->nullable();
            $table->uuid('recorded_by');
            $table->timestamps();
            $table->index(['obligation_id', 'occurred_on']);
            $table->index(['obligation_id', 'status']);
        });
        DB::statement('ALTER TABLE quantity_returns ADD CONSTRAINT quantity_returns_quantity_positive CHECK (quantity > 0)');

        DB::statement("ALTER TABLE quantity_returns ADD CONSTRAINT quantity_returns_status_valid CHECK (status IN ('".implode("','", array_column(MovementStatus::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('quantity_returns');
    }
};
