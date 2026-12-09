<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('discovery_projection_outbox')) {
            Schema::create('discovery_projection_outbox', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('event_id');
                $table->bigInteger('revision');
                $table->string('status')->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->uuid('claim_token')->nullable();
                $table->timestampTz('claimed_at')->nullable();
                $table->timestampTz('available_at')->nullable();
                $table->timestampTz('completed_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestampsTz();

                $table->index(['status', 'available_at'], 'discovery_projection_outbox_claim_idx');
                $table->index('event_id', 'discovery_projection_outbox_event_idx');
            });
        }
    }
};
