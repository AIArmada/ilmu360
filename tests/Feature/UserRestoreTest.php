<?php

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Ai\Models\AiUsageLog;
use App\Features\Communications\Actions\ManageCommunicationsAccountLifecycleAction;
use App\Features\Contributions\Actions\ManageContributionAccountAttributionAction;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Actions\Account\RestoreEventAccountOwnershipAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Identity\Actions\SocialAccountLifecycleAction;
use App\Features\Identity\EntryPoints\Filament\Pages\DeletedUsers;
use App\Features\Identity\Models\SocialAccount;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Actions\MembershipAccountStateAction;
use App\Features\Membership\Api\ScopedMembershipRoleStore;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Moderation\Api\ModerationActionHistory;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Features\Registration\Actions\ManageRegistrationAccountLinksAction;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Reports\Models\Report;
use App\Features\SavedSearches\Api\SavedSearchCommands;
use App\Features\ShareTracking\Actions\AccountLifecycle\ManageShareTrackingAccountLifecycleAction;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\DeletedModels\Models\DeletedModel;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

beforeEach(function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('restores a deleted user together with key relationships and child records', function () {
    $user = User::factory()->create([
        'name' => 'Restore Me',
        'email' => 'restore-me@example.test',
        'phone' => '+60120000000',
    ]);

    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    $reference = Reference::factory()->create();
    $venue = Venue::factory()->create();
    $followedInstitution = Institution::factory()->create();
    $followedPerson = Person::factory()->create();
    $followedReference = Reference::factory()->create();
    $ownedEvent = Event::factory()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);
    $submittedEvent = Event::factory()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);
    $sharedEvent = Event::factory()->create();
    $otherUser = User::factory()->create();

    Authz::withScope(null, function () use ($user): void {
        $role = Role::findOrCreate('restore-member-role', 'web');

        $user->assignRole($role);
    });

    $modelHasRolesTable = (string) config('permission.table_names.model_has_roles');
    $modelMorphKey = (string) config('permission.column_names.model_morph_key');

    $rolePivot = DB::table($modelHasRolesTable)
        ->where('model_type', $user->getMorphClass())
        ->where($modelMorphKey, $user->id)
        ->first();

    expect($rolePivot)->not->toBeNull();

    SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-restore-user',
    ]);

    $registration = Registration::factory()
        ->forRegistrant($user)
        ->create([
            'event_id' => $sharedEvent->id,
            'status' => 'confirmed',
        ]);
    $ownCheckin = EventCheckin::factory()->create([
        'event_id' => $sharedEvent->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
    ]);
    $verifiedCheckin = EventCheckin::factory()->create([
        'event_id' => $sharedEvent->id,
        'verified_by_user_id' => $user->id,
    ]);
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Restore Search',
    ]);

    $notificationSetting = createTestRecord(CommunicationPreference::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => null,
        'category' => null,
        'locale' => 'ms',
        'timezone' => 'UTC',
    ]);
    $scopedPreference = createTestRecord(CommunicationPreference::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => 'email',
        'category' => 'event_updates',
        'scope_type' => 'topic',
        'scope_key' => 'restore-rule',
        'enabled_at' => now(),
    ]);
    $notificationDestination = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => 'push',
        'address' => 'restore-device-token',
        'status' => 'active',
        'is_primary' => true,
    ]);
    $notificationMessage = createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Restore notification',
        'body' => 'Restore body',
        'data' => [
            'channels_attempted' => [],
            'meta' => [],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    $aiUsageLog = AiUsageLog::query()->create([
        'invocation_id' => (string) Str::uuid(),
        'operation' => 'restore-test',
        'provider' => 'openai',
        'model' => 'gpt-test',
        'input_tokens' => 10,
        'output_tokens' => 20,
        'total_tokens' => 30,
        'cost_usd' => 0.01000000,
        'currency' => 'USD',
        'user_id' => $user->id,
        'meta' => [
            'source' => 'restore-test',
        ],
    ]);

    $eventSubmission = EventSubmission::factory()->create([
        'event_id' => $sharedEvent->id,
        'submitter_type' => $user->getMorphClass(),
        'submitter_id' => $user->id,
    ]);
    $contributionRequest = ContributionRequest::factory()->create([
        'proposer_id' => $user->id,
        'reviewer_id' => $user->id,
    ]);
    $membershipApplication = MembershipApplication::factory()->create([
        'applicant_id' => $user->id,
        'reviewer_id' => $user->id,
    ]);
    $moderationReview = OwnerContext::withOwner(null, fn () => ModerationReview::factory()->create([
        'actionable_type' => (new Event)->getMorphClass(),
        'actionable_id' => $sharedEvent->id,
        'actioned_by_type' => (new User)->getMorphClass(),
        'actioned_by_id' => $user->id,
    ]));
    $report = Report::factory()->create([
        'reporter_id' => $user->id,
        'reviewed_by_id' => $user->id,
    ]);
    $donationChannel = DonationChannel::factory()->create([
        'verified_by' => $user->id,
        'status' => 'verified',
        'verified_at' => now(),
    ]);

    $affiliate = new Affiliate([
        'code' => 'restore-me-affiliate',
        'name' => 'Restore Me Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 0,
        'currency' => 'MYR',
        'metadata' => [
            'share_tracking_profile' => true,
            'profile_kind' => 'member',
        ],
        'activated_at' => now(),
    ]);

    $affiliate->assignOwner($user);
    $affiliate->save();

    $commercialAffiliate = new Affiliate([
        'code' => 'restore-me-commercial',
        'name' => 'Restore Me Commercial',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1500,
        'currency' => 'MYR',
        'metadata' => [
            'tracking_case' => 'restore-test-commercial',
        ],
        'activated_at' => now(),
    ]);

    $commercialAffiliate->assignOwner($user);
    $commercialAffiliate->save();

    $commercialLink = AffiliateLink::query()->create([
        'affiliate_id' => $commercialAffiliate->id,
        'destination_url' => 'https://ilmu360.test/events/restore-me-commercial',
        'tracking_url' => 'https://ilmu360.test/r/restore-me-commercial',
        'custom_slug' => 'restore-me-commercial',
        'subject_type' => 'event',
        'subject_key' => 'restore-me-commercial-event',
    ]);

    $affiliateLink = AffiliateLink::query()->create([
        'affiliate_id' => $affiliate->id,
        'destination_url' => 'https://ilmu360.test/events/restore-me',
        'tracking_url' => 'https://ilmu360.test/r/restore-me',
        'short_url' => 'https://ilmu360.test/s/restore-me',
        'custom_slug' => 'restore-me',
        'campaign' => 'restore-user',
        'subject_type' => 'event',
        'subject_key' => 'restore-me-event',
        'subject_instance' => 'web',
        'subject_title_snapshot' => 'Restore Me Event',
        'subject_metadata' => [
            'source' => 'test',
        ],
    ]);

    $affiliateAttribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'restore-me-event',
        'subject_instance' => 'web',
        'subject_title_snapshot' => 'Restore Me Event',
        'cart_identifier' => 'cart-restore-me',
        'cart_instance' => 'web',
        'cookie_value' => 'cookie-restore-me',
        'source' => 'web',
        'medium' => 'social',
        'campaign' => 'restore-user',
        'landing_url' => 'https://ilmu360.test/events/restore-me',
        'referrer_url' => 'https://example.com',
        'user_agent' => 'Pest',
        'ip_address' => '127.0.0.1',
        'metadata' => [
            'share_provider' => 'web',
        ],
        'first_seen_at' => now()->subDay(),
        'last_seen_at' => now(),
        'last_cookie_seen_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    $affiliateAttribution->forceFill(['owner_type' => $user->getMorphClass(), 'owner_id' => (string) $user->getKey()])->save();

    $affiliateTouchpoint = AffiliateTouchpoint::query()->create([
        'affiliate_attribution_id' => $affiliateAttribution->id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'restore-me-event',
        'subject_instance' => 'web',
        'subject_title_snapshot' => 'Restore Me Event',
        'source' => 'web',
        'medium' => 'social',
        'campaign' => 'restore-user',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'metadata' => [
            'share_provider' => 'web',
        ],
        'touched_at' => now(),
    ]);
    $affiliateTouchpoint->forceFill(['owner_type' => $user->getMorphClass(), 'owner_id' => (string) $user->getKey()])->save();

    $affiliateConversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->id,
        'affiliate_attribution_id' => $affiliateAttribution->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'restore-me-event',
        'subject_instance' => 'web',
        'subject_title_snapshot' => 'Restore Me Event',
        'voucher_code' => 'RESTORE-ME',
        'external_reference' => 'order-restore-me',
        'conversion_type' => 'signup',
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => PendingConversion::class,
        'channel' => 'web',
        'metadata' => [
            'share_provider' => 'web',
            'affiliate_link_id' => $affiliateLink->id,
        ],
        'occurred_at' => now(),
    ]);
    $affiliateConversion->forceFill(['owner_type' => $user->getMorphClass(), 'owner_id' => (string) $user->getKey()])->save();

    DB::table($affiliate->getTable())->where('id', $affiliate->id)->update(['code' => 'restore-me-renamed']);

    $history = app(ManageShareTrackingAccountLifecycleAction::class);
    $snapshot = $history->snapshot((string) $user->getKey());

    expect($snapshot['affiliate']['id'])->toBe($affiliate->id)
        ->and(array_column($snapshot['links'], 'id'))->toBe([$affiliateLink->id])
        ->and(array_column($snapshot['attributions'], 'id'))->toBe([$affiliateAttribution->id])
        ->and(array_column($snapshot['touchpoints'], 'id'))->toBe([$affiliateTouchpoint->id])
        ->and(array_column($snapshot['conversions'], 'id'))->toBe([$affiliateConversion->id])
        ->and(array_column($snapshot['conversions'], 'payer_reference'))->toBe(['ilmu360-test-payer']);

    foreach ([$affiliateAttribution, $affiliateTouchpoint, $affiliateConversion] as $record) {
        DB::table($record->getTable())->where('id', $record->getKey())->update(['owner_id' => $otherUser->id]);
    }

    $scopeEnabled = config('affiliates.owner.enabled');
    config(['affiliates.owner.enabled' => false]);

    try {
        $foreignSnapshot = $history->snapshot((string) $user->getKey());

        expect($foreignSnapshot['attributions'])->toBeEmpty()
            ->and($foreignSnapshot['touchpoints'])->toBeEmpty()
            ->and($foreignSnapshot['conversions'])->toBeEmpty()
            ->and(array_column($foreignSnapshot['links'], 'id'))->toBe([$affiliateLink->id]);
    } finally {
        config(['affiliates.owner.enabled' => $scopeEnabled]);

        foreach ([$affiliateAttribution, $affiliateTouchpoint, $affiliateConversion] as $record) {
            DB::table($record->getTable())->where('id', $record->getKey())->update(['owner_id' => $user->id]);
        }
    }

    $institutionJoinedAt = now()->subDays(5)->startOfSecond();
    $personJoinedAt = now()->subDays(4)->startOfSecond();
    $referenceJoinedAt = now()->subDays(3)->startOfSecond();
    $venueJoinedAt = now()->subDays(3)->startOfSecond();
    $memberJoinedAt = now()->subDays(2)->startOfSecond();

    $institution->members()->attach($user->id, ['joined_at' => $institutionJoinedAt]);
    $person->members()->attach($user->id, ['joined_at' => $personJoinedAt]);
    $reference->members()->attach($user->id, ['joined_at' => $referenceJoinedAt]);
    OwnerContext::withOwner(null, function () use ($user, $venue, $venueJoinedAt): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $venue->getMorphClass(),
            'followable_id' => $venue->getKey(),
            'status' => 'active',
            'followed_at' => $venueJoinedAt,
        ]);
    });

    OwnerContext::withOwner(null, function () use ($user, $followedInstitution): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $followedInstitution->getMorphClass(),
            'followable_id' => $followedInstitution->getKey(),
            'status' => 'active',
            'followed_at' => now(),
        ]);
    });
    OwnerContext::withOwner(null, function () use ($user, $followedPerson): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $followedPerson->getMorphClass(),
            'followable_id' => $followedPerson->getKey(),
            'status' => 'active',
            'followed_at' => now(),
        ]);
    });
    OwnerContext::withOwner(null, function () use ($user, $followedReference): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $followedReference->getMorphClass(),
            'followable_id' => $followedReference->getKey(),
            'status' => 'active',
            'followed_at' => now(),
        ]);
    });
    app(ManageInteractionsAction::class)->bookmark($user, $sharedEvent);
    $user->respond($sharedEvent, 'going');
    $sharedEvent->members()->attach($user->id, ['joined_at' => $memberJoinedAt]);

    $user->delete();

    assertDatabaseHas('deleted_models', [
        'key' => $user->id,
        'model' => $user->getMorphClass(),
    ]);

    $deletedModel = DeletedModel::query()
        ->where('key', $user->id)
        ->where('model', $user->getMorphClass())
        ->firstOrFail();

    expect($deletedModel->values)
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');

    $eventsSnapshot = $deletedModel->values['deleted_relations_snapshot']['events'];

    expect($eventsSnapshot['owned_event_ids'])
        ->toEqualCanonicalizing([(string) $ownedEvent->id, (string) $submittedEvent->id])
        ->and($eventsSnapshot['registration_ids'])->toContain((string) $registration->id);

    assertDatabaseHas('institutions', ['id' => $institution->id]);
    assertDatabaseHas('persons', ['id' => $person->id]);
    assertDatabaseHas('references', ['id' => $reference->id]);
    assertDatabaseHas('venues', ['id' => $venue->id]);
    expect($ownedEvent->fresh()->owner_id)->toBeNull()
        ->and($submittedEvent->fresh()->owner_id)->toBeNull();
    assertDatabaseHas('donation_channels', [
        'id' => $donationChannel->id,
        'verified_by' => null,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $verifiedCheckin->id,
        'verified_by_user_id' => null,
    ]);

    assertDatabaseMissing($institution->members()->getTable(), [
        'institution_id' => $institution->id,
        'user_id' => $user->id,
    ]);
    assertDatabaseMissing($person->members()->getTable(), [
        'person_id' => $person->id,
        'user_id' => $user->id,
    ]);
    assertDatabaseMissing($reference->members()->getTable(), [
        'reference_id' => $reference->id,
        'user_id' => $user->id,
    ]);
    assertDatabaseMissing((new Follow)->getTable(), [
        'followable_id' => $venue->id,
        'follower_id' => $user->id,
    ]);
    assertDatabaseHas('event_registrations', [
        'id' => $registration->id,
        'registrant_type' => null,
        'registrant_id' => null,
        'status' => 'confirmed',
    ]);
    assertDatabaseHas('event_registration_participants', [
        'event_registration_id' => $registration->id,
        'is_primary' => true,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $ownCheckin->id,
        'attendee_type' => null,
        'attendee_id' => null,
    ]);
    assertDatabaseMissing('saved_searches', ['id' => $savedSearch->id]);
    assertDatabaseHas('communication_preferences', ['id' => $scopedPreference->id]);
    assertDatabaseMissing('communication_destinations', ['id' => $notificationDestination->id]);
    assertDatabaseMissing('notification_inboxes', ['id' => $notificationMessage->id]);
    assertDatabaseHas('ai_usage_logs', ['id' => $aiUsageLog->id, 'user_id' => null]);
    assertDatabaseMissing($modelHasRolesTable, [
        $modelMorphKey => $user->id,
        'model_type' => $user->getMorphClass(),
    ]);

    assertDatabaseMissing($affiliate->getTable(), [
        'id' => $affiliate->id,
    ]);

    assertDatabaseMissing($affiliateLink->getTable(), [
        'id' => $affiliateLink->id,
    ]);

    assertDatabaseMissing($affiliateAttribution->getTable(), [
        'id' => $affiliateAttribution->id,
    ]);

    assertDatabaseMissing($affiliateTouchpoint->getTable(), [
        'id' => $affiliateTouchpoint->id,
    ]);

    assertDatabaseMissing($affiliateConversion->getTable(), [
        'id' => $affiliateConversion->id,
    ]);

    assertDatabaseMissing($affiliate->getTable(), [
        'id' => $affiliate->id,
    ]);

    assertDatabaseHas($commercialAffiliate->getTable(), [
        'id' => $commercialAffiliate->id,
        'code' => 'restore-me-commercial',
        'owner_id' => $user->id,
    ]);

    assertDatabaseHas($commercialLink->getTable(), [
        'id' => $commercialLink->id,
        'affiliate_id' => $commercialAffiliate->id,
    ]);

    $restoredUser = User::restoreDeletedUser($user->id);

    expect($restoredUser->exists)->toBeTrue();

    assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'Restore Me',
        'email' => 'restore-me@example.test',
    ]);

    assertDatabaseHas($affiliate->getTable(), [
        'id' => $affiliate->id,
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);

    assertDatabaseHas($institution->members()->getTable(), [
        'institution_id' => $institution->id,
        'user_id' => $user->id,
        'joined_at' => $institutionJoinedAt->toDateTimeString(),
    ]);

    assertDatabaseHas($person->members()->getTable(), [
        'person_id' => $person->id,
        'user_id' => $user->id,
        'joined_at' => $personJoinedAt->toDateTimeString(),
    ]);

    assertDatabaseHas($reference->members()->getTable(), [
        'reference_id' => $reference->id,
        'user_id' => $user->id,
        'joined_at' => $referenceJoinedAt->toDateTimeString(),
    ]);

    assertDatabaseHas((new Follow)->getTable(), [
        'followable_id' => $venue->id,
        'follower_id' => $user->id,
    ]);

    assertDatabaseHas('engagement_follows', [
        'follower_id' => $user->id,
        'follower_type' => (new User)->getMorphClass(),
        'status' => 'active',
        'followable_id' => $followedInstitution->id,
        'followable_type' => $followedInstitution->getMorphClass(),
    ]);

    assertDatabaseHas('engagement_follows', [
        'follower_id' => $user->id,
        'follower_type' => (new User)->getMorphClass(),
        'status' => 'active',
        'followable_id' => $followedPerson->id,
        'followable_type' => $followedPerson->getMorphClass(),
    ]);

    assertDatabaseHas('engagement_follows', [
        'follower_id' => $user->id,
        'follower_type' => (new User)->getMorphClass(),
        'status' => 'active',
        'followable_id' => $followedReference->id,
        'followable_type' => $followedReference->getMorphClass(),
    ]);

    assertDatabaseHas('engagement_bookmarks', [
        'bookmarkable_type' => $sharedEvent->getMorphClass(),
        'bookmarkable_id' => $sharedEvent->id,
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'status' => 'active',
    ]);

    assertDatabaseHas(config('engagement.database.tables.responses'), [
        'respondable_id' => $sharedEvent->id,
        'responder_id' => $user->id,
        'response_type' => 'going',
    ]);

    expect(app(UpdateEngagementCountersAction::class)->countBookmarks($sharedEvent))->toBe(1)
        ->and(app(UpdateEngagementCountersAction::class)->countResponses($sharedEvent, 'going'))->toBe(1);

    assertDatabaseHas('event_members', [
        'event_id' => $sharedEvent->id,
        'user_id' => $user->id,
        'joined_at' => $memberJoinedAt->toDateTimeString(),
    ]);

    expect($ownedEvent->fresh()->owner_id)->toBe($user->id)
        ->and($submittedEvent->fresh()->owner_id)->toBe($user->id)
        ->and($eventSubmission->fresh()->submitter_id)->toBe($user->id);
    assertDatabaseHas('contribution_requests', [
        'id' => $contributionRequest->id,
        'proposer_id' => $user->id,
        'reviewer_id' => $user->id,
    ]);
    assertDatabaseHas('membership_applications', [
        'id' => $membershipApplication->id,
        'reviewer_id' => $user->id,
    ]);
    assertDatabaseHas('moderation_actions', [
        'id' => $moderationReview->id,
        'actioned_by_id' => $user->id,
    ]);
    assertDatabaseHas('reports', [
        'id' => $report->id,
        'reporter_id' => $user->id,
        'reviewed_by_id' => $user->id,
    ]);
    assertDatabaseHas('donation_channels', [
        'id' => $donationChannel->id,
        'verified_by' => $user->id,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $verifiedCheckin->id,
    ]);
    $restoredRegistration = Registration::query()->find($registration->id);

    expect($restoredRegistration)->not->toBeNull()
        ->and($restoredRegistration?->isForUser($user))->toBeTrue();
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $ownCheckin->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
        'verified_by_user_id' => null,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $verifiedCheckin->id,
        'verified_by_user_id' => $user->id,
    ]);
    assertDatabaseHas('saved_searches', [
        'id' => $savedSearch->id,
        'user_id' => $user->id,
        'name' => 'Restore Search',
    ]);

    assertDatabaseHas('socialite', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-restore-user',
    ]);

    assertDatabaseHas('communication_preferences', [
        'id' => $notificationSetting->id,
        'recipient_id' => $user->id,
        'locale' => 'ms',
    ]);
    assertDatabaseHas('communication_preferences', [
        'id' => $scopedPreference->id,
        'recipient_id' => $user->id,
        'scope_key' => 'restore-rule',
    ]);
    assertDatabaseHas('communication_destinations', [
        'id' => $notificationDestination->id,
        'recipient_id' => $user->id,
    ]);
    assertDatabaseHas('notification_inboxes', [
        'id' => $notificationMessage->id,
        'recipient_id' => $user->id,
    ]);
    assertDatabaseHas('ai_usage_logs', [
        'id' => $aiUsageLog->id,
        'user_id' => $user->id,
        'operation' => 'restore-test',
    ]);
    assertDatabaseHas($modelHasRolesTable, [
        $modelMorphKey => $user->id,
        'model_type' => $user->getMorphClass(),
    ]);

    assertDatabaseHas($affiliate->getTable(), [
        'id' => $affiliate->id,
        'code' => 'restore-me-renamed',
        'name' => 'Restore Me Affiliate',
    ]);

    assertDatabaseHas($affiliateLink->getTable(), [
        'id' => $affiliateLink->id,
        'affiliate_id' => $affiliate->id,
    ]);

    assertDatabaseHas($affiliateAttribution->getTable(), [
        'id' => $affiliateAttribution->id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'restore-me-affiliate',
    ]);

    assertDatabaseHas($affiliateTouchpoint->getTable(), [
        'id' => $affiliateTouchpoint->id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'restore-me-affiliate',
        'affiliate_attribution_id' => $affiliateAttribution->id,
    ]);

    assertDatabaseHas($affiliateConversion->getTable(), [
        'id' => $affiliateConversion->id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'restore-me-affiliate',
        'affiliate_attribution_id' => $affiliateAttribution->id,
    ]);

    $history->restore((string) $restoredUser->getKey(), $snapshot);
    $restoredHistory = $history->snapshot((string) $restoredUser->getKey());

    expect($restoredHistory['affiliate']['id'])->toBe($affiliate->id)
        ->and(array_column($restoredHistory['links'], 'id'))->toBe([$affiliateLink->id])
        ->and(array_column($restoredHistory['attributions'], 'id'))->toBe([$affiliateAttribution->id])
        ->and(array_column($restoredHistory['touchpoints'], 'id'))->toBe([$affiliateTouchpoint->id])
        ->and(array_column($restoredHistory['conversions'], 'id'))->toBe([$affiliateConversion->id])
        ->and(array_column($restoredHistory['conversions'], 'payer_reference'))->toBe(['ilmu360-test-payer'])
        ->and(Affiliate::query()->where('code', 'restore-me-commercial')->count())->toBe(1);

    assertDatabaseHas($commercialLink->getTable(), [
        'id' => $commercialLink->id,
        'affiliate_id' => $commercialAffiliate->id,
    ]);
});

