<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('obligation_recurrences', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->string('frequency', 20);
            $table->unsignedInteger('interval_count');
            $table->string('due_adjustment', 20)->default(DueAdjustment::None->value);
            $table->unsignedBigInteger('occurrence_amount_minor');
            $table->string('currency', 3);
            $table->date('start_on');
            $table->date('end_on')->nullable();
            $table->unsignedInteger('generated_through_sequence')->default(0);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE obligation_recurrences ADD CONSTRAINT obligation_recurrences_frequency_valid CHECK (frequency IN ('".implode("','", array_column(RecurrenceFrequency::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE obligation_recurrences ADD CONSTRAINT obligation_recurrences_due_adjustment_valid CHECK (due_adjustment IN ('".implode("','", array_column(DueAdjustment::cases(), 'value'))."'))");
        DB::statement('ALTER TABLE obligation_recurrences ADD CONSTRAINT obligation_recurrences_interval_valid CHECK (interval_count BETWEEN 1 AND 12)');
        DB::statement('ALTER TABLE obligation_recurrences ADD CONSTRAINT obligation_recurrences_window_valid CHECK (end_on IS NULL OR end_on >= start_on)');
    }

    public function down(): void
    {
        Schema::dropIfExists('obligation_recurrences');
    }
};
