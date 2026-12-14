<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('commerce-support.database.tables.currencies', 'currencies'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('code', 3)->unique();
            $table->string('name');
            $table->string('symbol')->nullable();
            $table->string('symbol_native')->nullable();
            $table->unsignedTinyInteger('precision')->default(2);
            $table->boolean('symbol_first')->nullable();
            $table->string('decimal_mark', 1)->nullable();
            $table->string('thousands_separator', 1)->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('commerce-support.database.tables.currencies', 'currencies'));
    }
};
