<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\ApiTokenAbility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('token_hash', 64)->unique();
            $table->jsonb('abilities')->default(json_encode([
                ApiTokenAbility::Read->value,
                ApiTokenAbility::Write->value,
            ], JSON_THROW_ON_ERROR));
            $table->timestampTz('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['profile_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_tokens');
    }
};
