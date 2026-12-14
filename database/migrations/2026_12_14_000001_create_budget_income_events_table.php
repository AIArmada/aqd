<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_income_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('budget_period_id')->constrained()->cascadeOnDelete();
            $table->date('occurred_on');
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('label', 120)->nullable();
            $table->timestamps();
            $table->index(['budget_period_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_income_events');
    }
};
