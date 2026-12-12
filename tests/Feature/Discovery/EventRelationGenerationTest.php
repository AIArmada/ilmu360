<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Actions\Authoring\SyncEventAssociationsAction;
use App\Features\Events\Actions\Authoring\SyncEventClassificationsAction;
use App\Features\Events\Actions\Authoring\SyncEventLanguagesAction;
use App\Features\Events\Actions\Authoring\SyncEventLocationsAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Platform\Language\Models\Language;
use App\Shared\Cache\DiscoveryCache;
use Database\Seeders\LanguageSeeder;
use Illuminate\Support\Facades\DB;

function eventRelationScheduleVersion(): string
{
    return (string) app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.events_schedule'));
}

function eventRelationPublicEvent(): Event
{
    return Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
}

it('bumps schedule generation when event classifications change, and only then', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    OwnerContext::withOwner(null, function (): void {
        $event = eventRelationPublicEvent();
        $action = app(SyncEventClassificationsAction::class);
        $initial = eventRelationScheduleVersion();

        $action->handle($event, ['domain_tags' => ['Aqidah']]);

        $afterSync = eventRelationScheduleVersion();

        expect($afterSync)->not->toBe($initial);

        $action->handle($event, ['domain_tags' => ['Aqidah']]);

        expect(eventRelationScheduleVersion())->toBe($afterSync);

        $action->handle($event, ['domain_tags' => []]);

        expect(eventRelationScheduleVersion())->not->toBe($afterSync);
    });
});

it('rolls back classification generation bumps with the outer transaction', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    OwnerContext::withOwner(null, function (): void {
        $event = eventRelationPublicEvent();
        $initial = eventRelationScheduleVersion();

        DB::beginTransaction();

        try {
            app(SyncEventClassificationsAction::class)->handle($event, ['domain_tags' => ['Aqidah']]);

            expect(eventRelationScheduleVersion())->not->toBe($initial);
        } finally {
            DB::rollBack();
        }

        expect(eventRelationScheduleVersion())->toBe($initial);
    });
});

it('bumps schedule generation when event languages change, and only then', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    app(LanguageSeeder::class)->run();

    $malay = Language::query()->where('code', 'ms')->firstOrFail();
    $english = Language::query()->where('code', 'en')->firstOrFail();

    OwnerContext::withOwner(null, function () use ($malay, $english): void {
        $event = eventRelationPublicEvent();
        $action = app(SyncEventLanguagesAction::class);
        $initial = eventRelationScheduleVersion();

        $action->handle((string) $event->getKey(), [(string) $malay->getKey()]);

        $afterSync = eventRelationScheduleVersion();

        expect($afterSync)->not->toBe($initial);

        $action->handle((string) $event->getKey(), [(string) $malay->getKey()]);

        expect(eventRelationScheduleVersion())->toBe($afterSync);

        $action->handle((string) $event->getKey(), [(string) $english->getKey()]);

        expect(eventRelationScheduleVersion())->not->toBe($afterSync);
    });
});

it('bumps schedule generation when event primary location changes, and only then', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    OwnerContext::withOwner(null, function (): void {
        $event = eventRelationPublicEvent();
        $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
        $action = app(SyncEventLocationsAction::class);
        $initial = eventRelationScheduleVersion();

        $action->sync((string) $event->getKey(), (string) $venue->getKey());

        $afterSync = eventRelationScheduleVersion();

        expect($afterSync)->not->toBe($initial);

        $action->sync((string) $event->getKey(), (string) $venue->getKey());

        expect(eventRelationScheduleVersion())->toBe($afterSync);
    });
});

it('bumps schedule generation when event references change, and only then', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    OwnerContext::withOwner(null, function (): void {
        $event = eventRelationPublicEvent();
        $reference = Reference::factory()->create();
        $action = app(SyncEventAssociationsAction::class);
        $initial = eventRelationScheduleVersion();

        $action->syncReferences($event, [(string) $reference->getKey()]);

        $afterSync = eventRelationScheduleVersion();

        expect($afterSync)->not->toBe($initial);

        $action->syncReferences($event, [(string) $reference->getKey()]);

        expect(eventRelationScheduleVersion())->toBe($afterSync);

        $action->syncReferences($event, []);

        expect(eventRelationScheduleVersion())->not->toBe($afterSync);
    });
});

it('bumps schedule generation when event series membership changes, and only then', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    OwnerContext::withOwner(null, function (): void {
        $event = eventRelationPublicEvent();
        $series = Series::factory()->create(['visibility' => 'public']);
        $action = app(SyncEventAssociationsAction::class);
        $initial = eventRelationScheduleVersion();

        $action->syncSeries($event, [(string) $series->getKey()]);

        $afterSync = eventRelationScheduleVersion();

        expect($afterSync)->not->toBe($initial);

        $action->syncSeries($event, [(string) $series->getKey()]);

        expect(eventRelationScheduleVersion())->toBe($afterSync);
    });
});
