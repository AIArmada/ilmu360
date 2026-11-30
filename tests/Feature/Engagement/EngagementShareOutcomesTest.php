<?php

declare(strict_types=1);

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Features\Engagement\Contributors\EngagementAccountLifecycleContributor;
use App\Features\Events\Actions\Delete\CleanupEventAction;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Features\ShareTracking\Api\Enums\ShareSubjectType;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Services\EngagementOutcomeRecorder;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * @return array{0: EngagementOutcomeRecorder, 1: Mockery\MockInterface&ShareTrackingContract}
 */
function d4aEngagementOutcomeRecorder(): array
{
    $tracking = Mockery::mock(ShareTrackingContract::class);

    return [
        new EngagementOutcomeRecorder($tracking, app(ShareOutcomeReversals::class)),
        $tracking,
    ];
}

it('binds the engagement share outcomes contract to the root recorder', function (): void {
    expect(app(EngagementShareOutcomes::class))->toBeInstanceOf(EngagementOutcomeRecorder::class);
});

it('records bookmark outcomes with the event save business key and the caller metadata shape', function (): void {
    [$recorder, $tracking] = d4aEngagementOutcomeRecorder();

    $bookmarkId = (string) Str::uuid();
    $event = Event::factory()->create();
    $user = User::factory()->create();
    $request = Request::create('/events');
    $occurredAt = CarbonImmutable::parse('2026-11-12 09:00:00', 'UTC');
    $metadata = ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()];
    $subject = ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), $event->title);

    $tracking->shouldReceive('recordOutcome')
        ->once()
        ->withArgs(fn (ShareOutcomeType $type, string $businessKey, ?ShareSubject $subject, ?AccountActor $actor, ?ShareRequestContext $receivedRequest, array $receivedMetadata, ?CarbonImmutable $receivedOccurredAt): bool => $type === ShareOutcomeType::EventSave
            && $businessKey === ShareOutcomeBusinessKey::eventSave($bookmarkId)
            && $subject instanceof ShareSubject
            && $subject->type === ShareSubjectType::Event->value
            && $subject->id === (string) $event->getKey()
            && $subject->title === $event->title
            && $actor?->actorId() === (string) $user->getKey()
            && $receivedRequest?->toRequest() === $request
            && $receivedMetadata === $metadata
            && $receivedOccurredAt?->equalTo($occurredAt) === true)
        ->andReturnNull();

    $recorder->recordBookmark($bookmarkId, $subject, $user, ShareRequestContext::fromRequest($request), $metadata, $occurredAt);
});

it('records going responses with the event going business key', function (): void {
    [$recorder, $tracking] = d4aEngagementOutcomeRecorder();

    $responseId = (string) Str::uuid();
    $event = Event::factory()->create();
    $user = User::factory()->create();
    $metadata = ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()];

    $tracking->shouldReceive('recordOutcome')
        ->once()
        ->withArgs(fn (ShareOutcomeType $type, string $businessKey): bool => $type === ShareOutcomeType::EventGoing
            && $businessKey === ShareOutcomeBusinessKey::eventGoing($responseId))
        ->andReturnNull();

    $recorder->recordResponse(
        $responseId,
        ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), $event->title),
        $user,
        null,
        $metadata,
    );
});

it('records follow outcomes with the per-surface metadata shape unchanged', function (): void {
    [$recorder, $tracking] = d4aEngagementOutcomeRecorder();

    $followId = (string) Str::uuid();
    $event = Event::factory()->create();
    $user = User::factory()->create();
    $cardMetadata = ['institution_id' => $event->getKey()];
    $apiMetadata = ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()];

    $subject = ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), $event->title);

    $tracking->shouldReceive('recordOutcome')
        ->once()
        ->withArgs(fn (ShareOutcomeType $type, string $businessKey, ?ShareSubject $subject, ?AccountActor $actor, ?ShareRequestContext $request, array $metadata): bool => $type === ShareOutcomeType::InstitutionFollow
            && $businessKey === ShareOutcomeBusinessKey::follow(ShareOutcomeType::InstitutionFollow, $followId)
            && $metadata === $cardMetadata)
        ->andReturnNull();

    $tracking->shouldReceive('recordOutcome')
        ->once()
        ->withArgs(fn (ShareOutcomeType $type, string $businessKey, ?ShareSubject $subject, ?AccountActor $actor, ?ShareRequestContext $request, array $metadata): bool => $type === ShareOutcomeType::InstitutionFollow
            && $businessKey === ShareOutcomeBusinessKey::follow(ShareOutcomeType::InstitutionFollow, $followId)
            && $metadata === $apiMetadata)
        ->andReturnNull();

    $recorder->recordFollow(ShareOutcomeType::InstitutionFollow, $followId, $subject, $user, null, $cardMetadata);
    $recorder->recordFollow(ShareOutcomeType::InstitutionFollow, $followId, $subject, $user, null, $apiMetadata);
});