it('restores global and membership-scoped authorization rows from their owners', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    Authz::withScope(null, function () use ($user): void {
        Role::findOrCreate('restore-global-role', 'web');
        $user->assignRole('restore-global-role');
    }, $user);

    addTestMember($institution, $user, MemberRole::Admin);
    $scopeId = Authz::resolveScopeId($institution);

    expect($scopeId)->not->toBeNull()->not->toBe($institution->getKey());

    $teamKey = (string) config('permission.column_names.team_foreign_key');
    $modelKey = (string) config('permission.column_names.model_morph_key');
    $rolesTable = (string) config('permission.table_names.model_has_roles');

    expect(DB::table($rolesTable)
        ->where($modelKey, $user->id)
        ->where($teamKey, $scopeId)
        ->count())->toBe(1);

    $user->delete();

    expect(DB::table($rolesTable)->where($modelKey, $user->id)->count())->toBe(0);

    User::restoreDeletedUser($user->id);

    expect(DB::table($rolesTable)
        ->where($modelKey, $user->id)
        ->whereNull($teamKey)
        ->count())->toBe(1)
        ->and(DB::table($rolesTable)
            ->where($modelKey, $user->id)
            ->where($teamKey, $scopeId)
            ->count())->toBe(1)
        ->and(DB::table($rolesTable)->where($modelKey, $user->id)->count())->toBe(2);
});

