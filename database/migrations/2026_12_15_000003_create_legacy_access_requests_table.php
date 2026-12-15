<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_access_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('financial_profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('trusted_contact_id')->constrained('trusted_contacts')->restrictOnDelete();
            $table->string('status', 20)->default(LegacyAccessStatus::Requested->value);
            $table->text('reason');
            $table->string('proof_reference', 255);
            $table->char('verification_code_hash', 64)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->unsignedInteger('verification_attempts')->default(0);
            $table->unsignedInteger('verification_resends')->default(0);
            $table->timestamp('verification_window_started_at')->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['financial_profile_id', 'status']);
            $table->index(['trusted_contact_id', 'status']);
        });
        DB::statement("ALTER TABLE legacy_access_requests ADD CONSTRAINT legacy_access_requests_status_valid CHECK (status IN ('".implode("','", array_column(LegacyAccessStatus::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_access_requests');
    }
};
