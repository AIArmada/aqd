<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evidence_disposals', function (Blueprint $table): void {
            $table->text('disk_path')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evidence_disposals');
    }
};
