<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_shares', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_id')->constrained('records')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->uuid('created_by');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledged_name')->nullable();
            $table->char('acknowledged_hash', 64)->nullable();
            $table->jsonb('acknowledged_snapshot')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->foreignUuid('disputed_obligation_id')->nullable()->constrained('obligations')->restrictOnDelete();
            $table->string('disputed_name')->nullable();
            $table->text('dispute_note')->nullable();
            $table->foreignUuid('recipient_party_id')->nullable()->constrained('parties')->restrictOnDelete();
            $table->string('recipient_name')->nullable();
            $table->timestamp('last_accessed_at')->nullable();
            $table->unsignedInteger('access_count')->default(0);
            $table->string('disputed_aspect', 20)->nullable();
            $table->unsignedBigInteger('disputed_amount_minor')->nullable();
            $table->char('disputed_currency', 3)->nullable();
            $table->date('disputed_claimed_on')->nullable();
            $table->string('verification_level', 20)->default('claimed');
            $table->string('recipient_email_snapshot')->nullable();
            $table->char('verification_code_hash', 64)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->unsignedInteger('verification_attempts')->default(0);
            $table->unsignedInteger('verification_resends')->default(0);
            $table->unsignedInteger('verification_generation')->default(0);
            $table->timestamp('verification_window_started_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('disputed_resolved_at')->nullable();
            $table->foreignUuid('disputed_resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('dispute_resolution_note')->nullable();
            $table->timestamps();
            $table->index(['record_id', 'revoked_at']);
        });
        DB::statement("ALTER TABLE record_shares ADD CONSTRAINT record_shares_disputed_aspect_valid CHECK (disputed_aspect IS NULL OR disputed_aspect IN ('obligation','amount','date','terms'))");
        DB::statement("ALTER TABLE record_shares ADD CONSTRAINT record_shares_verification_valid CHECK (verification_level IN ('claimed','verified'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('record_shares');
    }
};
