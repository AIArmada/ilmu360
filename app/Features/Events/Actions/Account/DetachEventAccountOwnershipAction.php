<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Account;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\Events\Support\EventModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class DetachEventAccountOwnershipAction
{
    use AsAction;

    public function handle(string $accountId): void
    {
        $user = Str::isUuid($accountId) ? EventModel::query('user')->find($accountId) : null;

        if (! $user instanceof Model) {
            return;
        }

        $userType = $user->getMorphClass();
        $eventClass = EventModel::event();
        $config = OwnerScopeConfigFactory::forModelClass($eventClass);

        OwnerContext::withOwner($user, function () use ($eventClass, $userType, $accountId, $config): void {
            (new $eventClass)->getConnection()->transaction(function () use ($eventClass, $userType, $accountId, $config): void {
                $eventClass::query()
                    ->where($config->ownerTypeColumn, $userType)
                    ->where($config->ownerIdColumn, $accountId)
                    ->lockForUpdate()
                    ->eachById(function (Model $event) use ($config): void {
                        $event->setAttribute($config->ownerTypeColumn, null);
                        $event->setAttribute($config->ownerIdColumn, null);

                        if (! $event->saveQuietly()) {
                            throw new RuntimeException('Event owner detachment was vetoed.');
                        }
                    });
            });
        });

        EventModel::query('event_submission')
            ->where('submitter_type', $userType)
            ->where('submitter_id', $accountId)
            ->update(['submitter_type' => null, 'submitter_id' => null]);
    }
}
