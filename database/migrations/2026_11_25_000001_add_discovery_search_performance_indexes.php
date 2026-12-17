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
        DB::statement('CREATE INDEX IF NOT EXISTS events_title_trgm_idx ON events USING gin (lower(title) gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS events_title_direct_trgm_idx ON events USING gin (title gin_trgm_ops)');

        $grammar = DB::connection()->getQueryGrammar();
        $occurrencesTable = $grammar->wrapTable((string) config('events.database.tables.event_occurrences', 'event_occurrences'));
        $sessionsTable = $grammar->wrapTable((string) config('events.database.tables.event_sessions', 'event_sessions'));
        DB::statement("CREATE INDEX IF NOT EXISTS event_occurrences_title_direct_trgm_idx ON {$occurrencesTable} USING gin (title gin_trgm_ops)");
        DB::statement("CREATE INDEX IF NOT EXISTS event_sessions_title_direct_trgm_idx ON {$sessionsTable} USING gin (title gin_trgm_ops)");
        DB::statement('CREATE INDEX IF NOT EXISTS persons_searchable_name_trgm_idx ON persons USING gin (lower(searchable_name) gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS persons_name_trgm_idx ON persons USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS persons_middle_name_trgm_idx ON persons USING gin (middle_name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS persons_family_name_trgm_idx ON persons USING gin (family_name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS references_title_trgm_idx ON "references" USING gin (lower(title) gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS venues_name_trgm_idx ON venues USING gin (lower(name) gin_trgm_ops)');

        $involvementsTable = (string) config('events.database.tables.event_involvements', 'event_involvements');
        $timeExpressionsTable = (string) config('events.database.tables.event_time_expressions', 'event_time_expressions');

        $this->addIndex($involvementsTable, ['updated_at'], 'event_involvements_updated_at_idx');
        $this->addIndex($timeExpressionsTable, ['event_id', 'anchor_type'], 'event_time_expressions_event_anchor_type_idx');
        $this->addIndex($timeExpressionsTable, ['event_occurrence_id', 'anchor_type'], 'event_time_expressions_occ_anchor_type_idx');
    }

    /**
     * @param  list<string>  $columns
     */
    private function addIndex(string $table, array $columns, string $indexName): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName): void {
            $blueprint->index($columns, $indexName);
        });
    }
};