it('restores directory verifier links only while they are still unassigned', function (): void {
    $user = User::factory()->create();
    $person = Person::factory()->create(['verified_by' => $user->id]);
    $institution = Institution::factory()->create(['verified_by' => $user->id]);
    $reference = Reference::factory()->create(['verified_by' => $user->id]);
    $venue = Venue::factory()->create(['verified_by' => $user->id]);
    $reassignedPerson = Person::factory()->create(['verified_by' => $user->id]);

    $user->delete();

    expect($person->fresh()->verified_by)->toBeNull()
        ->and($institution->fresh()->verified_by)->toBeNull()
        ->and($reference->fresh()->verified_by)->toBeNull()
        ->and($venue->fresh()->verified_by)->toBeNull();

    $replacement = User::factory()->create();
    Person::query()->whereKey($reassignedPerson->id)->update(['verified_by' => $replacement->id]);

    User::restoreDeletedUser($user->id);

    expect($person->fresh()->verified_by)->toBe($user->id)
        ->and($institution->fresh()->verified_by)->toBe($user->id)
        ->and($reference->fresh()->verified_by)->toBe($user->id)
        ->and($venue->fresh()->verified_by)->toBe($user->id)
        ->and($reassignedPerson->fresh()->verified_by)->toBe($replacement->id);
});

