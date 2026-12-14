<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_parties', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_id')->constrained('records')->cascadeOnDelete();
            $table->foreignUuid('party_id')->constrained()->cascadeOnDelete();
            $table->string('role', 40);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->unique(['record_id', 'party_id', 'role']);
            $table->index(['record_id', 'role']);
            $table->index('party_id');
        });
        DB::statement("ALTER TABLE record_parties ADD CONSTRAINT record_parties_role_valid CHECK (role IN ('".implode("','", array_column(PartyRole::cases(), 'value'))."'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('record_parties');
    }
};
