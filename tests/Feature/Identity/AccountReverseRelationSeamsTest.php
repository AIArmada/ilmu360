<?php

use AIArmada\Communications\Enums\NotificationFamily as PackageNotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority as PackageNotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger as PackageNotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use App\Features\Communications\Api\AccountNotificationPreferences;
use App\Features\Communications\Api\NotificationInboxManagement;
use App\Features\Contributions\Api\ContributionRequestReader;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Events\Api\AccountEventFacts;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipApplications;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use App\Shared\Auth\AccountDirectory;

it('serves membership, engagement and event facts without user reverse relations', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    $event = Event::factory()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);
    $sharedEvent = Event::factory()->create();
    $registration = Registration::factory()->forRegistrant($user)->create(['event_id' => $sharedEvent->id]);

    $institution->members()->attach($user->id, ['role' => 'admin']);
    $person->members()->attach($user->id);
    $event->members()->attach($user->id);

    $user->follow($institution);
    app(ManageInteractionsAction::class)->bookmark($user, $sharedEvent);
    $user->respond($sharedEvent, 'going');

    $memberships = app(MembershipDirectory::class);
    expect($memberships->subjectIdsFor((string) $user->getKey(), MemberSubjectType::Institution))->toBe([(string) $institution->id])
        ->and($memberships->subjectIdsFor((string) $user->getKey(), MemberSubjectType::Person))->toBe([(string) $person->id])
        ->and($memberships->subjectIdsFor((string) $user->getKey(), MemberSubjectType::Event))->toBe([(string) $event->id])
        ->and($memberships->hasRole((string) $user->getKey(), MemberSubjectType::Institution, (string) $institution->id, 'admin'))->toBeTrue();

    $engagement = app(EventEngagement::class);
    $follows = app(SubjectFollows::class);
    expect($follows->followedSubjectIds((string) $user->getKey(), EngagementSubjectType::Institution))->toBe([(string) $institution->id])
        ->and($engagement->savedEventIds((string) $user->getKey()))->toBe([(string) $sharedEvent->id])
        ->and($engagement->goingEventIds((string) $user->getKey()))->toBe([(string) $sharedEvent->id])
        ->and($engagement->hasSavedEvent((string) $user->getKey(), (string) $sharedEvent->id))->toBeTrue()
        ->and($engagement->isGoingToEvent((string) $user->getKey(), (string) $sharedEvent->id))->toBeTrue();

    $facts = app(AccountEventFacts::class);
    expect($facts->ownedEventIds((string) $user->getKey()))->toBe([(string) $event->id])
        ->and($facts->registrationIds((string) $user->getKey()))->toBe([(string) $registration->id])
        ->and(method_exists(User::class, 'institutions'))->toBeFalse()
        ->and(method_exists(User::class, 'savedEvents'))->toBeFalse()
        ->and(method_exists(User::class, 'goingEvents'))->toBeFalse()
        ->and(method_exists(User::class, 'registrations'))->toBeFalse()
        ->and(method_exists(User::class, 'notificationInboxes'))->toBeFalse();
});

it('reads membership applications and contribution requests for their owner', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $application = MembershipApplication::factory()->create(['applicant_id' => $user->id]);
    $otherApplication = MembershipApplication::factory()->create(['applicant_id' => $other->id]);
    $contribution = ContributionRequest::factory()->create(['proposer_id' => $user->id]);

    $applications = app(MembershipApplications::class);
    expect($applications->forApplicantPage((string) $user->getKey(), 1, 20)['items'])->toHaveCount(1)
        ->and($applications->forApplicantPage((string) $user->getKey(), 1, 20)['items'][0]->application->id)->toBe((string) $application->id)
        ->and($applications->cancelForApplicant((string) $user->getKey(), (string) $otherApplication->id))->toBeNull();

    $contributions = app(ContributionRequestReader::class);
    expect($contributions->requestIdsForProposer((string) $user->getKey()))->toBe([(string) $contribution->id])
        ->and($contributions->findRequestIdForProposer((string) $user->getKey(), (string) $contribution->id))->toBe((string) $contribution->id);
});

it('reads account communication settings, destinations and inbox counts', function (): void {
    $user = User::factory()->create();

    CommunicationPreference::query()->forceCreate([
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => null,
        'category' => null,
        'scope_type' => null,
        'locale' => 'en',
        'timezone' => 'Asia/Kuala_Lumpur',
        'enabled_at' => now(),
    ]);
    createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => 'push',
        'address' => 'account-communications-test',
        'status' => 'active',
        'is_primary' => true,
    ]);
    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'family' => PackageNotificationFamily::EventUpdate->value,
        'priority' => PackageNotificationPriority::Normal->value,
        'trigger' => PackageNotificationTrigger::EventUpdated->value,
        'title' => 'Unread',
        'body' => 'Body',
        'data' => [],
        'read_at' => null,
    ]);

    $notificationInbox = app(NotificationInboxManagement::class);
    $notificationPreferences = app(AccountNotificationPreferences::class);
    $profile = app(AccountDirectory::class)->profile((string) $user->getKey());

    expect($notificationPreferences->preferredLocale((string) $user->getKey()))->toBe('en')
        ->and($notificationPreferences->preferredTimezone((string) $user->getKey()))->toBe('Asia/Kuala_Lumpur')
        ->and($notificationInbox->unreadCountForAccount((string) $user->getKey()))->toBe(1)
        ->and(CommunicationDestination::query()
            ->where('recipient_type', $user->getMorphClass())
            ->where('recipient_id', $user->getKey())
            ->count())->toBe(1)
        ->and($profile?->locale)->toBe('en')
        ->and($profile?->timezone)->toBe('Asia/Kuala_Lumpur');
});
