<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('financial_profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('nominated_by')->constrained('users')->cascadeOnDelete();
            $table->string('name', 255);
            $table->string('email', 255);
            $table->string('status', 20)->default(TrustedContactStatus::Nominated->value);
            $table->char('verification_code_hash', 64)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->unsignedInteger('verification_attempts')->default(0);
            $table->unsignedInteger('verification_resends')->default(0);
            $table->timestamp('verification_window_started_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->timestamp('review_due_at')->nullable();
            $table->timestamps();
            $table->index(['financial_profile_id', 'status']);
        });
        DB::statement("ALTER TABLE trusted_contacts ADD CONSTRAINT trusted_contacts_status_valid CHECK (status IN ('".implode("','", array_column(TrustedContactStatus::cases(), 'value'))."'))");
        DB::statement("CREATE UNIQUE INDEX trusted_contacts_active_email_unique ON trusted_contacts (financial_profile_id, lower(email)) WHERE status <> 'revoked'");
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_contacts');
    }
};
