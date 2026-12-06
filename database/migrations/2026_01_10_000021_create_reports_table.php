<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('reportable_type')->index();
            $table->uuid('reportable_id')->index();
            $table->string('reporter_type')->nullable()->index();
            $table->uuid('reporter_id')->nullable()->index();
            $table->string('reporter_fingerprint', 128)->nullable()->index();
            $table->string('report_type')->index();
            $table->string('status')->index();
            $table->string('severity')->index();
            $table->string('title')->nullable();
            $table->text('message')->nullable();
            $table->string('reviewed_by_type')->nullable()->index();
            $table->uuid('reviewed_by_id')->nullable()->index();
            $table->timestampTz('reported_at')->nullable();
            $table->timestampTz('triaged_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('dismissed_at')->nullable();
            $table->timestampTz('last_state_change_at')->nullable();
            $table->text('resolution')->nullable();
            $table->text('internal_notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['reportable_type', 'reportable_id']);
            $table->index(['reporter_type', 'reporter_id']);
            $table->index(['reviewed_by_type', 'reviewed_by_id']);
        });
    }
};
