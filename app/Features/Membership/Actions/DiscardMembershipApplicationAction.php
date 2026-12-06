<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\DiscardMembershipApplicationAction as PackageDiscard;
use AIArmada\Membership\Models\MembershipApplication;
use App\Platform\Media\MediaCollectionSync;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;

final readonly class DiscardMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private MediaCollectionSync $mediaSyncService,
        private PackageDiscard $discard,
    ) {}

    public function handle(string $applicationId): void
    {
        OwnerContext::withOwner(null, fn () => $this->discard->handle($applicationId, function (MembershipApplication $application): void {
            if (! $application instanceof HasMedia) {
                throw new RuntimeException('Membership applications must support evidence media.');
            }

            $this->mediaSyncService->clearCollection($application, 'evidence');
        }));
    }
}
