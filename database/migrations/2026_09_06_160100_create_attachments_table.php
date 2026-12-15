<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\EvidenceProvenance;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->string('attachable_type', 120);
            $table->uuid('attachable_id');
            $table->text('disk_path')->nullable();
            $table->text('link_url')->nullable();
            $table->string('original_name', 255);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('category', 30);
            $table->char('content_hash', 64)->nullable();
            $table->string('provenance', 30)->default(EvidenceProvenance::SupportingDocument->value);
            $table->boolean('is_shared')->default(false);
            $table->string('quarantine_status', 20)->default(QuarantineStatus::SignatureChecked->value);
            $table->uuid('recorded_by');
            $table->timestamp('created_at');
            $table->timestamp('deleted_at')->nullable();
            $table->index(['attachable_type', 'attachable_id']);
            $table->index(['profile_id', 'created_at']);
            $table->index(['profile_id', 'content_hash']);
        });

        DB::statement('ALTER TABLE attachments ADD CONSTRAINT attachments_single_source CHECK ((disk_path IS NOT NULL) <> (link_url IS NOT NULL))');
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_category_valid CHECK (category IN ('".implode("','", array_column(AttachmentCategory::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_provenance_valid CHECK (provenance IN ('".implode("','", array_column(EvidenceProvenance::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_quarantine_valid CHECK (quarantine_status IN ('".implode("','", array_column(QuarantineStatus::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
