<?php

use App\Features\Events\Api\Data\EventChangeAudienceSummary;
use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Services\EventChangePolicy;

function eventChangePolicySnapshot(array $overrides = []): EventCommitmentSnapshot
{
    $startsAt = Carbon\CarbonImmutable::parse('2027-01-15 12:00:00', 'UTC');

    return EventCommitmentSnapshot::fromArray(array_replace([
        'event_id' => '00000000-0000-0000-0000-000000000001',
        'protected' => true,
        'status' => 'approved',
        'title' => 'Kuliah Ilmu',
        'timezone' => 'Asia/Kuala_Lumpur',
        'starts_at' => $startsAt->toIso8601String(),
        'ends_at' => $startsAt->addHours(2)->toIso8601String(),
        'local_date' => $startsAt->setTimezone('Asia/Kuala_Lumpur')->toDateString(),
        'institution_id' => '00000000-0000-0000-0000-000000000010',
        'venue_id' => null,
        'space_ids' => [],
        'organizer_type' => 'institution',
        'organizer_id' => '00000000-0000-0000-0000-000000000010',
        'principal_people' => ['speaker|id:00000000-0000-0000-0000-000000000020'],
        'supporting_people' => ['moderator|id:00000000-0000-0000-0000-000000000021'],
        'delivery_mode' => 'in_person',
        'gender' => 'all',
        'age_groups' => ['all_ages'],
        'children_allowed' => true,
        'is_muslim_only' => false,
        'registration_mode' => 'required',
        'registration_required' => true,
        'pricing_mode' => 'free',
        'visibility' => 'public',
        'language_ids' => ['ms'],
        'capacity' => 100,
        'event_category_ids' => ['category-1'],
        'links' => [],
        'reference_ids' => [],
        'ticket_types' => [],
        'baseline_starts_at' => $startsAt->toIso8601String(),
        'baseline_ends_at' => $startsAt->addHours(2)->toIso8601String(),
        'baseline_local_date' => $startsAt->setTimezone('Asia/Kuala_Lumpur')->toDateString(),
        'started' => false,
    ], $overrides));
}

function eventChangePolicyAssess(EventCommitmentSnapshot $before, EventCommitmentSnapshot $after, ?EventChangeAudienceSummary $audience = null): App\Features\Events\Api\Data\EventChangeAssessment
{
    return (new EventChangePolicy)->assess($before, $after, $audience);
}

it('classifies unprotected draft edits as silent', function (): void {
    $before = eventChangePolicySnapshot(['protected' => false, 'status' => 'draft', 'venue_id' => null]);
    $after = eventChangePolicySnapshot([
        'protected' => false,
        'status' => 'draft',
        'venue_id' => '00000000-0000-0000-0000-000000000099',
        'institution_id' => null,
    ]);

    expect(eventChangePolicyAssess($before, $after)->decision)->toBe(EventChangeDecision::Silent);
});

it('classifies description and recording changes as silent for protected events', function (): void {
    $before = eventChangePolicySnapshot();
    $after = eventChangePolicySnapshot([
        'description' => 'Corrected description copy.',
        'links' => ['recording_url' => 'https://example.com/recording'],
    ]);

    $assessment = eventChangePolicyAssess($before, $after);

    expect($assessment->decision)->toBe(EventChangeDecision::Silent)
        ->and($assessment->changedFields)->toContain('description', 'links.recording_url');
});

it('allows a 59 minute 59 second same-day shift in place and requires replacement at exactly 60 minutes', function (): void {
    $before = eventChangePolicySnapshot();
    $start = Carbon\CarbonImmutable::parse($before->startsAt)->addMinutes(59)->addSeconds(59);
    $afterInPlace = eventChangePolicySnapshot([
        'starts_at' => $start->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($before->endsAt)->addMinutes(59)->addSeconds(59)->toIso8601String(),
    ]);
    $afterReplacement = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($before->startsAt)->addMinutes(60)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($before->endsAt)->addMinutes(60)->toIso8601String(),
    ]);

    expect(eventChangePolicyAssess($before, $afterInPlace)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($before, $afterInPlace)->changeType)->toBe(EventChangeType::RescheduledLater)
        ->and(eventChangePolicyAssess($before, $afterReplacement)->decision)->toBe(EventChangeDecision::ReplacementRequired);
});

it('requires replacement when cumulative small shifts exceed the threshold', function (): void {
    $base = eventChangePolicySnapshot();
    $first = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($base->startsAt)->addMinutes(25)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($base->endsAt)->addMinutes(25)->toIso8601String(),
    ]);
    $second = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($base->startsAt)->addMinutes(50)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($base->endsAt)->addMinutes(50)->toIso8601String(),
    ]);
    $third = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($base->startsAt)->addMinutes(75)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($base->endsAt)->addMinutes(75)->toIso8601String(),
    ]);

    expect(eventChangePolicyAssess($base, $first)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($first, $second)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($second, $third)->decision)->toBe(EventChangeDecision::ReplacementRequired);
});

