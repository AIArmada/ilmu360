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

final class CaptureEventAccountOwnershipAction
{
    use AsAction;

    /**
     * @return array{owned_event_ids: list<string>, event_submission_ids: list<string>}
     */
    public function handle(string $accountId): array
    {
        $user = Str::isUuid($accountId) ? User::query()->find($accountId) : null;

        if (! $user instanceof Model) {
            return ['owned_event_ids' => [], 'event_submission_ids' => []];
        }

        $userType = $user->getMorphClass();
        $config = OwnerScopeConfigFactory::forModelClass(Event::class);

        return [
            'owned_event_ids' => OwnerContext::withOwner($user, static fn (): array => array_values(Event::query()
                ->where($config->ownerTypeColumn, $userType)
                ->where($config->ownerIdColumn, $accountId)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all())),
            'event_submission_ids' => array_values(EventSubmission::query()
                ->where('submitter_type', $userType)
                ->where('submitter_id', $accountId)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all()),
        ];
    }
}
