<?php

declare(strict_types=1);

use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('obligation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('entry', 30);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->date('occurred_on');
            $table->string('status', 20)->default('confirmed');
            $table->string('void_reason')->nullable();
            $table->string('note', 4000)->nullable();
            $table->string('period_key')->nullable();
            $table->string('source_reference', 255)->nullable();
            $table->string('verification_level', 30)->default('unverified');
            $table->jsonb('calculation')->nullable();
            $table->uuid('linked_movement_id')->nullable();
            $table->uuid('recorded_by')->nullable();
            $table->timestamps();
            $table->index(['obligation_id', 'status', 'currency']);
            $table->index(['obligation_id', 'occurred_on']);
            $table->index(['obligation_id', 'party_id']);
        });
        Schema::table('money_movements', function (Blueprint $table): void {
            $table->foreign('linked_movement_id')->references('id')->on('money_movements')->nullOnDelete();
        });
        DB::statement('ALTER TABLE money_movements ADD CONSTRAINT money_movements_amount_positive CHECK (amount_minor > 0)');
        DB::statement('CREATE UNIQUE INDEX money_movements_period_key_unique ON money_movements (period_key) WHERE period_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX money_movements_linked_movement_unique ON money_movements (linked_movement_id) WHERE linked_movement_id IS NOT NULL');

        DB::statement("ALTER TABLE money_movements ADD CONSTRAINT money_movements_entry_valid CHECK (entry IN ('".implode("','", array_column(MoneyEntry::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE money_movements ADD CONSTRAINT money_movements_status_valid CHECK (status IN ('".implode("','", array_column(MovementStatus::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE money_movements ADD CONSTRAINT money_movements_verification_valid CHECK (verification_level IN ('unverified','reported','mutually_confirmed','external_verified'))");
        DB::statement("CREATE UNIQUE INDEX money_movements_source_reference_unique ON money_movements (obligation_id, source_reference, amount_minor, currency, occurred_on) WHERE source_reference IS NOT NULL AND status <> 'voided'");
    }

    public function down(): void
    {
        Schema::dropIfExists('money_movements');
    }
};
