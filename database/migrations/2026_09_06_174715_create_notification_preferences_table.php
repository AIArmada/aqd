<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('commerce-support.database.tables.notification_preferences', 'notification_preferences'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('user_type')->index();
            $table->uuid('user_id')->index();
            $table->string('category')->nullable()->index();
            $table->string('channel')->index();
            $table->boolean('is_enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('digest_frequency')->default('instant')->index();
            $table->time('digest_delivery_time')->nullable();
            $table->jsonb('channels_ordering')->nullable();
            $table->jsonb('fallback_channels')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestampsTz();
            $table->unique(['user_type', 'user_id', 'category', 'channel'], 'notification_preferences_owner_category_channel_unique');
            $table->index(['user_type', 'user_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('commerce-support.database.tables.notification_preferences', 'notification_preferences'));
    }
};
