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
            if (! Schema::hasColumn('event_discovery_projections', 'venue_id')) {
                $table->uuid('venue_id')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'genders')) {
                $table->jsonb('genders')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'age_groups')) {
                $table->jsonb('age_groups')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'is_muslim_only')) {
                $table->boolean('is_muslim_only')->default(false);
            }

            if (! Schema::hasColumn('event_discovery_projections', 'children_flags')) {
                $table->jsonb('children_flags')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'has_event_url')) {
                $table->boolean('has_event_url')->default(false);
            }

            if (! Schema::hasColumn('event_discovery_projections', 'has_live_url')) {
                $table->boolean('has_live_url')->default(false);
            }

            foreach (['person_in_charge_ids', 'moderator_ids', 'imam_ids', 'khatib_ids', 'bilal_ids'] as $column) {
                if (! Schema::hasColumn('event_discovery_projections', $column)) {
                    $table->jsonb($column)->nullable();
                }
            }
        });
    }
};
