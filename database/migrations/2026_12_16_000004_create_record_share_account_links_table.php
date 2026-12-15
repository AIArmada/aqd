<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_share_account_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_share_id')->constrained('record_shares')->cascadeOnDelete();
            $table->foreignUuid('record_id')->constrained('records')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('recipient_party_id')->constrained('parties')->restrictOnDelete();
            $table->string('email_snapshot');
            $table->timestamp('consented_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['record_share_id', 'user_id']);
            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_share_account_links');
    }
};
