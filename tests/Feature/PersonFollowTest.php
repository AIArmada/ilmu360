<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Livewire\Livewire;

it('allows an authenticated user to follow a person', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get(route('persons.show', $person))
        ->assertSuccessful()
        ->assertSee(__('Ikuti'));

    expect(OwnerContext::withOwner(null, fn () => $user->isFollowing($person)))->toBeFalse();

    Livewire::actingAs($user)
        ->test('pages.persons.show', ['person' => $person])
        ->assertSet('isFollowing', false)
        ->call('toggleFollow')
        ->assertSet('isFollowing', true);

    expect(OwnerContext::withOwner(null, fn () => $user->isFollowing($person)))->toBeTrue();
});

it('allows an authenticated user to unfollow a person', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    OwnerContext::withOwner(null, fn () => $user->follow($person));
    expect(OwnerContext::withOwner(null, fn () => $user->isFollowing($person)))->toBeTrue();

    Livewire::actingAs($user)
        ->test('pages.persons.show', ['person' => $person])
        ->assertSet('isFollowing', true)
        ->call('toggleFollow')
        ->assertSet('isFollowing', false);

    expect(OwnerContext::withOwner(null, fn () => $user->isFollowing($person)))->toBeFalse();
});

it('keeps the person detail sections revealed after following', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    Inspiration::factory()->locale(app()->getLocale())->create();

    Livewire::actingAs($user)
        ->test('pages.persons.show', ['person' => $person])
        ->assertSee('scroll-reveal reveal-up revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed" x-data="{ showComicModal: false, showMediaModal: false }"', false)
        ->call('toggleFollow')
        ->assertSet('isFollowing', true)
        ->assertSee('scroll-reveal reveal-up revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed" x-data="{ showComicModal: false, showMediaModal: false }"', false);
});

it('redirects guest to login when trying to follow', function () {
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    Livewire::test('pages.persons.show', ['person' => $person])
        ->call('toggleFollow')
        ->assertRedirect(route('login', ['redirect' => route('persons.show', $person, false)]));
});

it('returns correct followingPersons relationship', function () {
    $user = User::factory()->create();
    $person1 = Person::factory()->create(['status' => 'verified']);
    $person2 = Person::factory()->create(['status' => 'verified']);

    OwnerContext::withOwner(null, fn () => $user->follow($person1));
    OwnerContext::withOwner(null, fn () => $user->follow($person2));

    $ids = app(SubjectFollows::class)->followedSubjectIds(
        (string) $user->getKey(),
        EngagementSubjectType::Person,
    );

    expect($ids)->toHaveCount(2)
        ->toContain((string) $person1->id, (string) $person2->id);
});

it('keeps follower records readable through engagement queries', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    OwnerContext::withOwner(null, fn () => $user1->follow($person));
    OwnerContext::withOwner(null, fn () => $user2->follow($person));

    expect($person->follows()->active()->count())->toBe(2)
        ->and(OwnerContext::withOwner(null, fn () => $user1->isFollowing($person)))->toBeTrue()
        ->and(OwnerContext::withOwner(null, fn () => $user2->isFollowing($person)))->toBeTrue()
        ->and($user1->isFollowing(null))->toBeFalse();
});

it('cleans up followings when user is deleted', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    OwnerContext::withOwner(null, fn () => $user->follow($person));
    expect(OwnerContext::withOwner(null, fn () => $user->isFollowing($person)))->toBeTrue();

    $user->delete();

    expect(
        OwnerContext::withOwner(null, fn () => Follow::forFollower($user)->exists())
    )->toBeFalse();
});
