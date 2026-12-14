<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parties', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('private_owner_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('display_name', 255);
            $table->string('status', 24)->default('active');
            $table->timestamps();
            $table->index(['profile_id', 'private_owner_id', 'status', 'display_name']);
        });
        DB::statement("ALTER TABLE parties ADD CONSTRAINT parties_kind_valid CHECK (kind IN ('".implode("','", array_column(PartyKind::cases(), 'value'))."'))");
        DB::statement("ALTER TABLE parties ADD CONSTRAINT parties_status_valid CHECK (status IN ('".implode("','", array_column(PartyStatus::cases(), 'value'))."'))");
        DB::statement("CREATE UNIQUE INDEX parties_profile_display_name_active_unique ON parties (profile_id, LOWER(display_name)) WHERE status = 'active' AND private_owner_id IS NULL");
        DB::statement("CREATE UNIQUE INDEX parties_private_display_name_active_unique ON parties (profile_id, private_owner_id, LOWER(display_name)) WHERE status = 'active' AND private_owner_id IS NOT NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('parties');
    }
};
