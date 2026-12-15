<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('proposal_id')->constrained('record_proposals')->cascadeOnDelete();
            $table->foreignUuid('party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('name', 255);
            $table->string('level', 20);
            $table->text('channel_note')->nullable();
            $table->timestamp('consented_at');
            $table->foreignUuid('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('origin_share_id')->nullable()->constrained('record_shares')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['proposal_id', 'party_id']);
            $table->index(['proposal_id', 'consented_at']);
        });
        DB::statement("ALTER TABLE proposal_consents ADD CONSTRAINT proposal_consents_level_valid CHECK (level IN ('".implode("','", array_column(ShareVerificationLevel::cases(), 'value'))."'))");
        DB::statement('ALTER TABLE proposal_consents ADD CONSTRAINT proposal_consents_origin_valid CHECK ((origin_share_id IS NOT NULL AND recorded_by_user_id IS NULL) OR (origin_share_id IS NULL AND recorded_by_user_id IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_consents');
    }
};
