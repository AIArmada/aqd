<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quantity_subjects', function (Blueprint $table): void {
            $table->uuid('obligation_id')->primary();
            $table->foreign('obligation_id')->references('id')->on('obligations')->cascadeOnDelete();
            $table->string('name', 255);
            $table->decimal('total', 18, 4);
            $table->string('unit', 60);
            $table->boolean('is_fractionable');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quantity_subjects');
    }
};
