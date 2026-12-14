<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_periods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedBigInteger('income_minor');
            $table->unsignedBigInteger('essential_minor');
            $table->unsignedBigInteger('reserve_minor');
            $table->string('currency', 3);
            $table->timestamps();
            $table->unique(['profile_id', 'starts_on', 'ends_on']);
        });

        Schema::create('repayment_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('budget_period_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('generated_by')->constrained('users')->cascadeOnDelete();
            $table->string('status', 30)->default(PlanStatus::Draft->value);
            $table->string('strategy', 30)->default(PlanStrategy::DueDate->value);
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
            $table->index(['budget_period_id', 'generated_by', 'status']);
        });
        DB::statement("ALTER TABLE repayment_plans ADD CONSTRAINT repayment_plans_status_valid CHECK (status IN ('".implode("','", array_column(PlanStatus::cases(), 'value'))."'))");
        DB::statement("CREATE UNIQUE INDEX repayment_plans_one_active_per_period_and_user ON repayment_plans (budget_period_id, generated_by) WHERE status = '".PlanStatus::Active->value."'");
        DB::statement("ALTER TABLE repayment_plans ADD CONSTRAINT repayment_plans_strategy_valid CHECK (strategy IN ('".implode("','", array_column(PlanStrategy::cases(), 'value'))."'))");

        Schema::create('plan_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('repayment_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('obligation_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('planned_minor');
            $table->timestamps();
            $table->unique(['repayment_plan_id', 'obligation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_allocations');
        Schema::dropIfExists('repayment_plans');
        Schema::dropIfExists('budget_periods');
    }
};
