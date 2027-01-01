<?php

declare(strict_types=1);

use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $submissionsTable = (new (ModelResolver::submissionClass()))->getTable();
        $eventsTable = (new (ModelResolver::eventClass()))->getTable();
        $occurrencesTable = (new (ModelResolver::occurrenceClass()))->getTable();
        $approvalRequestsTable = (new (ModelResolver::approvalRequestClass()))->getTable();
        $submissionMorph = (new (ModelResolver::submissionClass()))->getMorphClass();

        $grammar = DB::getQueryGrammar();
        $submissions = $grammar->wrapTable($submissionsTable);
        $events = $grammar->wrapTable($eventsTable);
        $occurrences = $grammar->wrapTable($occurrencesTable);
        $approvalRequests = $grammar->wrapTable($approvalRequestsTable);

        DB::statement(<<<SQL
            UPDATE {$submissions} AS es
            SET submission_data = COALESCE(es.submission_data, '{}'::jsonb) || jsonb_build_object(
                'submission_kind',
                CASE
                    WHEN es.event_session_id IS NOT NULL THEN 'session'
                    WHEN es.event_occurrence_id IS NOT NULL
                        AND EXISTS (
                            SELECT 1 FROM {$events} AS e
                            WHERE e.id = es.event_id AND e.status = 'approved'
                        )
                        AND (
                            jsonb_exists(COALESCE(es.submission_data, '{}'::jsonb), 'schedule_change')
                            OR EXISTS (
                                SELECT 1 FROM {$occurrences} AS eo
                                WHERE eo.id = es.event_occurrence_id AND eo.status = 'draft'
                            )
                        )
                    THEN 'occurrence'
                    ELSE 'event'
                END
            )
            WHERE es.submission_data IS NULL
                OR NOT jsonb_exists(es.submission_data, 'submission_kind')
                OR NULLIF(es.submission_data ->> 'submission_kind', '') IS NULL
            SQL);

        DB::statement(<<<SQL
            UPDATE {$approvalRequests} AS ar
            SET status = 'cancelled', updated_at = now()
            WHERE ar.status = 'pending'
                AND ar.approvable_type = ?
                AND NOT EXISTS (
                    SELECT 1
                    FROM {$submissions} AS es
                    INNER JOIN {$events} AS e ON e.id = es.event_id
                    WHERE es.id = ar.approvable_id
                        AND es.status = 'pending'
                        AND (
                            (es.submission_data ->> 'submission_kind' = 'event' AND e.status = 'pending')
                            OR (es.submission_data ->> 'submission_kind' = 'occurrence' AND e.status = 'approved')
                        )
                )
            SQL, [$submissionMorph]);

        DB::statement(<<<SQL
            UPDATE {$approvalRequests} AS ar
            SET metadata = COALESCE(ar.metadata, '{}'::jsonb) || jsonb_build_object(
                    'event_id', es.event_id,
                    'submission_kind', es.submission_data ->> 'submission_kind'
                ),
                updated_at = now()
            FROM {$submissions} AS es
            WHERE ar.approvable_type = ?
                AND ar.approvable_id = es.id
                AND ar.status = 'pending'
            SQL, [$submissionMorph]);

        DB::statement(<<<SQL
            INSERT INTO {$approvalRequests} (
                id,
                approvable_type,
                approvable_id,
                requested_by_type,
                requested_by_id,
                status,
                metadata,
                created_at,
                updated_at
            )
            SELECT
                gen_random_uuid(),
                ?,
                es.id,
                es.submitter_type,
                es.submitter_id,
                'pending',
                jsonb_build_object(
                    'event_id', es.event_id,
                    'submission_kind', es.submission_data ->> 'submission_kind'
                ),
                now(),
                now()
            FROM {$submissions} AS es
            INNER JOIN {$events} AS e ON e.id = es.event_id
            WHERE es.status = 'pending'
                AND (
                    (es.submission_data ->> 'submission_kind' = 'event' AND e.status = 'pending')
                    OR (es.submission_data ->> 'submission_kind' = 'occurrence' AND e.status = 'approved')
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM {$approvalRequests} AS ar
                    WHERE ar.approvable_type = ?
                        AND ar.approvable_id = es.id
                        AND ar.status = 'pending'
                )
            SQL, [$submissionMorph, $submissionMorph]);
    }
};
