<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_discovery_projections', function (Blueprint $table): void {
            if (! Schema::hasColumn('event_discovery_projections', 'title_search_text')) {
                $table->text('title_search_text')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'institution_search_text')) {
                $table->text('institution_search_text')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'reference_search_text')) {
                $table->text('reference_search_text')->nullable();
            }
        });
    }
};
