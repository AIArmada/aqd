<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('base_currency', 3);
            $table->string('country_code', 2)->nullable();
            $table->string('timezone')->default('UTC');
            $table->boolean('interest_free_mode')->default(true);
            $table->boolean('show_hijri')->default(false);
            $table->boolean('is_archived')->default(false);
            $table->timestamps();
            $table->index(['owner_user_id', 'is_archived']);
        });
        DB::statement("ALTER TABLE financial_profiles ADD CONSTRAINT financial_profiles_country_code_format CHECK (country_code ~ '^[A-Z]{2}
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_profiles');
    }
};
)");
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_profiles');
    }
};
