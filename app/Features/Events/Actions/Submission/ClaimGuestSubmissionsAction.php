<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\Contacting\Enums\ContactMethodType;
use App\Features\Events\Api\GuestEventSubmissionClaims;
use App\Features\Events\Api\GuestSubmissionClaims;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class ClaimGuestSubmissionsAction implements GuestEventSubmissionClaims, GuestSubmissionClaims
{
    use AsAction;

    public function claimForAccount(string $accountId): int
    {
        if (! Str::isUuid($accountId)) {
            return 0;
        }

        $user = User::query()->find($accountId);

        return $user instanceof Model ? $this->handle($user) : 0;
    }

    public function handle(Model $user): int
    {
        if (! $user instanceof MustVerifyEmail || $user->getMorphClass() !== (new User)->getMorphClass()) {
            return 0;
        }

        return DB::transaction(function () use ($user): int {
            $account = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if (! $account instanceof User || ! $account->hasVerifiedEmail()) {
                return 0;
            }

            $email = $account->getAttribute('email');

            if (! is_string($email) || trim($email) === '') {
                return 0;
            }

            $claimed = 0;

            $query = EventSubmission::query()
                ->whereNull('submitter_type')
                ->whereNull('submitter_id')
                ->whereHas('contactMethods', function (Builder $query) use ($email): void {
                    $query->where('type', ContactMethodType::Email->value)
                        ->whereRaw('LOWER("value") = ?', [mb_strtolower($email)]);
                });

            $candidates = (clone $query)->get(['id', 'event_id']);

            $events = Event::query()
                ->whereKey($candidates->pluck('event_id')->filter()->unique()->values()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $query->whereKey($candidates->modelKeys())
                ->whereIn('event_id', $events->keys()->all())
                ->lockForUpdate()
                ->eachById(function (EventSubmission $submission) use ($account, $events, &$claimed): void {
                    if (! $submission->forceFill([
                        'submitter_type' => $account->getMorphClass(),
                        'submitter_id' => $account->getKey(),
                    ])->save()) {
                        throw new RuntimeException('Unable to claim guest submission.');
                    }

                    $event = $events->get((string) $submission->getAttribute('event_id'));

                    if ($event instanceof Model && $event->getAttribute('created_by_type') === null && $event->getAttribute('created_by_id') === null) {
                        if (! $event->forceFill([
                            'created_by_type' => $account->getMorphClass(),
                            'created_by_id' => $account->getKey(),
                        ])->save()) {
                            throw new RuntimeException('Unable to assign event creator.');
                        }
                    }

                    $claimed++;
                }, 100);

            return $claimed;
        });
    }
}
