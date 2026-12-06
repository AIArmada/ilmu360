<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_models', function (Blueprint $table) {
            $table->id();

            $table->string('key', 40);
            $table->string('model');
            $table->jsonb('values');

            $table->timestamps();

            $table->unique(['model', 'key']);
        });

        Schema::create('account_inbox_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->unsignedInteger('row_count');
            $table->timestampTz('created_at');
            $table->timestampTz('consumed_at')->nullable();

            $table->index(['created_at', 'id']);
        });

        Schema::create('account_inbox_snapshot_chunks', function (Blueprint $table): void {
            $table->uuid('snapshot_id');
            $table->unsignedInteger('position');
            $table->jsonb('payload');

            $table->primary(['snapshot_id', 'position']);
        });
    }
};