it('re-syncs submission eligibility after restoring memberships', function (): void {
    $user = User::factory()->create(['phone_verified_at' => null]);
    $institution = Institution::factory()->create(['allow_public_event_submission' => false]);

    $institution->members()->attach($user->id, ['role' => 'owner']);

    $user->delete();
    User::restoreDeletedUser($user->id);

    expect($institution->fresh()->allow_public_event_submission)->toBeTrue()
        ->and($institution->fresh()->members()->whereKey($user->id)->exists())->toBeTrue();
});

it('restores member pivot roles instead of defaulting them to viewer', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    $reference = Reference::factory()->create();
    $event = Event::factory()->create();
    $joinedAt = now()->subDay();

    $institution->members()->attach($user->id, [
        'role' => MemberRole::Admin->spatieRoleName(),
        'joined_at' => $joinedAt,
    ]);
    $person->members()->attach($user->id, [
        'role' => MemberRole::Owner->spatieRoleName(),
        'joined_at' => $joinedAt,
    ]);
    $reference->members()->attach($user->id, [
        'role' => MemberRole::Editor->spatieRoleName(),
        'joined_at' => $joinedAt,
    ]);
    $event->members()->attach($user->id, [
        'role' => MemberRole::Admin->spatieRoleName(),
        'joined_at' => $joinedAt,
    ]);

    $user->delete();
    User::restoreDeletedUser($user->id);

    expect($institution->fresh()->members()->whereKey($user->id)->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName())
        ->and($person->fresh()->members()->whereKey($user->id)->first()?->pivot?->role)
        ->toBe(MemberRole::Owner->spatieRoleName())
        ->and($reference->fresh()->members()->whereKey($user->id)->first()?->pivot?->role)
        ->toBe(MemberRole::Editor->spatieRoleName())
        ->and($event->fresh()->members()->whereKey($user->id)->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName());

    assertDatabaseHas('institution_members', [
        'institution_id' => $institution->id,
        'user_id' => $user->id,
        'role' => MemberRole::Admin->spatieRoleName(),
        'joined_at' => $joinedAt->toDateTimeString(),
    ]);
});

