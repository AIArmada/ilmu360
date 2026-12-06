<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Shared\Auth\AccountActor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UnfollowSubjectAction
{
    use AsAction;

    public function __construct(
        private ManageInteractionsAction $engagement,
        private EngagementShareOutcomes $shareOutcomes,
    ) {}

    public function handle(Model&Followable $subject, Model&CanInteract&Authenticatable&AccountActor $user): UnfollowSubjectResult
    {
        return DB::transaction(function () use ($subject, $user): UnfollowSubjectResult {
            $follow = OwnerContext::withOwner(null, fn () => $this->engagement->unfollow($user, $subject));
            if ($follow !== null && $follow->wasActive) {
                $this->shareOutcomes->reverseFollow(
                    type: $this->outcomeTypeFor($subject),
                    followId: $follow->id,
                    reason: 'unfollowed',
                    actor: $user,
                );

                return new UnfollowSubjectResult(removed: true);
            }

            return new UnfollowSubjectResult(removed: false);
        });
    }

    private function outcomeTypeFor(Model&Followable $subject): ShareOutcomeType
    {
        return match ($subject->getMorphClass()) {
            'institution' => ShareOutcomeType::InstitutionFollow,
            'person' => ShareOutcomeType::PersonFollow,
            'reference' => ShareOutcomeType::ReferenceFollow,
            'series' => ShareOutcomeType::SeriesFollow,
            default => throw new InvalidArgumentException('Unsupported follow subject.'),
        };
    }
}