it('allows moving back toward the original baseline even when total drift is still above threshold', function (): void {
    $base = eventChangePolicySnapshot();
    $before = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($base->startsAt)->addMinutes(75)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($base->endsAt)->addMinutes(75)->toIso8601String(),
    ]);
    $after = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($base->startsAt)->addMinutes(60)->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($base->endsAt)->addMinutes(60)->toIso8601String(),
    ]);

    expect(eventChangePolicyAssess($before, $after)->decision)->toBe(EventChangeDecision::NotifyInPlace);
});

it('requires replacement for a different local calendar date or timezone-shifted advertised date', function (): void {
    $before = eventChangePolicySnapshot();
    $nextDate = eventChangePolicySnapshot([
        'starts_at' => Carbon\CarbonImmutable::parse($before->startsAt)->addDay()->toIso8601String(),
        'ends_at' => Carbon\CarbonImmutable::parse($before->endsAt)->addDay()->toIso8601String(),
    ]);
    $sameInstantDifferentDate = eventChangePolicySnapshot([
        'local_date' => '2027-01-16',
    ]);

    expect(eventChangePolicyAssess($before, $nextDate)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $sameInstantDifferentDate)->decision)->toBe(EventChangeDecision::ReplacementRequired);
});

it('requires replacement for prayer anchor changes but notifies for offset labels', function (): void {
    $before = eventChangePolicySnapshot(['prayer_anchor' => 'maghrib', 'prayer_offset_minutes' => 15, 'prayer_display_text' => 'Selepas Maghrib']);
    $anchorChanged = eventChangePolicySnapshot(['prayer_anchor' => 'isyak', 'prayer_offset_minutes' => 15, 'prayer_display_text' => 'Selepas Isyak']);
    $labelChanged = eventChangePolicySnapshot(['prayer_anchor' => 'maghrib', 'prayer_offset_minutes' => 15, 'prayer_display_text' => 'Selesai Maghrib']);

    expect(eventChangePolicyAssess($before, $anchorChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $labelChanged)->decision)->toBe(EventChangeDecision::NotifyInPlace);
});

it('classifies location, organizer, speaker and supporting-person changes', function (): void {
    $before = eventChangePolicySnapshot();
    $spaceChanged = eventChangePolicySnapshot(['space_ids' => ['space-1']]);
    $venueChanged = eventChangePolicySnapshot([
        'institution_id' => null,
        'venue_id' => '00000000-0000-0000-0000-000000000011',
    ]);
    $organizerChanged = eventChangePolicySnapshot(['organizer_id' => '00000000-0000-0000-0000-000000000012']);
    $speakerAdded = eventChangePolicySnapshot([
        'principal_people' => [
            'speaker|id:00000000-0000-0000-0000-000000000020',
            'speaker|id:00000000-0000-0000-0000-000000000022',
        ],
    ]);
    $speakerRemoved = eventChangePolicySnapshot(['principal_people' => []]);
    $supportingChanged = eventChangePolicySnapshot(['supporting_people' => ['moderator|id:00000000-0000-0000-0000-000000000023']]);

    expect(eventChangePolicyAssess($before, $spaceChanged)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($before, $spaceChanged)->changeType)->toBe(EventChangeType::LocationChanged)
        ->and(eventChangePolicyAssess($before, $venueChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $organizerChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $speakerAdded)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($before, $speakerRemoved)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $supportingChanged)->decision)->toBe(EventChangeDecision::NotifyInPlace);
});

it('classifies attendance mode and eligibility changes by whether access is removed', function (): void {
    $before = eventChangePolicySnapshot(['delivery_mode' => 'hybrid', 'gender' => 'all']);
    $modeRemoved = eventChangePolicySnapshot(['delivery_mode' => 'online']);
    $modeAdded = eventChangePolicySnapshot(['delivery_mode' => 'hybrid']);
    $fromPhysical = eventChangePolicySnapshot(['delivery_mode' => 'in_person']);
    $genderNarrowed = eventChangePolicySnapshot(['gender' => 'men_only']);
    $genderExpanded = eventChangePolicySnapshot(['gender' => 'all']);
    $fromMen = eventChangePolicySnapshot(['gender' => 'men_only']);
    $ageNarrowed = eventChangePolicySnapshot(['age_groups' => ['adults']]);
    $languageRemoved = eventChangePolicySnapshot(['language_ids' => []]);
    $languageAdded = eventChangePolicySnapshot(['delivery_mode' => 'hybrid', 'language_ids' => ['ms', 'en']]);

    expect(eventChangePolicyAssess($before, $modeRemoved)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($fromPhysical, $modeAdded)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($before, $genderNarrowed)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($fromMen, $genderExpanded)->decision)->toBe(EventChangeDecision::NotifyInPlace)
        ->and(eventChangePolicyAssess($before, $ageNarrowed)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $languageRemoved)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $languageAdded)->decision)->toBe(EventChangeDecision::NotifyInPlace);
});