it('does not let non super admins access the deleted users restore page', function (): void {
    $admin = User::factory()->create();
    $superAdmin = User::factory()->create();

    Authz::withScope(null, function () use ($admin, $superAdmin): void {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('super_admin', 'web');

        $admin->assignRole('admin');
        $superAdmin->assignRole('super_admin');
    });

    $this->actingAs($admin);

    expect(DeletedUsers::canAccess())->toBeFalse();

    $this->actingAs($superAdmin);

    expect(DeletedUsers::canAccess())->toBeTrue();
});

it('restores an api self-deleted user from the deleted users admin page', function (): void {
    $superAdmin = User::factory()->create();
    $user = User::factory()->create([
        'name' => 'API Restore Target',
        'email' => 'api-restore-target@example.test',
        'password' => 'password',
        'remember_token' => 'restore-token-secret',
    ]);
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    $reference = Reference::factory()->create();
    $venue = Venue::factory()->create();
    $ownedEvent = Event::factory()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);
    $submittedEvent = Event::factory()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->id,
    ]);
    $sharedEvent = Event::factory()->create();
    $otherUser = User::factory()->create();

    Authz::withScope(null, function () use ($superAdmin, $user): void {
        Role::findOrCreate('super_admin', 'web');
        Role::findOrCreate('api-restore-member', 'web');

        $superAdmin->assignRole('super_admin');
        $user->assignRole('api-restore-member');
    });

    $modelHasRolesTable = (string) config('permission.table_names.model_has_roles');
    $modelMorphKey = (string) config('permission.column_names.model_morph_key');

    $institutionJoinedAt = now()->subDays(3)->startOfSecond();
    $personJoinedAt = now()->subDays(2)->startOfSecond();
    $referenceJoinedAt = now()->subDay()->startOfSecond();
    $venueJoinedAt = now()->subHours(18)->startOfSecond();
    $eventJoinedAt = now()->subHours(12)->startOfSecond();

    $institution->members()->attach($user->id, ['joined_at' => $institutionJoinedAt]);
    $person->members()->attach($user->id, ['joined_at' => $personJoinedAt]);
    $reference->members()->attach($user->id, ['joined_at' => $referenceJoinedAt]);
    OwnerContext::withOwner(null, function () use ($user, $venue, $venueJoinedAt): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $venue->getMorphClass(),
            'followable_id' => $venue->getKey(),
            'status' => 'active',
            'followed_at' => $venueJoinedAt,
        ]);
    });
    app(ManageInteractionsAction::class)->bookmark($user, $sharedEvent);
    $user->respond($sharedEvent, 'going');
    $sharedEvent->members()->attach($user->id, ['joined_at' => $eventJoinedAt]);

    $registration = Registration::factory()
        ->forRegistrant($user)
        ->create([
            'event_id' => $sharedEvent->id,
        ]);
    $ownCheckin = EventCheckin::factory()->create([
        'event_id' => $sharedEvent->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
    ]);
    $verifiedCheckin = EventCheckin::factory()->create([
        'event_id' => $sharedEvent->id,
        'verified_by_user_id' => $user->id,
    ]);
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'API Restore Search',
    ]);
    $donationChannel = DonationChannel::factory()->create([
        'verified_by' => $user->id,
        'status' => 'verified',
        'verified_at' => now(),
    ]);
    $apiNotificationSetting = createTestRecord(CommunicationPreference::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => null,
        'category' => null,
        'locale' => 'ms',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);
    $apiScopedPreference = createTestRecord(CommunicationPreference::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->id,
        'channel' => 'email',
        'category' => 'event_updates',
        'scope_type' => 'topic',
        'scope_key' => 'api-restore-rule',
        'enabled_at' => now(),
    ]);

    $plainTextToken = $user->createToken('restore-flow-token')->plainTextToken;

    $this->withToken($plainTextToken)
        ->deleteJson(route('api.user.destroy'))
        ->assertOk()
        ->assertJsonPath('message', 'Account deleted successfully.');

    assertDatabaseMissing('users', ['id' => $user->id]);
    assertDatabaseMissing('personal_access_tokens', [
        'tokenable_type' => User::class,
        'tokenable_id' => $user->id,
    ]);
    expect($ownedEvent->fresh()->owner_id)->toBeNull()
        ->and($submittedEvent->fresh()->owner_id)->toBeNull();
    assertDatabaseHas('event_registrations', [
        'id' => $registration->id,
        'registrant_type' => null,
        'registrant_id' => null,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $ownCheckin->id,
        'attendee_type' => null,
        'attendee_id' => null,
    ]);
    assertDatabaseMissing('saved_searches', ['id' => $savedSearch->id]);
    assertDatabaseHas('communication_preferences', ['id' => $apiScopedPreference->id]);
    assertDatabaseMissing($modelHasRolesTable, [
        $modelMorphKey => $user->id,
        'model_type' => $user->getMorphClass(),
    ]);

    $deletedModel = DeletedModel::query()
        ->where('key', $user->id)
        ->where('model', $user->getMorphClass())
        ->firstOrFail();

    expect($deletedModel->values)
        ->toMatchArray([
            'name' => 'API Restore Target',
            'email' => 'api-restore-target@example.test',
        ])
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');

    $restoredUser = User::restoreDeletedUser($deletedModel->key);

    expect($restoredUser->getKey())->toBe($user->getKey());

    assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'API Restore Target',
        'email' => 'api-restore-target@example.test',
    ]);
    expect($ownedEvent->fresh()->owner_id)->toBe($user->id)
        ->and($submittedEvent->fresh()->owner_id)->toBe($user->id);
    assertDatabaseHas($institution->members()->getTable(), [
        'institution_id' => $institution->id,
        'user_id' => $user->id,
        'joined_at' => $institutionJoinedAt->toDateTimeString(),
    ]);
    assertDatabaseHas($person->members()->getTable(), [
        'person_id' => $person->id,
        'user_id' => $user->id,
        'joined_at' => $personJoinedAt->toDateTimeString(),
    ]);
    assertDatabaseHas($reference->members()->getTable(), [
        'reference_id' => $reference->id,
        'user_id' => $user->id,
        'joined_at' => $referenceJoinedAt->toDateTimeString(),
    ]);
    assertDatabaseHas((new Follow)->getTable(), [
        'followable_id' => $venue->id,
        'follower_id' => $user->id,
    ]);
    assertDatabaseHas('engagement_bookmarks', [
        'bookmarkable_type' => $sharedEvent->getMorphClass(),
        'bookmarkable_id' => $sharedEvent->id,
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'status' => 'active',
    ]);
    assertDatabaseHas(config('engagement.database.tables.responses'), [
        'respondable_id' => $sharedEvent->id,
        'responder_id' => $user->id,
        'response_type' => 'going',
    ]);
    assertDatabaseHas('event_members', [
        'event_id' => $sharedEvent->id,
        'user_id' => $user->id,
        'joined_at' => $eventJoinedAt->toDateTimeString(),
    ]);
    $restoredRegistration = Registration::query()->find($registration->id);

    expect($restoredRegistration)->not->toBeNull()
        ->and($restoredRegistration?->isForUser($user))->toBeTrue();
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $ownCheckin->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
    ]);
    assertDatabaseHas((new EventCheckin)->getTable(), [
        'id' => $verifiedCheckin->id,
        'verified_by_user_id' => $user->id,
    ]);
    assertDatabaseHas('saved_searches', [
        'id' => $savedSearch->id,
        'name' => 'API Restore Search',
    ]);
    assertDatabaseHas('donation_channels', [
        'id' => $donationChannel->id,
        'verified_by' => $user->id,
    ]);
    assertDatabaseHas('communication_preferences', [
        'id' => $apiNotificationSetting->id,
        'recipient_id' => $user->id,
        'locale' => 'ms',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);
    assertDatabaseHas('communication_preferences', [
        'id' => $apiScopedPreference->id,
        'recipient_id' => $user->id,
        'scope_key' => 'api-restore-rule',
    ]);
    assertDatabaseHas($modelHasRolesTable, [
        $modelMorphKey => $user->id,
        'model_type' => $user->getMorphClass(),
    ]);
    assertDatabaseMissing('personal_access_tokens', [
        'tokenable_type' => User::class,
        'tokenable_id' => $user->id,
    ]);
});

