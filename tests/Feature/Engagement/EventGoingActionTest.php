<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use App\Features\Engagement\Actions\MarkEventGoingAction;
use App\Features\Engagement\Actions\RemoveEventGoingAction;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Features\Events\Models\Event;
use App\Features\Registration\Models\Registration;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

function d4cGoingShareCookie(TestCase $testCase, Event $event, User $sharer): string
{
    app(AffiliatesShareTrackingService::class)->createOrReuseLink($sharer, route('events.show', $event), 'Majlis', 'web');

    $affiliate = Affiliate::query()
        ->where('owner_type', $sharer->getMorphClass())
        ->where('owner_id', $sharer->getKey())
        ->firstOrFail();

    $link = AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->firstOrFail();

    $response = $testCase->get(route('events.show', $event).'?share='.$link->custom_slug);
    $response->assertOk();

    return (string) $response->getCookie((string) config('share-tracking.cookie.name'))?->getValue();
}

function d4cGoingConversionStatus(AffiliateConversion $conversion): string
{
    $status = $conversion->status;

    return $status instanceof ConversionStatus
        ? $status->getValue()
        : (string) $status;
}

function d4cGoingRegistrationEvent(): Event
{
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $event->accessPolicy()->updateOrCreate([], [
        'registration_required' => true,
        'capacity' => 50,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    return $event;
}

it('reports created only for the first going and records one share outcome', function (): void {
    $user = User::factory()->create();
    $event = d4cGoingRegistrationEvent();

    $first = app(MarkEventGoingAction::class)->handle($event, $user);
    $second = app(MarkEventGoingAction::class)->handle($event, $user);

    expect($first['status'])->toBe('created')
        ->and($first['response_created'])->toBeTrue()
        ->and($first['going_count'])->toBe(1)
        ->and($second['status'])->toBe('existing')
        ->and($second['response_created'])->toBeFalse()
        ->and($second['going_count'])->toBe(1)
        ->and(Response::query()->where('response_type', 'going')->active()->count())->toBe(1)
        ->and(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(1)
        ->and(Registration::query()->where('event_id', $event->getKey())->forUser($user)->active()->count())->toBe(1);

    $response = Response::query()->where('response_type', 'going')->active()->sole();
    $businessKey = ShareOutcomeBusinessKey::eventGoing((string) $response->getKey());

    expect(ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->count())->toBe(1);
});

it('removes only an active going row and reports idempotent replays', function (): void {
    $user = User::factory()->create();
    $event = d4cGoingRegistrationEvent();

    app(MarkEventGoingAction::class)->handle($event, $user);

    $first = app(RemoveEventGoingAction::class)->handle($event, $user);
    $second = app(RemoveEventGoingAction::class)->handle($event, $user);

    expect($first['deleted'])->toBeTrue()
        ->and($first['going_count'])->toBe(0)
        ->and($second['deleted'])->toBeFalse()
        ->and($second['going_count'])->toBe(0)
        ->and($event->goingBy()->forResponder($user)->active()->exists())->toBeFalse()
        ->and(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(0)
        ->and(ShareOutcomeCorrection::query()->count())->toBe(0);
});

it('records one going outcome and reverses it only across real api transitions', function (): void {
    $sharer = User::factory()->create();
    $visitor = User::factory()->create();
    $event = d4cGoingRegistrationEvent();

    $cookieName = (string) config('share-tracking.cookie.name');
    $cookie = d4cGoingShareCookie($this, $event, $sharer);

    Sanctum::actingAs($visitor);

    $this->withCredentials()->withCookie($cookieName, $cookie)
        ->putJson(route('api.events.going.update', $event))
        ->assertCreated();
    $this->withCredentials()->withCookie($cookieName, $cookie)
        ->putJson(route('api.events.going.update', $event))
        ->assertOk();

    expect(AffiliateConversion::query()->where('conversion_type', ShareOutcomeType::EventGoing->value)->count())->toBe(1);

    $response = Response::query()
        ->where('responder_type', $visitor->getMorphClass())
        ->where('responder_id', $visitor->getKey())
        ->where('respondable_id', $event->getKey())
        ->where('response_type', 'going')
        ->firstOrFail();

    $businessKey = ShareOutcomeBusinessKey::eventGoing((string) $response->getKey());

    $this->withCredentials()->withCookie($cookieName, $cookie)
        ->deleteJson(route('api.events.going.destroy', $event))
        ->assertOk();
    $this->withCredentials()->withCookie($cookieName, $cookie)
        ->deleteJson(route('api.events.going.destroy', $event))
        ->assertOk();

    $conversion = AffiliateConversion::query()->where('conversion_type', ShareOutcomeType::EventGoing->value)->sole();

    expect(d4cGoingConversionStatus($conversion))->toBe('reversed')
        ->and(ShareOutcomeCorrection::query()->where('business_key', $businessKey)->count())->toBe(1)
        ->and(ShareOutcomeCorrection::query()->where('business_key', $businessKey)->value('reason'))->toBe('going_removed');
});

it('records and reverses the going response through the engagement share outcomes contract', function (): void {
    $user = User::factory()->create();
    $event = d4cGoingRegistrationEvent();
    $request = Request::create(route('events.show', $event));
    $recorded = null;
    $reversed = null;

    $outcomes = Mockery::mock(EngagementShareOutcomes::class);
    $outcomes->shouldReceive('recordResponse')
        ->once()
        ->withArgs(function (
            string $responseId,
            ?ShareSubject $subject,
            ?AccountActor $actor,
            ?ShareRequestContext $receivedRequest,
            array $metadata,
            ?CarbonInterface $occurredAt,
        ) use (&$recorded): bool {
            $recorded = ['responseId' => $responseId, 'subject' => $subject, 'actor' => $actor, 'receivedRequest' => $receivedRequest, 'metadata' => $metadata, 'occurredAt' => $occurredAt];

            return true;
        });
    $outcomes->shouldReceive('reverseResponse')
        ->once()
        ->withArgs(function (
            string $responseId,
            string $reason,
            ?AccountActor $actor,
        ) use (&$reversed): bool {
            $reversed = ['responseId' => $responseId, 'reason' => $reason, 'actor' => $actor];

            return true;
        });

    $this->app->instance(EngagementShareOutcomes::class, $outcomes);

    app(MarkEventGoingAction::class)->handle($event, $user, $request);
    app(MarkEventGoingAction::class)->handle($event, $user, $request);

    $removed = app(RemoveEventGoingAction::class)->handle($event, $user);
    app(RemoveEventGoingAction::class)->handle($event, $user);

    $response = Response::query()->where('response_type', 'going')->firstOrFail();

    expect($recorded['responseId'])->toBe((string) $response->getKey())
        ->and($recorded['subject'])->toBeInstanceOf(ShareSubject::class)
        ->and($recorded['subject']?->type)->toBe('event')
        ->and($recorded['subject']?->id)->toBe((string) $event->getKey())
        ->and($recorded['subject']?->title)->toBe($event->title)
        ->and($recorded['actor']?->actorId())->toBe((string) $user->getKey())
        ->and($recorded['receivedRequest']?->toRequest())->toBe($request)
        ->and($recorded['metadata'])->toBe([
            'subject_id' => $event->getKey(),
            'subject_type' => $event->getMorphClass(),
        ])
        ->and($recorded['occurredAt']?->equalTo($response->created_at))->toBeTrue()
        ->and($removed['deleted'])->toBeTrue()
        ->and($reversed['responseId'])->toBe((string) $response->getKey())
        ->and($reversed['reason'])->toBe('going_removed')
        ->and($reversed['actor']?->actorId())->toBe((string) $user->getKey());
});

it('locks the event row before writing the going response', function (): void {
    $user = User::factory()->create();
    $event = d4cGoingRegistrationEvent();
    $queries = [];

    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(MarkEventGoingAction::class)->handle($event, $user);

    $lockIndex = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, '"events"') && str_contains($sql, 'for update'));
    $responseIndex = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, 'insert into') && str_contains($sql, 'responses'));

    expect($lockIndex)->not->toBeFalse()
        ->and($responseIndex)->not->toBeFalse()
        ->and($lockIndex)->toBeLessThan($responseIndex);
});
