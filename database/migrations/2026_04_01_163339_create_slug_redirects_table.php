<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slug_redirects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('redirectable_type');
            $table->uuid('redirectable_id');
            $table->string('source_slug');
            $table->string('source_path', 2048);
            $table->string('destination_slug');
            $table->string('destination_path', 2048);
            $table->timestampTz('first_visited_at')->nullable();
            $table->timestampTz('last_redirected_at')->nullable();
            $table->unsignedBigInteger('redirect_count')->default(0);
            $table->timestampsTz();

            $table->index(['redirectable_type', 'redirectable_id'], 'slug_redirects_redirectable_index');
            $table->index('destination_path', null, 'hash');
        });

        DB::statement('ALTER TABLE slug_redirects ADD CONSTRAINT slug_redirects_source_path_excl EXCLUDE USING hash (source_path WITH =)');
    }
};
