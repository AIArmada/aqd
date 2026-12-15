<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('obligations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_id')->constrained('records')->cascadeOnDelete();
            $table->string('direction', 20);
            $table->string('title');
            $table->date('due_on')->nullable();
            $table->string('status', 30)->default('open');
            $table->string('closure_reason', 30)->nullable();
            $table->string('subject_type', 20)->default('money');
            $table->string('kind', 20)->default('fixed');
            $table->timestamp('activated_at')->nullable();
            $table->text('activation_note')->nullable();
            $table->uuid('parent_obligation_id')->nullable();
            $table->unsignedInteger('occurrence_sequence')->nullable();
            $table->date('pause_until_on')->nullable();
            $table->timestamps();
            $table->index(['record_id', 'direction', 'status']);
            $table->index(['record_id', 'status', 'due_on']);
            $table->index(['status', 'pause_until_on']);
            $table->unique(['parent_obligation_id', 'occurrence_sequence']);
        });
        Schema::table('obligations', function (Blueprint $table): void {
            $table->foreign('parent_obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE obligations ADD CONSTRAINT obligations_kind_valid CHECK (kind IN ('".implode("','", array_column(ObligationKind::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE obligations ADD CONSTRAINT obligations_direction_valid CHECK (direction IN ('".implode("','", array_column(Direction::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE obligations ADD CONSTRAINT obligations_status_valid CHECK (status IN ('".implode("','", array_column(ObligationStatus::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE obligations ADD CONSTRAINT obligations_closure_reason_valid CHECK (closure_reason IS NULL OR closure_reason IN ('".implode("','", array_column(ClosureReason::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE obligations ADD CONSTRAINT obligations_subject_type_valid CHECK (subject_type IN ('".implode("','", array_column(SubjectType::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('obligations');
    }
};
