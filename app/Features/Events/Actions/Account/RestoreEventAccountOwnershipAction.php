<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Account;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RestoreEventAccountOwnershipAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function handle(string $accountId, array $snapshot): void
    {
        $user = Str::isUuid($accountId) ? User::query()->find($accountId) : null;

        if (! $user instanceof Model) {
            return;
        }

        $userType = $user->getMorphClass();
        $eventIds = $this->stringIds($snapshot['owned_event_ids'] ?? []);
        $submissionIds = $this->stringIds($snapshot['event_submission_ids'] ?? []);
        $eventClass = Event::class;
        $config = OwnerScopeConfigFactory::forModelClass($eventClass);

        if ($eventIds !== []) {
            OwnerContext::withOwner(null, function () use ($eventClass, $eventIds, $user, $userType, $config): void {
                foreach (array_chunk($eventIds, 500) as $batch) {
                    (new $eventClass)->getConnection()->transaction(function () use ($eventClass, $batch, $user, $userType, $config): void {
                        $eventClass::query()
                            ->whereKey($batch)
                            ->globalOnly()
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->get()
                            ->each(function (Model $event) use ($user, $userType, $config): void {
                                $event->setAttribute($config->ownerTypeColumn, $userType);
                                $event->setAttribute($config->ownerIdColumn, $user->getKey());

                                if (! $event->saveQuietly()) {
                                    throw new RuntimeException('Event owner restoration was vetoed.');
                                }
                            });
                    });
                }
            });
        }

        foreach (array_chunk($submissionIds, 500) as $batch) {
            EventSubmission::query()
                ->whereKey($batch)
                ->whereNull('submitter_type')
                ->whereNull('submitter_id')
                ->update([
                    'submitter_type' => $userType,
                    'submitter_id' => $accountId,
                ]);
        }
    }

    /**
     * @return list<string>
     */
    private function stringIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($ids);

        return $ids;
    }
}
