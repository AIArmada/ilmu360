<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;

it('registers application events in the canonical ticketing config', function (): void {
    expect(config('ticketing.ticketable_types'))->toBe([Event::class]);
});

it('preserves upstream resource configuration contracts', function (): void {
    expect(config('filament-events.resources.enabled.event_taxonomy'))->toBeTrue()
        ->and(config('filament-events.resources.enabled.event_term'))->toBeTrue()
        ->and(config('filament-events.resources.navigation_sort.event_taxonomy'))->toBe(20)
        ->and(config('filament-events.resources.navigation_sort.event_term'))->toBe(21)
        ->and(config('filament-events.resources.term_form_extensions'))->toContain(App\Features\Events\EntryPoints\Filament\TermDomainMappingExtension::class)
        ->and(config('filament-events.resources.venue_space_relation_managers'))->toBe([])
        ->and(config('filament-rewards.platform_program_ability'))->toBe('reward-platform');
});

it('inherits canonical Commerce defaults while preserving host policy', function (): void {
    expect(config('affiliates.database.tables.credentials'))->not->toBeNull()
        ->and(config('affiliates.database.tables.ownership_capabilities'))->not->toBeNull()
        ->and(config('affiliates.database.tables.claims'))->not->toBeNull()
        ->and(config('affiliates.database.tables.creative_asset_cleanups'))->not->toBeNull()
        ->and(config('affiliates.payouts.multi_level.enabled'))->toBeFalse()
        ->and(config('affiliates.upline.enabled'))->toBeFalse()
        ->and(config('filament-affiliates.features.admin.ranks'))->toBeFalse()
        ->and(config('filament-affiliates.exports.pdf_driver'))->not->toBeNull()
        ->and(config('signals.defaults.primary_outcome_event_name'))->not->toBeNull()
        ->and(config('rewards.payouts.methods'))->toBe(['bank_transfer']);
});

it('resolves host event and attendance relations through Commerce model configuration', function (): void {
    expect((new App\Features\Events\Models\EventChangeAnnouncement)->event()->getRelated())->toBeInstanceOf(Event::class)
        ->and((new App\Features\Registration\Models\EventCheckin)->registration()->getRelated())->toBeInstanceOf(App\Features\Registration\Models\Registration::class);
});

it('keeps only active optional checkout packages in production dependencies', function (): void {
    expect(Composer\InstalledVersions::isInstalled('aiarmada/tax'))->toBeFalse()
        ->and(config('checkout.integrations.tax.enabled'))->toBeFalse()
        ->and(Composer\InstalledVersions::isInstalled('aiarmada/promotions'))->toBeTrue()
        ->and(config('checkout.integrations.promotions.enabled'))->toBeTrue()
        ->and(config('checkout.payment.gateway_priority'))->toContain('cashier-chip', 'cashier');
});
