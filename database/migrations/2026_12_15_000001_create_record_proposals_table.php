<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_id')->constrained('records')->cascadeOnDelete();
            $table->foreignUuid('obligation_id')->constrained('obligations')->cascadeOnDelete();
            $table->string('origin', 20);
            $table->foreignUuid('originator_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('originator_share_id')->nullable()->constrained('record_shares')->restrictOnDelete();
            $table->string('originator_name', 255);
            $table->foreignUuid('recipient_party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('kind', 40);
            $table->string('status', 30)->default(ProposalStatus::Draft->value);
            $table->jsonb('terms');
            $table->char('terms_hash', 64);
            $table->text('rationale')->nullable();
            $table->unsignedInteger('version');
            $table->uuid('supersedes_id')->nullable();
            $table->timestamp('expires_at');
            $table->string('responded_name', 255)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->index(['record_id', 'created_at']);
            $table->index(['obligation_id', 'status']);
            $table->index(['originator_share_id', 'status']);
        });
        Schema::table('record_proposals', function (Blueprint $table): void {
            $table->foreign('supersedes_id')->references('id')->on('record_proposals')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE record_proposals ADD CONSTRAINT record_proposals_kind_valid CHECK (kind IN ('".implode("','", array_column(ProposalKind::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE record_proposals ADD CONSTRAINT record_proposals_status_valid CHECK (status IN ('".implode("','", array_column(ProposalStatus::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE record_proposals ADD CONSTRAINT record_proposals_origin_valid CHECK (origin IN ('".implode("','", array_column(ProposalOrigin::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE record_proposals ADD CONSTRAINT record_proposals_originator_valid CHECK ((origin = 'profile' AND originator_user_id IS NOT NULL AND originator_share_id IS NULL) OR (origin = 'guest' AND originator_user_id IS NULL AND originator_share_id IS NOT NULL))");
        DB::statement('ALTER TABLE record_proposals ADD CONSTRAINT record_proposals_version_positive CHECK (version >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('record_proposals');
    }
};
