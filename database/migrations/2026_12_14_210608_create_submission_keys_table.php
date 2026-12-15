<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 64);
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('action', 64);
            $table->char('request_hash', 64);
            $table->jsonb('result')->nullable();
            $table->timestamps();
            $table->unique(['profile_id', 'user_id', 'action', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_keys');
    }
};
