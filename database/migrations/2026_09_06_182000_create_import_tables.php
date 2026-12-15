<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('source_hash', 64);
            $table->string('source', 20)->default('csv');
            $table->string('filename', 255);
            $table->unsignedInteger('row_count')->default(0);
            $table->timestamps();
            $table->index(['profile_id', 'source_hash']);
            $table->index(['profile_id', 'created_by']);
        });

        Schema::create('import_rows', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('import_batch_id')->constrained()->cascadeOnDelete();
            $table->date('occurred_on')->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->text('description')->nullable();
            $table->string('source', 20)->default('csv');
            $table->string('external_reference', 255)->nullable();
            $table->char('row_hash', 64)->nullable();
            $table->unsignedSmallInteger('confidence_bps')->nullable();
            $table->jsonb('unknown_fields')->default('[]');
            $table->string('party_name', 255)->nullable();
            $table->string('direction', 20)->nullable();
            $table->string('locale', 10)->nullable();
            $table->string('status', 30)->default(ImportRowStatus::Pending->value);
            $table->foreignUuid('suggested_obligation_id')->nullable()->constrained('obligations')->nullOnDelete();
            $table->string('suggested_entry', 30)->nullable();
            $table->foreignUuid('matched_movement_id')->nullable()->constrained('money_movements')->nullOnDelete();
            $table->jsonb('allocated_movement_ids')->default('[]');
            $table->jsonb('field_provenance')->default('{}');
            $table->string('original_path', 512)->nullable();
            $table->string('original_quarantine_status', 20)->default('pending');
            $table->string('amount_major', 32)->nullable();
            $table->timestamps();
            $table->index(['import_batch_id', 'status']);
            $table->index(['row_hash']);
        });
        DB::statement("ALTER TABLE import_rows ADD CONSTRAINT import_rows_status_valid CHECK (status IN ('".implode("','", array_column(ImportRowStatus::cases(), 'value'))."'))");
        DB::statement('ALTER TABLE import_rows ADD CONSTRAINT import_rows_amount_positive CHECK (amount_minor IS NULL OR amount_minor > 0)');
        DB::statement("ALTER TABLE import_rows ADD CONSTRAINT import_rows_source_valid CHECK (source IN ('csv','manual','voice','image','pdf','statement'))");
        DB::statement("ALTER TABLE import_batches ADD CONSTRAINT import_batches_source_valid CHECK (source IN ('csv','manual','voice','image','pdf','statement'))");
        DB::statement('ALTER TABLE import_rows ADD CONSTRAINT import_rows_confidence_range CHECK (confidence_bps IS NULL OR confidence_bps BETWEEN 0 AND 10000)');
        DB::statement("ALTER TABLE import_rows ADD CONSTRAINT import_rows_direction_valid CHECK (direction IS NULL OR direction IN ('payable','receivable'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
