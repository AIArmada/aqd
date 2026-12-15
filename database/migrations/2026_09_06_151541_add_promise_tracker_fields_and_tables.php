<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_subjects', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->string('currency', 3);
        });

        Schema::create('quantity_subjects', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->string('name', 255);
            $table->decimal('total', 18, 4);
            $table->string('unit', 60);
            $table->boolean('is_fractionable');
        });

        Schema::create('commitment_subjects', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->text('done_criteria');
            $table->timestamp('completed_at')->nullable();
            $table->text('completion_note')->nullable();
        });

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

        Schema::create('activity_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->uuid('actor_user_id')->nullable();
            $table->string('subject_type', 120);
            $table->uuid('subject_id');
            $table->string('action', 80);
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->timestamp('occurred_at');
            $table->index(['subject_type', 'subject_id']);
            $table->index(['profile_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_entries');
        Schema::dropIfExists('quantity_returns');
        Schema::dropIfExists('money_movements');
        Schema::dropIfExists('commitment_subjects');
        Schema::dropIfExists('quantity_subjects');
        Schema::dropIfExists('money_subjects');
    }
};
