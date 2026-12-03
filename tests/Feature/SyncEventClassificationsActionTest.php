<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Actions\Authoring\SyncEventClassificationsAction;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Events\Models\Event;

it('writes package classifications from domain and discipline fields', function () {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();

        $synced = app(SyncEventClassificationsAction::class)->handle($event, [
            'domain_tags' => ['Aqidah'],
            'discipline_tags' => ['Tafsir'],
            'source_tags' => [],
            'issue_tags' => [],
        ]);

        expect($synced)->toBe(2)
            ->and(EventTaxonomy::query()->where('code', EventTaxonomyCode::Domain->value)->exists())->toBeTrue()
            ->and(EventTerm::query()->where('code', 'aqidah')->exists())->toBeTrue()
            ->and(EventClassification::query()->where('event_id', $event->getKey())->count())->toBe(2);
    });
});

it('preserves classifications from other taxonomies during partial writes', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();
        $action = app(SyncEventClassificationsAction::class);
        $action->handle($event, ['domain_tags' => ['Aqidah']]);
        $action->handle($event, ['discipline_tags' => ['Tafsir']]);

        expect(EventClassification::query()->where('event_id', $event->getKey())->pluck('term_code')->all())
            ->toContain('aqidah', 'tafsir');
    });
});