it('rejects non-follow outcome types on follow recording', function (): void {
    [$recorder, $tracking] = d4aEngagementOutcomeRecorder();

    $tracking->shouldNotReceive('recordOutcome');

    $recorder->recordFollow(
        ShareOutcomeType::EventSave,
        (string) Str::uuid(),
        null,
        null,
        null,
        [],
    );
})->throws(InvalidArgumentException::class);

it('does not reverse outcomes when account restore or event cleanup deletes engagement rows', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $event = Event::factory()->create();

    $bookmark = $user->bookmark($event);
    $response = $user->respond($event, 'going');

    $recorder = app(EngagementShareOutcomes::class);
    $subject = ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), $event->title);
    $recorder->recordBookmark(
        (string) $bookmark->getKey(),
        $subject,
        $user,
        null,
        ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()],
        $bookmark->bookmarked_at,
    );
    $recorder->recordResponse(
        (string) $response->getKey(),
        $subject,
        $user,
        null,
        ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()],
        $response->responded_at,
    );

    $bookmarkKey = ShareOutcomeBusinessKey::eventSave((string) $bookmark->getKey());
    $responseKey = ShareOutcomeBusinessKey::eventGoing((string) $response->getKey());

    expect(ShareSourceAttributionReceipt::query()->whereIn('business_key', [$bookmarkKey, $responseKey])->count())->toBe(2);

    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot((string) $user->getKey());
    $contributor->detach((string) $user->getKey());
    $contributor->restore((string) $user->getKey(), $snapshot);

    expect(ShareOutcomeCorrection::query()->whereIn('business_key', [$bookmarkKey, $responseKey])->count())->toBe(0);

    app(CleanupEventAction::class)->cleanup((string) $event->getKey());

    expect(ShareOutcomeCorrection::query()->whereIn('business_key', [$bookmarkKey, $responseKey])->count())->toBe(0)
        ->and(ShareSourceAttributionReceipt::query()->whereIn('business_key', [$bookmarkKey, $responseKey])->count())->toBe(2);
});

it('never calls the engagement outcomes contract during account restore or event cleanup', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create();

    $user->bookmark($event);
    $user->respond($event, 'going');
    $user->follow($institution);

    $outcomes = Mockery::mock(EngagementShareOutcomes::class);
    $outcomes->shouldNotReceive('recordBookmark');
    $outcomes->shouldNotReceive('reverseBookmark');
    $outcomes->shouldNotReceive('recordResponse');
    $outcomes->shouldNotReceive('reverseResponse');
    $outcomes->shouldNotReceive('recordFollow');
    $outcomes->shouldNotReceive('reverseFollow');

    $this->app->instance(EngagementShareOutcomes::class, $outcomes);

    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot((string) $user->getKey());
    $contributor->detach((string) $user->getKey());
    $contributor->restore((string) $user->getKey(), $snapshot);

    expect(Follow::query()
        ->where('follower_id', $user->getKey())
        ->where('followable_id', $institution->getKey())
        ->where('status', 'active')
        ->exists())->toBeTrue()
        ->and(Bookmark::query()
            ->where('bookmarker_id', $user->getKey())
            ->where('bookmarkable_id', $event->getKey())
            ->where('status', 'active')
            ->exists())->toBeTrue()
        ->and(Response::query()
            ->where('responder_id', $user->getKey())
            ->where('respondable_id', $event->getKey())
            ->where('response_type', 'going')
            ->where('status', 'active')
            ->exists())->toBeTrue();

    app(CleanupEventAction::class)->cleanup((string) $event->getKey());

    expect(Bookmark::query()->where('bookmarkable_id', $event->getKey())->exists())->toBeFalse()
        ->and(Response::query()->where('respondable_id', $event->getKey())->exists())->toBeFalse();
});
