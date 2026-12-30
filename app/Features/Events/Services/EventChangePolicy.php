<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\Data\EventChangeAssessment;
use App\Features\Events\Api\Data\EventChangeAudienceSummary;
use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangeSeverity;
use Carbon\CarbonImmutable;
use Throwable;

final readonly class EventChangePolicy
{
    private const int MAX_DURATION_CHANGE_MINUTES = 120;

    public function __construct(private ?int $replacementShiftMinutes = null) {}

    /**
     * @var list<string>
     */
    private const array FROZEN_AFTER_START = [
        'title',
        'timezone',
        'starts_at',
        'ends_at',
        'local_date',
        'institution_id',
        'venue_id',
        'space_ids',
        'organizer_type',
        'organizer_id',
        'principal_people',
        'delivery_mode',
        'gender',
        'age_groups',
        'children_allowed',
        'is_muslim_only',
        'registration_mode',
        'registration_required',
        'pricing_mode',
        'language_ids',
        'event_category_ids',
        'domain_tags',
        'prayer_anchor',
        'prayer_offset_minutes',
        'prayer_display_text',
    ];

    public function assess(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        ?EventChangeAudienceSummary $audience = null,
    ): EventChangeAssessment {
        $audience ??= new EventChangeAudienceSummary;
        $diff = $this->diff($before, $after);
        $changedFields = array_keys($diff);

        if ($changedFields === []) {
            return new EventChangeAssessment(
                decision: EventChangeDecision::Unchanged,
                changeType: EventChangeType::Other,
                severity: EventChangeSeverity::Info,
                rules: [],
                changedFields: [],
                diff: [],
                audience: $audience,
                recommendedMessage: '',
                allowedActions: ['save'],
                protected: $before->protected,
            );
        }

        if (! $before->protected) {
            return new EventChangeAssessment(
                decision: EventChangeDecision::Silent,
                changeType: $this->resolveChangeType($before, $after, []),
                severity: EventChangeSeverity::Info,
                rules: [[
                    'code' => 'unprotected_event',
                    'reason' => 'This event has not been exposed publicly and has no audience commitments.',
                    'fields' => $changedFields,
                    'decision' => EventChangeDecision::Silent->value,
                ]],
                changedFields: $changedFields,
                diff: $diff,
                audience: $audience,
                recommendedMessage: '',
                allowedActions: ['save'],
                protected: false,
            );
        }

        $decision = EventChangeDecision::Silent;
        /** @var list<array{code: string, reason: string, fields: list<string>, decision: string}> $rules */
        $rules = [];
        /** @param list<string> $fields */
        $consider = function (EventChangeDecision $candidate, string $code, string $reason, array $fields = []) use (&$decision, &$rules): void {
            if ($candidate->rank() > $decision->rank()) {
                $decision = $candidate;
            }

            $rules[] = [
                'code' => $code,
                'reason' => $reason,
                'fields' => array_values(array_map(static fn (mixed $field): string => (string) $field, $fields)),
                'decision' => $candidate->value,
            ];
        };

        $changed = static fn (string $field): bool => in_array($field, $changedFields, true);

        if ($changed('status') && $before->status !== $after->status) {
            $consider(
                EventChangeDecision::Blocked,
                'status_change_requires_workflow',
                'Lifecycle status changes must use the explicit moderation, cancellation or replacement workflow.',
                ['status'],
            );
        }

        if ($before->hasOutgoingReplacement) {
            $consider(
                EventChangeDecision::Blocked,
                'replaced_source_locked',
                'This event has already been replaced and is permanently preserved. Create a new replacement instead of editing the source.',
                $changedFields,
            );
        }

        if (in_array($before->status, ['cancelled', 'completed', 'archived'], true)) {
            $lockedFields = array_values(array_diff(
                $changedFields,
                ['description', 'summary', 'links.recording_url', 'reference_ids'],
            ));

            if ($lockedFields !== []) {
                $consider(
                    EventChangeDecision::Blocked,
                    'terminal_event_locked',
                    'Terminal events preserve their original public details. Only descriptive notes and references may be corrected.',
                    $lockedFields,
                );
            }
        }

        if ($before->started) {
            $frozenTouched = array_values(array_intersect($changedFields, self::FROZEN_AFTER_START));

            if ($frozenTouched !== []) {
                $consider(
                    EventChangeDecision::Blocked,
                    'event_started_frozen',
                    'This event has already started. Identity, schedule, location and speaker commitments are frozen; use incident cancellation or factual correction instead.',
                    $frozenTouched,
                );
            }
        }

        $beforePublic = in_array($before->visibility, ['public', 'unlisted'], true);
        $afterPublic = in_array($after->visibility, ['public', 'unlisted'], true);

        if ($beforePublic && ! $afterPublic) {
            $consider(
                EventChangeDecision::Blocked,
                'visibility_restriction_requires_moderation',
                'An already exposed event cannot be hidden through an ordinary edit. Use the moderation/takedown workflow.',
                ['visibility'],
            );
        } elseif (! $beforePublic && $afterPublic) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'visibility_expanded',
                'The event is becoming publicly visible.',
                ['visibility'],
            );
        }

        if ($changed('institution_id') || $changed('venue_id')) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'primary_location_changed',
                'Changing the primary venue or institution changes the event promise and requires a replacement event.',
                array_values(array_intersect($changedFields, ['institution_id', 'venue_id'])),
            );
        } elseif ($changed('space_ids')) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'space_changed',
                'The room or space changed within the same venue or institution.',
                ['space_ids'],
            );
        }

        if ($changed('organizer_type') || $changed('organizer_id')) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'primary_organizer_changed',
                'Changing the primary organizer requires a replacement event.',
                array_values(array_intersect($changedFields, ['organizer_type', 'organizer_id'])),
            );
        }

        $removedPrincipal = array_values(array_diff($before->principalPeople, $after->principalPeople));
        $addedPrincipal = array_values(array_diff($after->principalPeople, $before->principalPeople));

        if ($removedPrincipal !== []) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'principal_person_removed_or_replaced',
                'Removing or replacing an advertised principal speaker changes who attendees decided to see and requires a replacement event.',
                ['principal_people'],
            );
        } elseif ($addedPrincipal !== []) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'principal_person_added',
                'A principal speaker was added without removing anyone.',
                ['principal_people'],
            );
        }

        if ($before->supportingPeople !== $after->supportingPeople) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'supporting_person_changed',
                'Supporting moderators, coordinators or support people changed.',
                ['supporting_people'],
            );
        }

        $this->classifySchedule($before, $after, $changed, $consider);
        $this->classifyPrayer($before, $after, $changed, $consider);
        $this->classifyDeliveryMode($before, $after, $changed, $consider);
        $this->classifyEligibility($before, $after, $changed, $consider);
        $this->classifyAdmission($before, $after, $changed, $audience, $consider);

        $identityFields = array_values(array_intersect($changedFields, ['title', 'event_category_ids', 'domain_tags']));
        if ($identityFields !== []) {
            $consider(
                EventChangeDecision::ClarificationRequired,
                'event_identity_requires_decision',
                'The title or core topic changed. Confirm whether this is still the same event or a different event that needs a replacement.',
                $identityFields,
            );
        }

        if (($before->links['event_url'] ?? null) !== ($after->links['event_url'] ?? null)) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'event_url_changed',
                'The external event link changed.',
                ['links.event_url'],
            );
        }

        if (($before->links['live_url'] ?? null) !== ($after->links['live_url'] ?? null)) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'live_url_changed',
                'The livestream or joining link changed.',
                ['links.live_url'],
            );
        }

        $changeType = $this->resolveChangeType($before, $after, $rules, $changedFields);
        $severity = $this->resolveSeverity($decision, $changeType, $after);
        $allowedActions = $this->resolveAllowedActions($decision);

        return new EventChangeAssessment(
            decision: $decision,
            changeType: $changeType,
            severity: $severity,
            rules: $rules,
            changedFields: $changedFields,
            diff: $diff,
            audience: $audience,
            recommendedMessage: $this->recommendedMessage($decision, $changeType),
            allowedActions: $allowedActions,
            protected: true,
        );
    }

    /**
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function diff(EventCommitmentSnapshot $before, EventCommitmentSnapshot $after): array
    {
        $beforeArray = $before->toArray();
        $afterArray = $after->toArray();
        $ignored = ['protected', 'baseline_starts_at', 'baseline_ends_at', 'baseline_local_date', 'has_outgoing_replacement', 'started'];

        $diff = [];

        foreach ($afterArray as $field => $value) {
            if (in_array($field, $ignored, true)) {
                continue;
            }

            $old = $beforeArray[$field] ?? null;

            if ($old !== $value) {
                $diff[$field] = ['before' => $old, 'after' => $value];
            }
        }

        if (($before->links['event_url'] ?? null) !== ($after->links['event_url'] ?? null)) {
            $diff['links.event_url'] = [
                'before' => $before->links['event_url'] ?? null,
                'after' => $after->links['event_url'] ?? null,
            ];
        }

        if (($before->links['live_url'] ?? null) !== ($after->links['live_url'] ?? null)) {
            $diff['links.live_url'] = [
                'before' => $before->links['live_url'] ?? null,
                'after' => $after->links['live_url'] ?? null,
            ];
        }

        if (($before->links['recording_url'] ?? null) !== ($after->links['recording_url'] ?? null)) {
            $diff['links.recording_url'] = [
                'before' => $before->links['recording_url'] ?? null,
                'after' => $after->links['recording_url'] ?? null,
            ];
        }

        unset($diff['links']);

        return $diff;
    }

    private function classifySchedule(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        callable $changed,
        callable $consider,
    ): void {
        $startsChanged = $before->startsAt?->getTimestamp() !== $after->startsAt?->getTimestamp();
        $endsChanged = $before->endsAt?->getTimestamp() !== $after->endsAt?->getTimestamp();
        $dateChanged = $before->localDate !== $after->localDate;

        if ($dateChanged) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'schedule_local_date_changed',
                'Changing the advertised local calendar date requires a replacement event.',
                ['local_date', 'starts_at', 'ends_at', 'timezone'],
            );
        }

        if ($startsChanged) {
            if (! $before->startsAt instanceof CarbonImmutable || ! $after->startsAt instanceof CarbonImmutable) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'schedule_confirmation_changed',
                    'Adding or removing a confirmed start time changes the event commitment.',
                    ['starts_at'],
                );
            } else {
                $thresholdMinutes = $this->replacementShiftMinutes();
                $thresholdSeconds = $thresholdMinutes * 60;
                $immediateSeconds = abs($after->startsAt->getTimestamp() - $before->startsAt->getTimestamp());

                if ($immediateSeconds >= $thresholdSeconds) {
                    $consider(
                        EventChangeDecision::ReplacementRequired,
                        'schedule_shift_threshold_exceeded',
                        $this->text('A shift of :minutes minutes or more requires a replacement event.', ['minutes' => $thresholdMinutes]),
                        ['starts_at'],
                    );
                } else {
                    if ($before->baselineStartsAt instanceof CarbonImmutable) {
                        $beforeDrift = abs($before->startsAt->getTimestamp() - $before->baselineStartsAt->getTimestamp());
                        $afterDrift = abs($after->startsAt->getTimestamp() - $before->baselineStartsAt->getTimestamp());

                        if ($afterDrift >= $thresholdSeconds && $afterDrift >= $beforeDrift) {
                            $consider(
                                EventChangeDecision::ReplacementRequired,
                                'cumulative_schedule_drift_exceeded',
                                $this->text('Repeated time adjustments have moved the event :minutes minutes or more from its original advertised time.', ['minutes' => $thresholdMinutes]),
                                ['starts_at', 'baseline_starts_at'],
                            );
                        }
                    }

                    $consider(
                        EventChangeDecision::NotifyInPlace,
                        'schedule_shift_in_place',
                        $this->text('The start time moved by less than :minutes minutes on the same local date.', ['minutes' => $thresholdMinutes]),
                        ['starts_at'],
                    );
                }
            }
        }

        $beforeEndDate = EventCommitmentSnapshot::localDateOf($before->endsAt, $before->timezone);
        $afterEndDate = EventCommitmentSnapshot::localDateOf($after->endsAt, $after->timezone);

        if (($startsChanged || $endsChanged)
            && $before->startsAt instanceof CarbonImmutable && $before->endsAt instanceof CarbonImmutable
            && $after->startsAt instanceof CarbonImmutable && $after->endsAt instanceof CarbonImmutable) {
            $beforeDuration = $before->endsAt->getTimestamp() - $before->startsAt->getTimestamp();
            $afterDuration = $after->endsAt->getTimestamp() - $after->startsAt->getTimestamp();
            $baselineDuration = $before->baselineStartsAt instanceof CarbonImmutable && $before->baselineEndsAt instanceof CarbonImmutable
                ? $before->baselineEndsAt->getTimestamp() - $before->baselineStartsAt->getTimestamp()
                : $beforeDuration;
            $limit = self::MAX_DURATION_CHANGE_MINUTES * 60;
            $drift = abs($afterDuration - $baselineDuration);

            if (abs($afterDuration - $beforeDuration) > $limit
                || ($drift > $limit && $drift > abs($beforeDuration - $baselineDuration))) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'program_duration_changed',
                    $this->text('Changing the program duration by more than :minutes minutes requires a replacement event.', ['minutes' => self::MAX_DURATION_CHANGE_MINUTES]),
                    ['starts_at', 'ends_at'],
                );
            }
        }

        if ($beforeEndDate !== $afterEndDate && ($beforeEndDate ?? $before->localDate) !== ($afterEndDate ?? $after->localDate)) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'program_duration_date_changed',
                'Changing the advertised end date changes the event commitment.',
                ['ends_at', 'local_date'],
            );
        } elseif ($endsChanged) {
            $material = $before->endsAt instanceof CarbonImmutable && $after->endsAt instanceof CarbonImmutable
                && abs($after->endsAt->getTimestamp() - $before->endsAt->getTimestamp()) >= $this->replacementShiftMinutes() * 60;

            $consider(
                $material ? EventChangeDecision::ClarificationRequired : EventChangeDecision::NotifyInPlace,
                $material ? 'end_time_material_change' : 'end_time_updated',
                $material ? 'A large end-time change needs confirmation that this is still the same event.' : 'The event end time changed.',
                ['ends_at'],
            );
        }

        if ($changed('timezone') && ! $startsChanged && ! $dateChanged) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'timezone_changed',
                'The displayed timezone changed.',
                ['timezone'],
            );
        }
    }

    private function classifyPrayer(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        callable $changed,
        callable $consider,
    ): void {
        if ($before->prayerAnchor !== $after->prayerAnchor) {
            if ($before->prayerAnchor === null || $after->prayerAnchor === null) {
                $consider(
                    EventChangeDecision::ClarificationRequired,
                    'prayer_timing_mode_changed',
                    'Switching between fixed time and prayer-relative time needs confirmation.',
                    ['prayer_anchor'],
                );
            } else {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'prayer_anchor_changed',
                    'Changing the advertised prayer anchor changes the public schedule commitment.',
                    ['prayer_anchor'],
                );
            }
        } elseif ($before->prayerDisplayText !== $after->prayerDisplayText) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'prayer_label_changed',
                'The advertised prayer-relative timing label changed.',
                ['prayer_display_text'],
            );
        }

        if ($changed('prayer_offset_minutes') && $before->prayerAnchor === $after->prayerAnchor && $before->prayerDisplayText === $after->prayerDisplayText) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'prayer_offset_changed',
                'The prayer-relative time offset changed.',
                ['prayer_offset_minutes'],
            );
        }
    }

    private function classifyDeliveryMode(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        callable $changed,
        callable $consider,
    ): void {
        if (! $changed('delivery_mode') || $before->deliveryMode === $after->deliveryMode) {
            return;
        }

        $beforeModes = $this->deliveryModes($before->deliveryMode);
        $afterModes = $this->deliveryModes($after->deliveryMode);
        $removed = array_diff($beforeModes, $afterModes);
        $added = array_diff($afterModes, $beforeModes);

        if ($removed !== []) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'attendance_mode_removed',
                'Removing an advertised attendance mode requires a replacement event.',
                ['delivery_mode'],
            );
        } elseif ($added !== []) {
            $consider(
                EventChangeDecision::NotifyInPlace,
                'attendance_mode_added',
                'An additional attendance mode is now available.',
                ['delivery_mode'],
            );
        } else {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'attendance_mode_changed',
                'Changing the attendance mode requires a replacement event.',
                ['delivery_mode'],
            );
        }
    }

    private function classifyEligibility(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        callable $changed,
        callable $consider,
    ): void {
        if ($changed('gender') && $before->gender !== $after->gender) {
            $beforeSet = $this->genderSet($before->gender);
            $afterSet = $this->genderSet($after->gender);
            $removed = array_diff($beforeSet, $afterSet);
            $added = array_diff($afterSet, $beforeSet);

            if ($removed !== [] || $added === []) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'audience_eligibility_narrowed',
                    'Narrowing or switching gender eligibility changes who may attend and requires a replacement event.',
                    ['gender'],
                );
            } else {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'audience_eligibility_expanded',
                    'Gender eligibility is broader than before.',
                    ['gender'],
                );
            }
        }

        if ($changed('age_groups') && $before->ageGroups !== $after->ageGroups) {
            $beforeExpanded = in_array('all_ages', $before->ageGroups, true);
            $afterExpanded = in_array('all_ages', $after->ageGroups, true);

            if ($beforeExpanded && ! $afterExpanded) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'audience_eligibility_narrowed',
                    'Restricting the advertised age groups requires a replacement event.',
                    ['age_groups'],
                );
            } elseif (! $beforeExpanded && $afterExpanded) {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'audience_eligibility_expanded',
                    'The advertised age range is broader than before.',
                    ['age_groups'],
                );
            } else {
                $removed = array_diff($before->ageGroups, $after->ageGroups);
                $added = array_diff($after->ageGroups, $before->ageGroups);

                if ($removed !== []) {
                    $consider(
                        EventChangeDecision::ReplacementRequired,
                        'audience_eligibility_narrowed',
                        'Removing an advertised age group requires a replacement event.',
                        ['age_groups'],
                    );
                } elseif ($added !== []) {
                    $consider(
                        EventChangeDecision::NotifyInPlace,
                        'audience_eligibility_expanded',
                        'The advertised age range is broader than before.',
                        ['age_groups'],
                    );
                }
            }
        }

        if ($changed('children_allowed') && $before->childrenAllowed !== $after->childrenAllowed) {
            if ($before->childrenAllowed) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'audience_eligibility_narrowed',
                    'Disallowing children after publication requires a replacement event.',
                    ['children_allowed'],
                );
            } else {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'audience_eligibility_expanded',
                    'Children are now allowed to attend.',
                    ['children_allowed'],
                );
            }
        }

        if ($changed('is_muslim_only') && $before->isMuslimOnly !== $after->isMuslimOnly) {
            if (! $before->isMuslimOnly) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'audience_eligibility_narrowed',
                    'Restricting attendance to Muslim attendees requires a replacement event.',
                    ['is_muslim_only'],
                );
            } else {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'audience_eligibility_expanded',
                    'Attendance is now open to non-Muslim attendees.',
                    ['is_muslim_only'],
                );
            }
        }

        if ($changed('language_ids') && $before->languageIds !== $after->languageIds) {
            $removed = array_diff($before->languageIds, $after->languageIds);
            $added = array_diff($after->languageIds, $before->languageIds);

            if ($removed !== []) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'audience_language_removed',
                    'Removing an advertised language requires a replacement event.',
                    ['language_ids'],
                );
            } elseif ($added !== []) {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'audience_language_added',
                    'An additional language is now offered.',
                    ['language_ids'],
                );
            }
        }
    }

    private function classifyAdmission(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        callable $changed,
        EventChangeAudienceSummary $audience,
        callable $consider,
    ): void {
        $admissionFields = array_values(array_intersect(
            array_keys($this->diffFieldsForAdmission($before, $after)),
            ['registration_mode', 'registration_required', 'pricing_mode'],
        ));

        if ($admissionFields !== []) {
            $consider(
                EventChangeDecision::ReplacementRequired,
                'admission_terms_changed',
                'Changing published registration or pricing terms requires a replacement event.',
                $admissionFields,
            );
        }

        if ($changed('ticket_types') && $before->ticketTypes !== $after->ticketTypes) {
            $removed = array_keys(array_diff_assoc($before->ticketTypes, $after->ticketTypes));
            $added = array_keys(array_diff_assoc($after->ticketTypes, $before->ticketTypes));

            if ($removed !== []) {
                $consider(
                    EventChangeDecision::ReplacementRequired,
                    'ticket_tier_removed',
                    'Removing an offered ticket tier or changing its price requires a replacement event.',
                    ['ticket_types'],
                );
            } elseif ($added !== []) {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'ticket_tier_added',
                    'An optional ticket tier was added without removing existing terms.',
                    ['ticket_types'],
                );
            }
        }

        if ($changed('capacity') && $before->capacity !== $after->capacity) {
            if ($after->capacity !== null && $after->capacity < $audience->confirmedDemand()) {
                $consider(
                    EventChangeDecision::Blocked,
                    'capacity_below_commitments',
                    'The new capacity is below existing registrations or attendance commitments.',
                    ['capacity'],
                );
            } else {
                $consider(
                    EventChangeDecision::NotifyInPlace,
                    'capacity_changed',
                    'Event capacity changed.',
                    ['capacity'],
                );
            }
        }
    }

    /**
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function diffFieldsForAdmission(EventCommitmentSnapshot $before, EventCommitmentSnapshot $after): array
    {
        $fields = [];

        if ($before->registrationMode !== $after->registrationMode) {
            $fields['registration_mode'] = ['before' => $before->registrationMode, 'after' => $after->registrationMode];
        }

        if ($before->registrationRequired !== $after->registrationRequired) {
            $fields['registration_required'] = ['before' => $before->registrationRequired, 'after' => $after->registrationRequired];
        }

        if ($before->pricingMode !== $after->pricingMode) {
            $fields['pricing_mode'] = ['before' => $before->pricingMode, 'after' => $after->pricingMode];
        }

        return $fields;
    }

    /**
     * @param  list<array{code: string, reason: string, fields: list<string>, decision: string}>  $rules
     * @param  list<string>  $changedFields
     */
    private function resolveChangeType(
        EventCommitmentSnapshot $before,
        EventCommitmentSnapshot $after,
        array $rules,
        array $changedFields = [],
    ): EventChangeType {
        $codes = array_column($rules, 'code');

        foreach ($codes as $code) {
            if (str_starts_with($code, 'schedule_') || str_starts_with($code, 'cumulative_schedule') || str_starts_with($code, 'prayer_') || str_starts_with($code, 'end_time') || str_starts_with($code, 'program_duration') || $code === 'timezone_changed') {
                if ($before->startsAt instanceof CarbonImmutable && $after->startsAt instanceof CarbonImmutable && $before->startsAt->getTimestamp() !== $after->startsAt->getTimestamp()) {
                    return $after->startsAt->lessThan($before->startsAt)
                        ? EventChangeType::RescheduledEarlier
                        : EventChangeType::RescheduledLater;
                }

                return EventChangeType::ScheduleChanged;
            }
        }

        foreach ($codes as $code) {
            if (str_contains($code, 'location') || $code === 'space_changed') {
                return EventChangeType::LocationChanged;
            }
        }

        foreach ($codes as $code) {
            if (str_contains($code, 'person')) {
                return EventChangeType::PersonChanged;
            }
        }

        foreach ($codes as $code) {
            if (str_contains($code, 'organizer')) {
                return EventChangeType::OrganizerChanged;
            }
        }

        foreach ($codes as $code) {
            if (str_contains($code, 'identity') || str_contains($code, 'topic')) {
                return EventChangeType::TopicChanged;
            }
        }

        if (in_array('reference_ids', $changedFields, true)) {
            return EventChangeType::ReferenceChanged;
        }

        if (in_array('title', $changedFields, true) || in_array('event_category_ids', $changedFields, true)) {
            return EventChangeType::TopicChanged;
        }

        return EventChangeType::Other;
    }

    private function resolveSeverity(
        EventChangeDecision $decision,
        EventChangeType $type,
        EventCommitmentSnapshot $after,
    ): EventChangeSeverity {
        if (in_array($decision, [EventChangeDecision::ReplacementRequired, EventChangeDecision::Blocked], true)) {
            return EventChangeSeverity::Urgent;
        }

        if ($type === EventChangeType::RescheduledEarlier) {
            return EventChangeSeverity::Urgent;
        }

        $startsAt = $after->startsAt;

        if ($startsAt instanceof CarbonImmutable && $startsAt->greaterThan(CarbonImmutable::now()) && $startsAt->lessThanOrEqualTo(CarbonImmutable::now()->addHours($this->urgentWindowHours()))) {
            return EventChangeSeverity::Urgent;
        }

        if (in_array($decision, [EventChangeDecision::NotifyInPlace, EventChangeDecision::ClarificationRequired], true)
            || in_array($type, [
                EventChangeType::LocationChanged,
                EventChangeType::PersonChanged,
                EventChangeType::TopicChanged,
                EventChangeType::OrganizerChanged,
                EventChangeType::ReferenceChanged,
                EventChangeType::ScheduleChanged,
                EventChangeType::RescheduledEarlier,
                EventChangeType::RescheduledLater,
            ], true)) {
            return EventChangeSeverity::High;
        }

        return EventChangeSeverity::Info;
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedActions(EventChangeDecision $decision): array
    {
        return match ($decision) {
            EventChangeDecision::Unchanged, EventChangeDecision::Silent => ['save'],
            EventChangeDecision::NotifyInPlace => ['save_and_notify', 'cancel'],
            EventChangeDecision::ClarificationRequired => ['same_event_notify', 'create_replacement_draft', 'cancel'],
            EventChangeDecision::ReplacementRequired => ['create_replacement_draft', 'postpone_original', 'cancel_original', 'link_existing_replacement'],
            EventChangeDecision::Blocked => [],
        };
    }

    private function recommendedMessage(EventChangeDecision $decision, EventChangeType $type): string
    {
        if ($decision === EventChangeDecision::ReplacementRequired) {
            return 'This event changed in a way that requires a replacement event. Please use the linked replacement for the latest details.';
        }

        return match ($type) {
            EventChangeType::RescheduledEarlier,
            EventChangeType::RescheduledLater,
            EventChangeType::ScheduleChanged => 'The event schedule has changed. Please check the latest date and time.',
            EventChangeType::LocationChanged => 'The event location has changed. Please check the latest venue details.',
            EventChangeType::PersonChanged => 'The event speaker or key people details have changed.',
            EventChangeType::TopicChanged => 'The event topic details have changed.',
            EventChangeType::OrganizerChanged => 'The event organizer has changed.',
            EventChangeType::ReferenceChanged => 'The event reference details have changed.',
            default => 'Important event details have been updated.',
        };
    }

    /**
     * @return list<string>
     */
    private function deliveryModes(?string $mode): array
    {
        return match ($mode) {
            'in_person' => ['in_person'],
            'online' => ['online'],
            'hybrid' => ['in_person', 'online'],
            default => $mode !== null && $mode !== '' ? [$mode] : [],
        };
    }

    /**
     * @return list<string>
     */
    private function genderSet(?string $gender): array
    {
        return match ($gender) {
            'all' => ['men', 'women'],
            'men_only' => ['men'],
            'women_only' => ['women'],
            default => $gender !== null && $gender !== '' ? [$gender] : [],
        };
    }

    private function urgentWindowHours(): int
    {
        try {
            return max(1, (int) config('events.changes.urgent_window_hours', 24));
        } catch (Throwable) {
            return 24;
        }
    }

    private function replacementShiftMinutes(): int
    {
        if ($this->replacementShiftMinutes !== null) {
            return max(1, $this->replacementShiftMinutes);
        }

        try {
            return max(1, (int) config('events.changes.replacement_shift_minutes', 60));
        } catch (Throwable) {
            return 60;
        }
    }

    /**
     * @param  array<string, scalar>  $replace
     */
    private function text(string $message, array $replace = []): string
    {
        foreach ($replace as $key => $value) {
            $message = str_replace(':'.$key, (string) $value, $message);
        }

        return $message;
    }
}
