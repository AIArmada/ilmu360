<?php

declare(strict_types=1);

namespace App\Features\Ai\EntryPoints\Console\Commands;

use App\Features\Ai\Actions\ManageAiBudgetReservationAction;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

#[Description('Settle an unresolved AI reservation using verified provider-reported usage.')]
#[Signature('ai:reconcile-reservation {reservation} {provider} {provider_request_id} {actual_cost_usd} {--actor=} {--confirmed-provider-usage}')]
final class ReconcileAiBudgetReservationCommand extends Command
{
    public function handle(ManageAiBudgetReservationAction $reservations, AccountDirectory $accounts): int
    {
        $id = (string) $this->argument('reservation');
        $provider = (string) $this->argument('provider');
        $requestId = (string) $this->argument('provider_request_id');
        $cost = $this->argument('actual_cost_usd');
        $actor = $this->option('actor');

        if (! Str::isUuid($id) || ! is_numeric($cost) || ! $this->option('confirmed-provider-usage')
            || ! is_string($actor) || ! Str::isUuid($actor)) {
            $this->error('Reservation UUID, reported USD cost, operator UUID and confirmed provider usage are required.');

            return self::INVALID;
        }

        if (! $accounts->exists($actor) || ! array_intersect(['super_admin', 'admin'], $accounts->roles($actor))) {
            $this->error('An existing administrator must authorize reconciliation.');

            return self::FAILURE;
        }

        try {
            $reservations->reconcile($id, $provider, $requestId, (float) $cost, $actor);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $this->info('Provider evidence recorded; reservation settled.');

        return self::SUCCESS;
    }
}
