<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('financial_profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->string('event_id', 128);
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('sequence');
            $table->timestamp('occurred_at');
            $table->string('tier', 20);
            $table->string('status', 20);
            $table->timestamp('current_period_ends_at')->nullable();
            $table->string('provider_reference', 255)->nullable();
            $table->boolean('applied')->default(false);
            $table->timestamps();
            $table->unique(['financial_profile_id', 'event_id']);
            $table->index(['financial_profile_id', 'applied', 'sequence', 'occurred_at']);
        });
        DB::statement("ALTER TABLE billing_events ADD CONSTRAINT billing_events_tier_valid CHECK (tier IN ('".implode("','", array_column(EntitlementTier::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE billing_events ADD CONSTRAINT billing_events_status_valid CHECK (status IN ('".implode("','", array_column(EntitlementStatus::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events');
    }
};
