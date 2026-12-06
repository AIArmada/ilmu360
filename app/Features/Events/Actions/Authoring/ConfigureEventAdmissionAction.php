<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Actions\ConfigureEventAdmissionAction as ConfigureAdmission;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Data\PricingMode;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class ConfigureEventAdmissionAction
{
    use AsAction;

    public function __construct(private ConfigureAdmission $admission) {}

    /**
     * @param  array<int, array<string, mixed>>  $tickets
     * @param  array<string, mixed>  $seating
     */
    public function handle(Event $event, RegistrationMode $registrationMode, PricingMode $pricingMode, array $tickets, array $seating = []): Event
    {
        $this->admission->handle(
            (string) $event->getKey(),
            $registrationMode,
            $pricingMode,
            $this->normalizeTickets($tickets, $pricingMode),
            $seating,
        );

        return $event->fresh(['primaryOccurrence', 'ticketTypes', 'accessPolicies']) ?? $event;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tickets
     * @return list<array{code: string, name: string, description: ?string, price: int, max_quantity: ?int, quota: ?int, seating_mode: string}>
     */
    private function normalizeTickets(array $tickets, PricingMode $pricingMode): array
    {
        if ($tickets === []) {
            throw new InvalidArgumentException('At least one ticket type is required.');
        }

        $normalized = [];

        foreach (array_values($tickets) as $index => $ticket) {
            $name = mb_trim((string) ($ticket['name'] ?? ''));

            if ($name === '') {
                throw new InvalidArgumentException('Every ticket type needs a name.');
            }

            $price = $pricingMode === PricingMode::Free
                ? 0
                : MoneyNormalizer::toCents($this->majorToMinorUnits((string) ($ticket['price'] ?? '0.00')));

            if ($pricingMode === PricingMode::Paid && $price <= 0) {
                throw new InvalidArgumentException('Paid ticket types must have a price greater than zero.');
            }

            $baseCode = Str::upper(Str::slug((string) ($ticket['code'] ?? $name), '_'));
            $code = ($baseCode !== '' ? $baseCode : 'TICKET').'_'.($index + 1);
            $seatingMode = SeatingMode::tryFrom((string) ($ticket['seating_mode'] ?? SeatingMode::None->value));

            $normalized[] = [
                'code' => $code,
                'name' => $name,
                'description' => filled($ticket['description'] ?? null) ? (string) $ticket['description'] : null,
                'price' => $price,
                'max_quantity' => filled($ticket['max_quantity'] ?? null) ? (int) $ticket['max_quantity'] : null,
                'quota' => filled($ticket['quota'] ?? null) ? (int) $ticket['quota'] : null,
                'seating_mode' => $seatingMode instanceof SeatingMode
                    ? $seatingMode->value
                    : SeatingMode::None->value,
            ];
        }

        return $normalized;
    }

    /**
     * Convert a validated major-unit decimal string to integer minor units
     * using exact string math (the form guarantees /^\d+(?:\.\d{1,2})?$/).
     */
    private function majorToMinorUnits(string $major): int
    {
        [$whole, $fraction] = array_pad(explode('.', $major, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
