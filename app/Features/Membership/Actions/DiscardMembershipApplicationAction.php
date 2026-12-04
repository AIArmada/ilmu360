<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\ApplicationStatus;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;

/**
 * Remove an application that could not be completed with its required evidence.
 *
 * A failed evidence upload must not leave a pending application that moderators
 * cannot verify. Media is cleared before the application row is removed.
 */
final readonly class DiscardMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private MediaCollectionSync $mediaSyncService,
    ) {}

    public function handle(string $applicationId): void
    {
        if (! Str::isUuid($applicationId)) {
            throw ValidationException::withMessages(['application' => 'Invalid application identifier.']);
        }

        OwnerContext::withOwner(null, fn () => DB::transaction(function () use ($applicationId): void {
            $applicationClass = MorphModelResolver::resolve('membership_application');
            $application = $applicationClass::query()->whereKey($applicationId)->lockForUpdate()->firstOrFail();

            if ($application->getAttribute('status') !== ApplicationStatus::Pending) {
                throw ValidationException::withMessages(['application' => 'Only pending applications can be discarded.']);
            }

            if (! $application instanceof HasMedia) {
                throw new RuntimeException('Membership applications must support evidence media.');
            }

            $this->mediaSyncService->clearCollection($application, 'evidence');
            if ($application->delete() !== true) {
                throw new RuntimeException('Membership application deletion failed.');
            }
        }));
    }
}
