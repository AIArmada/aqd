<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->uuid('created_by')->nullable();
            $table->string('title');
            $table->text('note')->nullable();
            $table->string('visibility', 20)->default(RecordVisibility::Private->value);
            $table->boolean('is_archived')->default(false);
            $table->boolean('is_handover_shared')->default(false);
            $table->timestamps();
            $table->index(['profile_id', 'is_archived', 'created_at', 'id']);
        });
        DB::statement("ALTER TABLE records ADD CONSTRAINT records_visibility_valid CHECK (visibility IN ('".implode("','", array_column(RecordVisibility::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('records');
    }
};