it('does not overwrite records reassigned after the user was deleted', function (): void {
    $deletedUser = User::factory()->create();
    $newOwner = User::factory()->create();
    $event = Event::factory()->create([
        'owner_type' => $deletedUser->getMorphClass(),
        'owner_id' => $deletedUser->id,
    ]);

    $deletedUser->delete();

    $event = $event->fresh();
    $event->forceFill([
        'owner_type' => $newOwner->getMorphClass(),
        'owner_id' => $newOwner->id,
    ])->saveQuietly();

    User::restoreDeletedUser($deletedUser->id);

    expect($event->fresh()->owner_id)->toBe($newOwner->id)
        ->and($event->fresh()->owner_type)->toBe($newOwner->getMorphClass());
});

it('rolls back the user restore when restoring a related snapshot fails', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $socialAccount = SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'rollback-original',
    ]);

    $user->delete();

    DB::table('socialite')->insert([
        'id' => $socialAccount->id,
        'user_id' => $otherUser->id,
        'provider' => 'github',
        'provider_id' => 'rollback-conflict',
        'avatar_url' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => User::restoreDeletedUser($user->id))->toThrow(RuntimeException::class, 'Social account restoration failed.');

    assertDatabaseMissing('users', [
        'id' => $user->id,
    ]);

    assertDatabaseHas('deleted_models', [
        'key' => $user->id,
        'model' => $user->getMorphClass(),
    ]);
});

it('preserves moderation attribution for different actor types', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create();
    $accountId = (string) $user->getKey();

    OwnerContext::withOwner(null, function () use ($user, $event, $accountId): void {
        $attributes = [
            'actionable_type' => $event->getMorphClass(),
            'actionable_id' => $event->getKey(),
            'actioned_by_id' => $accountId,
        ];
        $own = ModerationReview::factory()->create([...$attributes, 'actioned_by_type' => $user->getMorphClass()]);
        $other = ModerationReview::factory()->create([...$attributes, 'actioned_by_type' => $event->getMorphClass()]);
        $history = app(ModerationActionHistory::class);

        expect($history->idsForAccount($accountId))->toBe([(string) $own->getKey()]);
        $history->detachAccount($accountId);

        expect($own->fresh()->actioned_by_id)->toBeNull()
            ->and($other->fresh()->actioned_by_id)->toBe($accountId)
            ->and(fn () => $history->restoreAccount($accountId, [(string) $own->getKey(), (string) $other->getKey(), 'invalid-id']))->toThrow(InvalidArgumentException::class)
            ->and($own->fresh()->actioned_by_id)->toBeNull();

        $history->restoreAccount($accountId, [(string) $own->getKey(), (string) $other->getKey()]);

        expect($own->fresh()->actioned_by_type)->toBe($user->getMorphClass())
            ->and($own->fresh()->actioned_by_id)->toBe($accountId)
            ->and($other->fresh()->actioned_by_type)->toBe($event->getMorphClass());
    });
});

it('restores contribution attribution across batches without replacing existing attribution', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $requests = ContributionRequest::factory()->count(501)->createQuietly([
        'proposer_id' => null,
        'reviewer_id' => null,
    ]);
    $retained = ContributionRequest::factory()->create([
        'proposer_id' => $other->getKey(),
        'reviewer_id' => $other->getKey(),
    ]);
    $ids = $requests->modelKeys();

    app(ManageContributionAccountAttributionAction::class)->restore((string) $user->getKey(), [
        'proposer_ids' => [...$ids, $ids[0], $retained->getKey(), 'invalid-id'],
        'reviewer_ids' => [...$ids, $retained->getKey(), []],
    ]);

    expect(ContributionRequest::query()->where('proposer_id', $user->getKey())->where('reviewer_id', $user->getKey())->count())->toBe(501)
        ->and($retained->fresh()->proposer_id)->toBe($other->getKey())
        ->and($retained->fresh()->reviewer_id)->toBe($other->getKey());
});

