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
        $eventMorph = (new (ModelResolver::eventClass()))->getMorphClass();
        $moderationActionsTable = (string) config('moderation.database.tables.moderation_actions', 'moderation_actions');

        $grammar = DB::getQueryGrammar();
        $submissions = $grammar->wrapTable($submissionsTable);
        $events = $grammar->wrapTable($eventsTable);
        $occurrences = $grammar->wrapTable($occurrencesTable);
        $approvalRequests = $grammar->wrapTable($approvalRequestsTable);
        $moderationActions = $grammar->wrapTable($moderationActionsTable);

        $normalizedSubmissionData = <<<'SQL'
            CASE
                WHEN es.submission_data IS NULL OR jsonb_typeof(es.submission_data) <> 'object' THEN
                    CASE
                        WHEN es.submission_data IS NULL OR es.submission_data = '[]'::jsonb THEN '{}'::jsonb
                        ELSE jsonb_build_object('legacy_submission_data', es.submission_data)
                    END
                ELSE es.submission_data
            END
            SQL;
        $normalizedMetadata = <<<'SQL'
            CASE
                WHEN ar.metadata IS NULL OR jsonb_typeof(ar.metadata) <> 'object' THEN
                    CASE
                        WHEN ar.metadata IS NULL OR ar.metadata = '[]'::jsonb THEN '{}'::jsonb
                        ELSE jsonb_build_object('legacy_metadata', ar.metadata)
                    END
                ELSE ar.metadata
            END
            SQL;
        $hasScheduleChange = "(jsonb_typeof(es.submission_data) = 'object' AND COALESCE(jsonb_typeof(es.submission_data -> 'schedule_change'), '') IN ('array', 'object'))";
        $hasDraftOccurrence = "EXISTS (SELECT 1 FROM {$occurrences} AS eo WHERE eo.id = es.event_occurrence_id AND eo.status = 'draft')";
        $hasPublishedOccurrence = "EXISTS (SELECT 1 FROM {$occurrences} AS eo WHERE eo.id = es.event_occurrence_id AND eo.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled', 'completed'))";
        $isGroupedAutoPublished = <<<SQL
            (
                jsonb_typeof(es.submission_data -> 'submission_group_key') = 'string'
                AND es.event_occurrence_id IS NOT NULL
                AND EXISTS (
                    SELECT 1 FROM {$events} AS e
                    WHERE e.id = es.event_id
                        AND (
                            SELECT latest.type
                            FROM {$moderationActions} AS latest
                            WHERE latest.actionable_type = ?
                                AND latest.actionable_id = e.id
                                AND (
                                    latest.created_at < es.created_at
                                    OR (latest.created_at = es.created_at AND latest.id < es.id)
                                )
                            ORDER BY latest.created_at DESC, latest.id DESC
                            LIMIT 1
                        ) = 'approve'
                )
            )
            SQL;

        DB::statement(<<<SQL
            UPDATE {$submissions} AS es
            SET submission_data = ({$normalizedSubmissionData}) || jsonb_build_object(
                'submission_kind',
                CASE
                    WHEN es.event_session_id IS NOT NULL THEN 'session'
                    WHEN es.event_occurrence_id IS NOT NULL
                        AND ({$hasScheduleChange} OR {$hasDraftOccurrence} OR {$isGroupedAutoPublished})
                    THEN 'occurrence'
                    ELSE 'event'
                END
            )
            WHERE es.submission_data IS NULL
                OR jsonb_typeof(es.submission_data) <> 'object'
                OR NOT jsonb_exists(es.submission_data, 'submission_kind')
                OR NULLIF(es.submission_data ->> 'submission_kind', '') IS NULL
            SQL, [$eventMorph]);

        DB::statement(<<<SQL
            UPDATE {$submissions} AS es
            SET status = 'approved',
                reviewed_at = COALESCE(es.reviewed_at, now()),
                updated_at = now()
            WHERE es.status = 'pending'
                AND es.submission_data ->> 'submission_kind' = 'occurrence'
                AND es.event_occurrence_id IS NOT NULL
                AND NOT {$hasScheduleChange}
                AND {$hasPublishedOccurrence}
            SQL);

        DB::statement(<<<SQL
            UPDATE {$approvalRequests} AS ar
            SET status = 'approved',
                approved_at = COALESCE(ar.approved_at, now()),
                reason = NULL,
                metadata = ({$normalizedMetadata}) || jsonb_build_object(
                    'event_id', es.event_id,
                    'submission_kind', es.submission_data ->> 'submission_kind'
                ),
                updated_at = now()
            FROM {$submissions} AS es
            WHERE ar.approvable_type = ?
                AND ar.approvable_id = es.id
                AND ar.status = 'pending'
                AND es.status = 'approved'
                AND es.submission_data ->> 'submission_kind' = 'occurrence'
                AND es.event_occurrence_id IS NOT NULL
                AND NOT {$hasScheduleChange}
                AND {$hasPublishedOccurrence}
            SQL, [$submissionMorph]);

        DB::statement(<<<SQL
            UPDATE {$approvalRequests} AS ar
            SET status = 'cancelled', updated_at = now()
            WHERE ar.status = 'pending'
                AND ar.approvable_type = ?
                AND NOT EXISTS (
                    SELECT 1
                    FROM {$submissions} AS es
                    WHERE es.id = ar.approvable_id
                        AND es.status = 'pending'
                        AND (
                            es.submission_data ->> 'submission_kind' = 'session'
                            OR (
                                es.submission_data ->> 'submission_kind' = 'event'
                                AND EXISTS (
                                    SELECT 1 FROM {$events} AS e
                                    WHERE e.id = es.event_id AND e.status = 'pending'
                                )
                            )
                            OR (
                                es.submission_data ->> 'submission_kind' = 'occurrence'
                                AND EXISTS (
                                    SELECT 1 FROM {$events} AS e
                                    WHERE e.id = es.event_id AND e.status = 'approved'
                                )
                                AND ({$hasScheduleChange} OR {$hasDraftOccurrence})
                            )
                        )
                )
            SQL, [$submissionMorph]);

        DB::statement(<<<SQL
            UPDATE {$approvalRequests} AS ar
            SET metadata = ({$normalizedMetadata}) || jsonb_build_object(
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
                AND es.submission_data ->> 'submission_kind' <> 'session'
                AND (
                    (es.submission_data ->> 'submission_kind' = 'event' AND e.status = 'pending')
                    OR (
                        es.submission_data ->> 'submission_kind' = 'occurrence'
                        AND e.status = 'approved'
                        AND ({$hasScheduleChange} OR {$hasDraftOccurrence})
                    )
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
