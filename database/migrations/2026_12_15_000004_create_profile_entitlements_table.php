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
        Schema::create('profile_entitlements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('financial_profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->string('tier', 20)->default(EntitlementTier::Free->value);
            $table->string('status', 20)->default(EntitlementStatus::Active->value);
            $table->timestamp('current_period_ends_at')->nullable();
            $table->string('provider_reference', 255)->nullable();
            $table->timestamps();
            $table->unique('financial_profile_id');
        });
        DB::statement("ALTER TABLE profile_entitlements ADD CONSTRAINT profile_entitlements_tier_valid CHECK (tier IN ('".implode("','", array_column(EntitlementTier::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE profile_entitlements ADD CONSTRAINT profile_entitlements_status_valid CHECK (status IN ('".implode("','", array_column(EntitlementStatus::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_entitlements');
    }
};