it('rejects communication snapshot rows belonging to a different recipient', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $preference = createTestRecord(CommunicationPreference::class, [
        'recipient_type' => $other->getMorphClass(),
        'recipient_id' => $other->getKey(),
        'channel' => null,
        'category' => null,
        'locale' => 'ms',
        'timezone' => 'UTC',
    ]);
    $destination = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $other->getMorphClass(),
        'recipient_id' => $other->getKey(),
        'channel' => 'push',
        'address' => 'snapshot-destination',
        'status' => 'active',
        'is_primary' => true,
    ]);
    $action = app(ManageCommunicationsAccountLifecycleAction::class);
    $snapshot = $action->snapshot((string) $other->getKey());
    $action->detach((string) $other->getKey());

    $action->restore((string) $user->getKey(), $snapshot);

    assertDatabaseMissing('communication_preferences', ['id' => $preference->getKey()]);
    assertDatabaseMissing('communication_destinations', ['id' => $destination->getKey()]);

    $action->restore((string) $other->getKey(), $snapshot);

    assertDatabaseHas('communication_preferences', ['id' => $preference->getKey(), 'recipient_id' => $other->getKey()]);
    assertDatabaseHas('communication_destinations', ['id' => $destination->getKey(), 'recipient_id' => $other->getKey()]);
});

it('rejects invalid membership restoration roles without restoring any pivots', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    addTestMember($institution, $user, MemberRole::Admin);
    addTestMember($person, $user, MemberRole::Editor);

    $action = app(MembershipAccountStateAction::class);
    $snapshot = $action->snapshot((string) $user->getKey());
    $action->detach((string) $user->getKey());

    unset($snapshot['person_members'][0]['role']);

    expect(fn () => $action->restore((string) $user->getKey(), $snapshot))
        ->toThrow(RuntimeException::class, 'Invalid membership restoration role.')
        ->and($institution->members()->whereKey($user->getKey())->exists())->toBeFalse()
        ->and($person->members()->whereKey($user->getKey())->exists())->toBeFalse();
});

it('does not restore membership pivots for a different account', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $institution = Institution::factory()->create();
    $institution->members()->attach($other->getKey(), ['role' => MemberRole::Admin->spatieRoleName()]);

    $action = app(MembershipAccountStateAction::class);
    $snapshot = $action->snapshot((string) $other->getKey());
    $action->detach((string) $other->getKey());

    expect(fn () => $action->restore((string) $user->getKey(), $snapshot))
        ->toThrow(RuntimeException::class, 'Invalid membership restoration row.')
        ->and($institution->members()->exists())->toBeFalse();

    $action->restore((string) $other->getKey(), $snapshot);

    expect($institution->members()->whereKey($other->getKey())->exists())->toBeTrue();
});

it('rejects scoped authorization snapshot rows for another account', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $other, MemberRole::Admin);

    $store = app(ScopedMembershipRoleStore::class);
    $snapshot = $store->snapshot((string) $other->getKey());
    expect($snapshot['scoped_roles'])->not->toBeEmpty();

    $store->detach((string) $other->getKey());
    expect(fn () => $store->restore((string) $user->getKey(), $snapshot))
        ->toThrow(AuthorizationException::class)
        ->and($store->snapshot((string) $other->getKey())['scoped_roles'])->toBeEmpty()
        ->and($store->snapshot((string) $user->getKey())['scoped_roles'])->toBeEmpty();

    $store->restore((string) $other->getKey(), $snapshot);

    expect($store->snapshot((string) $other->getKey())['scoped_roles'])->toHaveSameSize($snapshot['scoped_roles']);
});

it('does not restore global authorization from another account snapshot', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    Authz::withScope(null, function () use ($other): void {
        Role::findOrCreate('snapshot-foreign-role', 'web');
        $other->assignRole('snapshot-foreign-role');
    }, $other);

    $other->delete();
    $user->delete();

    $otherDeleted = DeletedModel::query()->where('key', $other->getKey())->where('model', $other->getMorphClass())->firstOrFail();
    $userDeleted = DeletedModel::query()->where('key', $user->getKey())->where('model', $user->getMorphClass())->firstOrFail();
    $values = $userDeleted->values;
    $values['deleted_relations_snapshot']['authorization'] = $otherDeleted->values['deleted_relations_snapshot']['authorization'];
    $userDeleted->forceFill(['values' => $values])->save();

    expect(fn () => User::restoreDeletedUser($user->getKey()))
        ->toThrow(AuthorizationException::class);

    $table = (string) config('permission.table_names.model_has_roles');
    $modelKey = (string) config('permission.column_names.model_morph_key');
    expect(DB::table($table)->where($modelKey, $other->getKey())->count())->toBe(0)
        ->and(DB::table($table)->where($modelKey, $user->getKey())->count())->toBe(0);
});

it('restores event submissions in bounded batches without overwriting an assigned submitter', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->create();
    $submissions = EventSubmission::factory()->count(501)->createQuietly([
        'event_id' => $event->getKey(),
        'submitter_type' => null,
        'submitter_id' => null,
    ]);
    $retained = EventSubmission::factory()->create([
        'event_id' => $event->getKey(),
        'submitter_type' => $other->getMorphClass(),
        'submitter_id' => $other->getKey(),
    ]);
    $ids = $submissions->modelKeys();

    app(RestoreEventAccountOwnershipAction::class)->handle((string) $user->getKey(), [
        'event_submission_ids' => [...$ids, $ids[0], $retained->getKey(), 'invalid-id'],
    ]);

    expect(EventSubmission::query()->where('submitter_id', $user->getKey())->count())->toBe(501)
        ->and($retained->fresh()->submitter_id)->toBe($other->getKey());
});

it('preserves a social identity linked to a different account after deletion', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $link = SocialAccount::factory()->create(['user_id' => $user->getKey()]);
    $action = app(SocialAccountLifecycleAction::class);
    $snapshot = $action->snapshot((string) $user->getKey());
    $action->detach((string) $user->getKey());

    $replacement = SocialAccount::factory()->create([
        'user_id' => $other->getKey(),
        'provider' => $link->provider,
        'provider_id' => $link->provider_id,
    ]);

    $action->restore((string) $user->getKey(), $snapshot);
    $action->restore((string) $other->getKey(), $snapshot);

    assertDatabaseMissing('socialite', ['id' => $link->getKey()]);
    assertDatabaseHas('socialite', ['id' => $replacement->getKey(), 'user_id' => $other->getKey()]);
});

