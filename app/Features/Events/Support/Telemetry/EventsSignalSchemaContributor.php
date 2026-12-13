<?php

declare(strict_types=1);

namespace App\Features\Events\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class EventsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'admin.event_cover.generated' => ['event_id' => 'string', 'event_status' => 'string'],
            'event.occurrence_review_requested' => ['event_id' => 'string', 'event_occurrence_id' => 'string'],
            'moderation.event.occurrence_approved' => ['event_id' => 'string', 'event_occurrence_id' => 'string', 'submission_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.occurrence_rejected' => ['event_id' => 'string', 'event_occurrence_id' => 'string', 'submission_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.submitted' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.approved' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.needs_changes_requested' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.rejected' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.cancelled' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.reconsidered' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.reverted_to_draft' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
            'moderation.event.remoderated' => ['event_id' => 'string', 'moderation_action' => 'string', 'previous_status' => 'string', 'current_status' => 'string', 'moderator_id' => 'string', 'reason_code' => 'string', 'has_note' => 'boolean'],
        ];
    }
}
