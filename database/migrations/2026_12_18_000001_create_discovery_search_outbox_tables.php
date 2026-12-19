<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('discovery_search_outbox')) {
            Schema::create('discovery_search_outbox', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('surface', 32);
                $table->string('record_id', 64);
                $table->string('operation', 16)->default('upsert');
                $table->string('document_revision', 64)->nullable();
                $table->string('status', 16)->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestampTz('available_at')->nullable();
                $table->uuid('lease_token')->nullable();
                $table->timestampTz('lease_expires_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestampTz('failed_at')->nullable();
                $table->timestampTz('completed_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'available_at', 'created_at'], 'discovery_search_outbox_claim_idx');
                $table->index(['surface', 'record_id', 'status'], 'discovery_search_outbox_document_idx');
                $table->index(['surface', 'status', 'created_at']);
            });
        }

        if (! Schema::hasTable('discovery_search_alias_states')) {
            Schema::create('discovery_search_alias_states', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('surface', 32)->unique();
                $table->string('current_collection');
                $table->timestampTz('rolled_back_at')->nullable();
                $table->string('previous_collection')->nullable();
                $table->timestamps();
            });
        }
    }
};
