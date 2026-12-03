<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Account;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Support\EventModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class RestoreEventAccountOwnershipAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function handle(string $accountId, array $snapshot): void
    {
        $user = EventModel::query('user')->find($accountId);

        if (! $user instanceof Model) {
            return;
        }

        $userType = $user->getMorphClass();
        $eventIds = $this->stringIds($snapshot['owned_event_ids'] ?? []);
        $submissionIds = $this->stringIds($snapshot['event_submission_ids'] ?? []);
        $eventClass = EventModel::event();

        if ($eventIds !== []) {
            OwnerContext::withOwner($user, function () use ($eventClass, $eventIds, $user, $userType): void {
                foreach (array_chunk($eventIds, 500) as $batch) {
                    DB::transaction(function () use ($eventClass, $batch, $user, $userType): void {
                        $eventClass::query()
                            ->whereKey($batch)
                            ->whereNull('owner_type')
                            ->whereNull('owner_id')
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->get()
                            ->each(function (Model $event) use ($user, $userType): void {
                                $event->owner_type = $userType;
                                $event->owner_id = $user->getKey();
                                $event->saveQuietly();
                            });
                    });
                }
            });
        }

        foreach (array_chunk($submissionIds, 500) as $batch) {
            EventModel::query('event_submission')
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
