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
        ->and(config('filament-events.resources.term_form_extensions'))->toBe([])
        ->and(config('filament-events.resources.venue_space_relation_managers'))->toBe([])
        ->and(config('filament-rewards.platform_program_ability'))->toBe('reward-platform');
});
