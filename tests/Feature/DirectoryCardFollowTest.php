<?php

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

function d4dCardShareCookie(TestCase $testCase, string $url, User $sharer): string
{
    app(AffiliatesShareTrackingService::class)->createOrReuseLink($sharer, $url, 'Follow Page', 'web');

    $affiliate = Affiliate::query()
        ->where('owner_type', $sharer->getMorphClass())
        ->where('owner_id', $sharer->getKey())
        ->firstOrFail();

    $link = AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->firstOrFail();

    $response = $testCase->get($url.'?share='.$link->custom_slug);
    $response->assertOk();

    return (string) $response->getCookie((string) config('share-tracking.cookie.name'))?->getValue();
}

function d4dCardConversionStatus(AffiliateConversion $conversion): string
{
    $status = $conversion->status;

    return $status instanceof ConversionStatus
        ? $status->getValue()
        : (string) $status;
}

function directoryFollowSubject(string $type): Institution|Person|Reference
{
    return match ($type) {
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
        'reference' => Reference::factory()->create(['status' => 'verified']),
    };
}

it('toggles directory follows through the parent without nested Livewire cards', function (string $type, string $page): void {
    $user = User::factory()->create();
    $subject = directoryFollowSubject($type);
    $component = Livewire::actingAs($user)->test($page)
        ->assertSee('data-follow-state="not-following"', false)
        ->assertDontSee('components.directory-card-follow', false);

    $component->call('toggleFollow', (string) $subject->id)
        ->assertSee('data-follow-state="following"', false);
    expect($user->isFollowing($subject))->toBeTrue();

    $component->set('followed_only', true)
        ->assertSee('data-follow-state="following"', false)
        ->call('toggleFollow', (string) $subject->id)
        ->assertDontSee('data-follow-icon=', false);
    expect($user->isFollowing($subject))->toBeFalse();
})->with([
    ['institution', 'pages.institutions.index'],
    ['person', 'pages.persons.index'],
    ['reference', 'pages.references.index'],
]);

it('preserves a guest follow return destination', function (): void {
    $subject = directoryFollowSubject('person');
    $returnUrl = route('persons.index', ['search' => 'ustaz'], absolute: false);

    Livewire::withQueryParams(['search' => 'ustaz'])->test('pages.persons.index')
        ->call('toggleFollow', (string) $subject->id)
        ->assertRedirect(route('login', ['redirect' => $returnUrl]));
});

it('retains directory eligibility checks', function (string $type, string $page): void {
    $subject = directoryFollowSubject($type);
    $subject->update(['status' => 'rejected']);
    $user = User::factory()->create();

    Livewire::actingAs($user)->test($page)->call('toggleFollow', (string) $subject->id);
    expect($user->isFollowing($subject))->toBeFalse();
})->with([
    ['institution', 'pages.institutions.index'],
    ['person', 'pages.persons.index'],
    ['reference', 'pages.references.index'],
]);

it('reverses a directory card follow outcome with the typed metadata shape', function (): void {
    $sharer = User::factory()->create();
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $url = route('institutions.show', $institution);
    $cookieName = (string) config('share-tracking.cookie.name');
    $cookie = d4dCardShareCookie($this, $url, $sharer);

    $card = Livewire::withCookie($cookieName, $cookie)
        ->actingAs($visitor)
        ->test('pages.institutions.index');

    $card->call('toggleFollow', (string) $institution->getKey())
        ->assertSee('data-follow-state="following"', false);

    $conversion = AffiliateConversion::query()
        ->where('conversion_type', ShareOutcomeType::InstitutionFollow->value)
        ->sole();

    expect($conversion->metadata)->toBe(['institution_id' => $institution->getKey()]);

    $follow = Follow::query()
        ->where('follower_type', $visitor->getMorphClass())
        ->where('follower_id', $visitor->getKey())
        ->where('followable_id', $institution->getKey())
        ->firstOrFail();
    $businessKey = ShareOutcomeBusinessKey::follow(ShareOutcomeType::InstitutionFollow, (string) $follow->getKey());

    $card->call('toggleFollow', (string) $institution->getKey())
        ->assertSee('data-follow-state="not-following"', false);

    expect(d4dCardConversionStatus($conversion->fresh()))->toBe('reversed')
        ->and(ShareOutcomeCorrection::query()->where('business_key', $businessKey)->count())->toBe(1)
        ->and(ShareOutcomeCorrection::query()->where('business_key', $businessKey)->value('reason'))->toBe('unfollowed');

    $card->call('toggleFollow', (string) $institution->getKey())
        ->assertSee('data-follow-state="following"', false);

    expect(AffiliateConversion::query()
        ->where('conversion_type', ShareOutcomeType::InstitutionFollow->value)
        ->count())->toBe(1)
        ->and(ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->count())->toBe(1)
        ->and(Follow::query()->whereKey($follow->getKey())->value('status'))->toBe(FollowStatus::Active);
});

it('keeps global directory follow state isolated from owner-specific and other-account follows', function (string $type, string $page, EngagementSubjectType $subjectType): void {
    $account = User::factory()->create();
    $otherAccount = User::factory()->create();
    $owner = User::factory()->create();
    $globalSubject = directoryFollowSubject($type);
    $ownedSubject = directoryFollowSubject($type);
    $otherSubject = directoryFollowSubject($type);

    config()->set([
        'engagement.owner.enabled' => true,
        'engagement.owner.include_global' => true,
        'engagement.owner.auto_assign_on_create' => true,
    ]);

    $createFollow = static function (User $actor, Institution|Person|Reference $subject): void {
        Follow::factory()->create([
            'follower_type' => $actor->getMorphClass(),
            'follower_id' => $actor->getKey(),
            'followable_type' => $subject->getMorphClass(),
            'followable_id' => $subject->getKey(),
        ]);
    };

    OwnerContext::withOwner(null, function () use ($createFollow, $account, $globalSubject, $otherAccount, $otherSubject): void {
        $createFollow($account, $globalSubject);
        $createFollow($otherAccount, $otherSubject);
    });
    OwnerContext::withOwner($owner, function () use ($createFollow, $account, $ownedSubject, $subjectType, $globalSubject, $owner): void {
        $createFollow($account, $ownedSubject);
        $reader = app(SubjectFollows::class);

        expect($reader->followedSubjectIds((string) $account->getKey(), $subjectType))
            ->toContain((string) $ownedSubject->getKey());

        $globalIds = OwnerContext::withOwner(null, fn (): array => $reader->followedSubjectIds((string) $account->getKey(), $subjectType));

        expect($globalIds)->toBe([(string) $globalSubject->getKey()])
            ->and(OwnerContext::resolve()?->is($owner))->toBeTrue();
    });

    Livewire::actingAs($account)->test($page)
        ->set('followed_only', true)
        ->assertSee((string) $globalSubject->name)
        ->assertDontSee((string) $ownedSubject->name)
        ->assertDontSee((string) $otherSubject->name);
})->with([
    ['institution', 'pages.institutions.index', EngagementSubjectType::Institution],
    ['person', 'pages.persons.index', EngagementSubjectType::Person],
]);
