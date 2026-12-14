<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_ownership_offers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->unique()->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('offered_by')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('recipient_member_id')->constrained('profile_members')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['recipient_member_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_ownership_offers');
    }
};
