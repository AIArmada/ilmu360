<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_discovery_projections', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->string('status');
            $table->string('visibility');
            $table->timestampTz('published_at')->nullable();
            $table->text('effective_title');
            $table->text('search_text')->nullable();
            $table->tsvector('search_tsv')->nullable();
            $table->uuid('institution_id')->nullable();
            $table->uuid('default_venue_id')->nullable();
            $table->uuid('country_id')->nullable();
            $table->uuid('state_id')->nullable();
            $table->uuid('city_id')->nullable();
            $table->jsonb('area_assignments')->nullable();
            $table->geography('location_point', subtype: 'point')->nullable();
            $table->string('delivery_mode')->nullable();
            $table->jsonb('domain_term_ids')->nullable();
            $table->jsonb('discipline_term_ids')->nullable();
            $table->jsonb('source_term_ids')->nullable();
            $table->jsonb('issue_term_ids')->nullable();
            $table->jsonb('category_term_ids')->nullable();
            $table->jsonb('language_codes')->nullable();
            $table->jsonb('speaker_person_ids')->nullable();
            $table->jsonb('reference_ids')->nullable();
            $table->uuid('venue_id')->nullable();
            $table->jsonb('genders')->nullable();
            $table->jsonb('age_groups')->nullable();
            $table->jsonb('children_flags')->nullable();
            $table->jsonb('person_in_charge_ids')->nullable();
            $table->jsonb('moderator_ids')->nullable();
            $table->jsonb('imam_ids')->nullable();
            $table->jsonb('khatib_ids')->nullable();
            $table->jsonb('bilal_ids')->nullable();
            $table->jsonb('key_people_roles')->nullable();
            $table->boolean('is_muslim_only')->default(false);
            $table->boolean('has_event_url')->default(false);
            $table->boolean('has_live_url')->default(false);
            $table->text('key_people_names')->nullable();
            $table->text('person_in_charge_names')->nullable();
            $table->text('reference_author_names')->nullable();
            $table->text('title_search_text')->nullable();
            $table->text('institution_search_text')->nullable();
            $table->text('reference_search_text')->nullable();
            $table->unsignedInteger('saves_count')->default(0);
            $table->bigInteger('revision');
            $table->timestampsTz();

            $table->index('institution_id', 'event_discovery_projections_institution_idx');
            $table->index('published_at', 'event_discovery_projections_published_idx');
        });

        Schema::create('event_occurrence_discovery', function (Blueprint $table): void {
            $table->uuid('occurrence_id')->primary();
            $table->uuid('event_id');
            $table->string('status');
            $table->string('visibility');
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('effective_end_at')->nullable();
            $table->text('effective_title');
            $table->boolean('is_featured')->default(false);
            $table->string('delivery_mode')->nullable();
            $table->string('timing_mode')->nullable();
            $table->jsonb('prayer_expressions')->nullable();
            $table->uuid('venue_id')->nullable();
            $table->uuid('country_id')->nullable();
            $table->uuid('state_id')->nullable();
            $table->uuid('city_id')->nullable();
            $table->jsonb('area_assignments')->nullable();
            $table->geography('location_point', subtype: 'point')->nullable();
            $table->bigInteger('revision');
            $table->timestampsTz();

            $table->index('event_id', 'event_occurrence_discovery_event_idx');
            $table->index(['status', 'visibility', 'starts_at', 'occurrence_id'], 'event_occurrence_discovery_chronology_idx');
            $table->index(['country_id', 'starts_at', 'occurrence_id'], 'event_occurrence_discovery_country_idx');
            $table->index(['state_id', 'starts_at', 'occurrence_id'], 'event_occurrence_discovery_state_idx');
            $table->index('effective_end_at', 'event_occurrence_discovery_effective_end_idx');
        });

        DB::statement('CREATE INDEX event_occurrence_discovery_location_gist_idx ON event_occurrence_discovery USING gist (location_point)');
        DB::statement('CREATE INDEX event_occurrence_discovery_title_trgm_idx ON event_occurrence_discovery USING gin (lower(effective_title) gin_trgm_ops)');
        DB::statement('CREATE INDEX event_discovery_projections_search_gin_idx ON event_discovery_projections USING gin (search_tsv)');
        DB::statement('CREATE INDEX event_discovery_projections_title_trgm_idx ON event_discovery_projections USING gin (lower(effective_title) gin_trgm_ops)');
    }
};
