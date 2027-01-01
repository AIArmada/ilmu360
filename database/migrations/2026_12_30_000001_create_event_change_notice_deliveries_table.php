<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_change_notice_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('announcement_id')->index();
            $table->uuid('event_id')->index();
            $table->string('owner_type')->nullable();
            $table->uuid('owner_id')->nullable();
            $table->string('kind', 32);
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at')->nullable()->index();
            $table->timestampTz('dispatched_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->unique(['announcement_id', 'kind']);
        });
    }
};
