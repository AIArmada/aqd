<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commitment_subjects', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->text('done_criteria');
            $table->timestamp('completed_at')->nullable();
            $table->text('completion_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commitment_subjects');
    }
};
