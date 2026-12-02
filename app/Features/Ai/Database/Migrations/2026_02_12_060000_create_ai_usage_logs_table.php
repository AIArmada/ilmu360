<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_budget_mutex', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
        });

        Schema::create('ai_budget_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('operation');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->decimal('estimated_cost_usd', 14, 8);
            $table->decimal('actual_cost_usd', 14, 8)->nullable();
            $table->string('invocation_id')->nullable()->unique();
            $table->string('provider_request_id', 191)->nullable();
            $table->uuid('reconciled_by')->nullable();
            $table->unique(['provider', 'provider_request_id']);
            $table->timestampTz('settled_at')->nullable()->index();
            $table->timestampsTz();
        });

        Schema::create('ai_usage_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('invocation_id')->unique();
            $table->string('operation')->index();
            $table->string('provider')->nullable()->index();
            $table->string('model')->nullable()->index();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('cache_write_input_tokens')->nullable();
            $table->unsignedBigInteger('cache_read_input_tokens')->nullable();
            $table->unsignedBigInteger('reasoning_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->decimal('cost_usd', 14, 8)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->foreignUuid('user_id')->nullable()->index();
            $table->jsonb('meta')->nullable();
            $table->timestamps();

            $table->index('created_at', 'ai_usage_logs_created_at_index');
            $table->index(['provider', 'model'], 'ai_usage_logs_provider_model_index');
            $table->index(['operation', 'created_at'], 'ai_usage_logs_operation_created_at_index');
        });
    }
};
