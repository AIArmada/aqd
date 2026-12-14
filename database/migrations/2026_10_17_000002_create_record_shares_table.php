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
            $table->timestamps();
            $table->index(['record_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_shares');
    }
};