it('requires clarification for title changes but replacement wins when combined with venue change', function (): void {
    $before = eventChangePolicySnapshot();
    $titleChanged = eventChangePolicySnapshot(['title' => 'Kuliah Ilmu Baharu']);
    $titleAndVenueChanged = eventChangePolicySnapshot([
        'title' => 'Kuliah Ilmu Baharu',
        'institution_id' => null,
        'venue_id' => '00000000-0000-0000-0000-000000000011',
    ]);

    expect(eventChangePolicyAssess($before, $titleChanged)->decision)->toBe(EventChangeDecision::ClarificationRequired)
        ->and(eventChangePolicyAssess($before, $titleChanged)->changeType)->toBe(EventChangeType::TopicChanged)
        ->and(eventChangePolicyAssess($before, $titleAndVenueChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired);
});

it('requires replacement for registration or pricing changes and blocks capacity below commitments', function (): void {
    $before = eventChangePolicySnapshot();
    $registrationChanged = eventChangePolicySnapshot(['registration_mode' => 'none', 'registration_required' => false]);
    $pricingChanged = eventChangePolicySnapshot(['pricing_mode' => 'paid']);

    $assessmentBelowDemand = eventChangePolicyAssess(
        $before,
        eventChangePolicySnapshot(['capacity' => 5]),
        new EventChangeAudienceSummary(goingCount: 8, registrationCount: 8, totalRecipientCount: 8),
    );

    expect(eventChangePolicyAssess($before, $registrationChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($before, $pricingChanged)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and($assessmentBelowDemand->decision)->toBe(EventChangeDecision::Blocked)
        ->and(eventChangePolicyAssess($before, eventChangePolicySnapshot(['capacity' => 120]))->decision)->toBe(EventChangeDecision::NotifyInPlace);
});

it('blocks hiding publicly exposed events and freezing changes after an event starts', function (): void {
    $before = eventChangePolicySnapshot();
    $hidden = eventChangePolicySnapshot(['visibility' => 'private']);
    $started = eventChangePolicySnapshot(['started' => true]);
    $startedDescription = eventChangePolicySnapshot(['started' => true, 'description' => 'Post-start note']);

    expect(eventChangePolicyAssess($before, $hidden)->decision)->toBe(EventChangeDecision::Blocked)
        ->and(eventChangePolicyAssess($started, eventChangePolicySnapshot(['started' => true, 'starts_at' => Carbon\CarbonImmutable::parse($started->startsAt)->addMinutes(15)->toIso8601String()]))->decision)->toBe(EventChangeDecision::Blocked)
        ->and(eventChangePolicyAssess($started, $startedDescription)->decision)->toBe(EventChangeDecision::Silent);
});

it('locks terminal and already-replaced events against identity edits', function (): void {
    $cancelled = eventChangePolicySnapshot(['status' => 'cancelled']);
    $cancelledDescription = eventChangePolicySnapshot(['status' => 'cancelled', 'description' => 'Clarifying note']);
    $replaced = eventChangePolicySnapshot(['has_outgoing_replacement' => true]);

    expect(eventChangePolicyAssess($cancelled, eventChangePolicySnapshot(['status' => 'cancelled', 'title' => 'New title']))->decision)->toBe(EventChangeDecision::Blocked)
        ->and(eventChangePolicyAssess($cancelled, $cancelledDescription)->decision)->toBe(EventChangeDecision::Silent)
        ->and(eventChangePolicyAssess($replaced, eventChangePolicySnapshot(['has_outgoing_replacement' => true, 'description' => 'Changed']))->decision)->toBe(EventChangeDecision::Blocked);
});

it('assesses the end date even when the start shifts slightly', function (): void {
    $before = eventChangePolicySnapshot();
    $after = $before->with([
        'starts_at' => $before->startsAt->addMinutes(5),
        'ends_at' => $before->endsAt->addDay(),
    ]);

    expect(eventChangePolicyAssess($before, $after)->decision)->toBe(EventChangeDecision::ReplacementRequired);
});

it('keeps an earlier start urgent when a topic change also needs clarification', function (): void {
    $before = eventChangePolicySnapshot();
    $after = $before->with([
        'starts_at' => $before->startsAt->subMinutes(15),
        'domain_tags' => ['new-topic'],
    ]);

    $assessment = eventChangePolicyAssess($before, $after);

    expect($assessment->decision)->toBe(EventChangeDecision::ClarificationRequired)
        ->and($assessment->severity)->toBe(App\Features\Events\Api\EventChangeSeverity::Urgent);
});

it('requires replacement beyond a two hour duration change including consecutive edits', function (): void {
    $before = eventChangePolicySnapshot(['timezone' => 'UTC']);
    $atLimit = $before->with(['ends_at' => $before->endsAt->addMinutes(120)]);
    $overLimit = $before->with(['ends_at' => $before->endsAt->addMinutes(121)]);

    expect(eventChangePolicyAssess($before, $atLimit)->decision)->toBe(EventChangeDecision::ClarificationRequired)
        ->and(eventChangePolicyAssess($before, $overLimit)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($atLimit, $overLimit)->decision)->toBe(EventChangeDecision::ReplacementRequired)
        ->and(eventChangePolicyAssess($overLimit, $atLimit)->decision)->toBe(EventChangeDecision::NotifyInPlace);
});