it('restores saved searches only for the expected owner', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $search = SavedSearchFactory::new()->create(['user_id' => $other->getKey()]);
    $attributes = $search->attributesToArray();
    $search->deleteQuietly();

    $commands = app(SavedSearchCommands::class);
    expect(fn () => $commands->restore($user->getMorphClass(), (string) $user->getKey(), [$attributes]))
        ->toThrow(InvalidArgumentException::class);

    assertDatabaseMissing('saved_searches', ['id' => $search->getKey()]);

    $commands->restore($other->getMorphClass(), (string) $other->getKey(), [$attributes, $attributes]);

    assertDatabaseHas('saved_searches', ['id' => $search->getKey(), 'user_id' => $other->getKey()]);
});

it('restores registration attribution in bounded batches without replacing current registrants', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->create();
    $registrations = Registration::factory()->count(501)->createQuietly([
        'event_id' => $event->getKey(),
        'registrant_type' => null,
        'registrant_id' => null,
    ]);
    $retained = Registration::factory()->createQuietly([
        'event_id' => $event->getKey(),
        'registrant_type' => $other->getMorphClass(),
        'registrant_id' => $other->getKey(),
    ]);
    $ids = $registrations->modelKeys();

    app(ManageRegistrationAccountLinksAction::class)->restore((string) $user->getKey(), $user->getMorphClass(), [
        'registration_ids' => [...$ids, $ids[0], $retained->getKey(), 'invalid-id'],
    ]);

    expect(Registration::query()->where('registrant_id', $user->getKey())->count())->toBe(501)
        ->and($retained->fresh()->registrant_id)->toBe($other->getKey());
});

it('ignores malformed share profile and child snapshot identifiers', function (): void {
    $user = User::factory()->create();
    $affiliate = new Affiliate([
        'code' => 'snapshot-shape-test',
        'name' => 'Snapshot Shape Test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 0,
        'currency' => 'MYR',
        'metadata' => ['share_tracking_profile' => true, 'profile_kind' => 'member'],
        'activated_at' => now(),
    ]);
    $affiliate->assignOwner($user);
    $affiliate->save();

    $action = app(App\Features\ShareTracking\Contributors\ShareTrackingAccountLifecycleContributor::class);
    $snapshot = $action->snapshot((string) $user->getKey());
    $malformed = $snapshot;
    $malformed['affiliate']['id'] = 'invalid-uuid';
    $action->restore((string) $user->getKey(), $malformed);

    $snapshot['links'] = 'invalid-section';
    $snapshot['attributions'] = [['id' => ['invalid'], 'affiliate_id' => $affiliate->getKey()]];
    $snapshot['touchpoints'] = [['id' => 'invalid-uuid', 'affiliate_id' => $affiliate->getKey()]];
    $action->restore((string) $user->getKey(), $snapshot);

    expect(Affiliate::query()->withoutOwnerScope()->where('code', 'snapshot-shape-test')->count())->toBe(1);
});

it('preserves live communication destinations when restoring an older snapshot', function (): void {
    $user = User::factory()->create();
    $destination = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'channel' => 'push',
        'address' => 'restore-live-installation',
        'external_id' => 'original-token',
        'status' => 'active',
    ]);
    $action = app(ManageCommunicationsAccountLifecycleAction::class);
    $snapshot = $action->snapshot((string) $user->getKey());
    $destination->forceFill(['external_id' => 'live-token'])->save();

    $action->restore((string) $user->getKey(), $snapshot);

    expect($destination->fresh()->external_id)->toBe('live-token');
});

it('rolls back account restoration when a membership has a replacement owner', function (): void {
    $formerOwner = User::factory()->create();
    $replacement = User::factory()->create();
    $person = Person::factory()->create();
    $ownerRole = MemberRole::Owner->spatieRoleName();
    $person->members()->attach($formerOwner->id, ['role' => $ownerRole]);

    $formerOwnerId = $formerOwner->getKey();
    $formerOwner->delete();
    $person->members()->attach($replacement->id, ['role' => $ownerRole]);

    expect(fn () => User::restoreDeletedUser($formerOwnerId))
        ->toThrow(RuntimeException::class, 'Membership ownership changed after the account was deleted.')
        ->and(User::query()->whereKey($formerOwnerId)->exists())->toBeFalse()
        ->and($person->members()->wherePivot('role', $ownerRole)->sole()->getKey())->toBe($replacement->getKey());
});

it('rolls back restored share history and the account on a conflicting attribution capability', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $createProfile = static function (User $owner, string $code): Affiliate {
        $affiliate = new Affiliate([
            'code' => $code,
            'name' => $code,
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage->value,
            'commission_rate' => 0,
            'currency' => 'MYR',
            'metadata' => ['share_tracking_profile' => true, 'profile_kind' => 'member'],
            'activated_at' => now(),
        ]);
        $affiliate->assignOwner($owner);
        $affiliate->saveOrFail();

        return $affiliate;
    };

    $profile = $createProfile($user, 'restore-collision-original');
    $otherProfile = $createProfile($other, 'restore-collision-replacement');
    $link = AffiliateLink::query()->create([
        'affiliate_id' => $profile->getKey(),
        'destination_url' => 'https://ilmu360.test/events/restore-collision',
        'tracking_url' => 'https://ilmu360.test/r/restore-collision',
        'custom_slug' => 'restore-collision',
    ]);
    $cookie = 'restore-collision-'.Str::uuid();
    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $profile->getKey(),
        'affiliate_code' => $profile->code,
        'affiliate_link_id' => $link->getKey(),
        'cookie_value' => $cookie,
        'expires_at' => now()->addDay(),
    ]);
    $attribution->forceFill(['owner_type' => $user->getMorphClass(), 'owner_id' => (string) $user->getKey()])->saveOrFail();

    $user->delete();
    assertDatabaseMissing($profile->getTable(), ['id' => $profile->getKey()]);
    assertDatabaseMissing($attribution->getTable(), ['id' => $attribution->getKey()]);

    $replacement = AffiliateAttribution::query()->create([
        'affiliate_id' => $otherProfile->getKey(),
        'affiliate_code' => $otherProfile->code,
        'cookie_value' => $cookie,
        'expires_at' => now()->addDay(),
    ]);
    $replacement->forceFill(['owner_type' => $other->getMorphClass(), 'owner_id' => (string) $other->getKey()])->saveOrFail();

    expect(fn () => User::restoreDeletedUser($user->getKey()))
        ->toThrow(Illuminate\Database\QueryException::class);

    assertDatabaseMissing('users', ['id' => $user->getKey()]);
    assertDatabaseMissing($profile->getTable(), ['id' => $profile->getKey()]);
    assertDatabaseMissing($link->getTable(), ['id' => $link->getKey()]);
    assertDatabaseMissing($attribution->getTable(), ['id' => $attribution->getKey()]);
    assertDatabaseHas($replacement->getTable(), [
        'id' => $replacement->getKey(),
        'affiliate_id' => $otherProfile->getKey(),
        'owner_id' => $other->getKey(),
        'cookie_value' => $cookie,
    ]);
    assertDatabaseHas('deleted_models', ['key' => $user->getKey(), 'model' => $user->getMorphClass()]);
});
