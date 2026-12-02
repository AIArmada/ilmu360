<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use Illuminate\Support\Facades\Schema;

it('uses the ticketing package defaults after the extraction', function (): void {
    expect(config('ticketing.database.table_prefix'))->toBe('ticket_')
        ->and(config('ticketing.database.tables'))->toMatchArray([
            'ticket_types' => 'ticket_ticket_types',
            'ticket_type_components' => 'ticket_ticket_type_components',
            'ticket_type_products' => 'ticket_ticket_type_products',
            'ticket_type_seating_options' => 'ticket_ticket_type_seating_options',
            'passes' => 'ticket_passes',
            'pass_holders' => 'ticket_pass_holders',
            'pass_transfers' => 'ticket_pass_transfers',
        ])
        ->and(config('events.database.tables.event_ticket_types'))->toBeNull()
        ->and(config('events.database.tables.event_ticket_type_components'))->toBeNull()
        ->and(config('events.database.tables.event_ticket_type_products'))->toBeNull()
        ->and(config('events.database.tables.event_ticket_type_seating_options'))->toBeNull()
        ->and(config('events.database.tables.event_passes'))->toBeNull()
        ->and(Schema::hasTable('ticket_ticket_types'))->toBeTrue()
        ->and(Schema::hasTable('ticket_ticket_type_components'))->toBeTrue()
        ->and(Schema::hasTable('ticket_ticket_type_products'))->toBeTrue()
        ->and(Schema::hasTable('ticket_ticket_type_seating_options'))->toBeTrue()
        ->and(Schema::hasTable('ticket_passes'))->toBeTrue()
        ->and(Schema::hasTable('ticket_pass_holders'))->toBeTrue()
        ->and(Schema::hasTable('ticket_pass_transfers'))->toBeTrue()
        ->and(Schema::hasTable('event_ticket_types'))->toBeFalse()
        ->and(Schema::hasTable('event_ticket_type_components'))->toBeFalse()
        ->and(Schema::hasTable('event_ticket_type_products'))->toBeFalse()
        ->and(Schema::hasTable('event_ticket_type_seating_options'))->toBeFalse()
        ->and(Schema::hasTable('event_passes'))->toBeFalse();
});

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
    expect(class_exists(\AIArmada\Tax\TaxServiceProvider::class))->toBeFalse()
        ->and(config('checkout.integrations.tax.enabled'))->toBeFalse()
        ->and(class_exists(\AIArmada\Promotions\PromotionsServiceProvider::class))->toBeTrue()
        ->and(config('checkout.integrations.promotions.enabled'))->toBeTrue()
        ->and(config('checkout.payment.gateway_priority'))->toContain('cashier-chip', 'cashier');
});
