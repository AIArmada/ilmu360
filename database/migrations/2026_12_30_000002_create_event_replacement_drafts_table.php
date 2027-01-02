<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_replacement_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('source_event_id')->index();
            $table->uuid('draft_event_id')->index();
            $table->uuid('requested_by_id');
            $table->string('idempotency_key', 191);
            $table->timestampsTz();

            $table->unique(['source_event_id', 'idempotency_key']);
        });
    }
};
